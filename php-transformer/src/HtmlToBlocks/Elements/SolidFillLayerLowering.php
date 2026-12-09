<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * An empty solid fill that covers a paint-free layer is the layer's paint.
 *
 * Site builders emit a section or box background as `<div class="layer">
 * <div id="…" class="background"></div></div>`: the layer covers its box and
 * paints nothing, and its only child stretches to the same box to paint one
 * solid colour. To a reader that is one coloured box. Kept as authored it
 * lowers to a Group whose only content is another, empty, Group: a wrapper an
 * editor has to click through without it meaning anything.
 *
 * When the route's box-tree evidence proves the fill paints one solid colour
 * over exactly the layer's border box at every captured viewport and the
 * layer paints nothing a covering child would hide
 * ({@see BoxTreeWrapperEvidence::solidFillColor()}), the layer takes that
 * colour as its own background and the fill is dropped. The layer keeps its
 * classes, style and position, so its box, clip and radius are unchanged and
 * the colour paints where the fill painted. Anything else the fill carries
 * keeps both: content, an interaction-state rule, a runtime or document
 * reference to it, attributes other than class, id, style and data, or an
 * author selector whose match could depend on the fill.
 */
final class SolidFillLayerLowering
{
    private const TAGS = array('div', 'span');

    /** Interaction states whose rules could repaint the fill. */
    private const STATES = array('hover', 'focus', 'focus-visible', 'focus-within', 'active');

    /** @var list<array{0: 'has'|'empty', 1: string}>|null */
    private ?array $structureSelectors = null;

    public function __construct(
        private readonly BoxTreeWrapperEvidence $evidence,
        private readonly AuthorStyleAnalysis $authorStyles,
        private readonly SourceStyleResolutionState $styles,
        private readonly StyleResolver $styleResolver,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Fold every proven fill into its layer; returns how many were folded. */
    public function lower(DOMElement $root): int
    {
        if (! $this->evidence->hasEvidence()) return 0;
        $folds = array();
        foreach ($root->getElementsByTagName('*') as $fill) {
            if (! $fill instanceof DOMElement) continue;
            $layer = $fill->parentNode;
            if (! $layer instanceof DOMElement) continue;
            $color = $this->fillColor($layer, $fill);
            if (null !== $color) $folds[] = array($layer, $fill, $color);
        }
        $folded = 0;
        foreach ($folds as [$layer, $fill, $color]) {
            $style = rtrim(trim($layer->getAttribute('style')), ';');
            $layer->setAttribute('style', ('' === $style ? '' : $style . ';') . 'background-color:' . $color);
            while (null !== $layer->firstChild) $layer->removeChild($layer->firstChild);
            ++$folded;
        }
        if (0 < $folded) $this->styles->invalidateSelectorMatches();
        return $folded;
    }

    private function fillColor(DOMElement $layer, DOMElement $fill): ?string
    {
        if (! in_array(strtolower($layer->tagName), self::TAGS, true) || ! in_array(strtolower($fill->tagName), self::TAGS, true)) return null;
        foreach ($layer->childNodes as $child) {
            if ($child instanceof DOMElement ? ! $child->isSameNode($fill) : (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent))) return null;
        }
        foreach ($fill->childNodes as $child) {
            if ($child instanceof DOMElement || (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent))) return null;
        }
        foreach (array($layer, $fill) as $element) {
            foreach ($element->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->name);
                if (! in_array($name, array('class', 'style', 'id'), true) && ! str_starts_with($name, 'data-')) return null;
            }
        }
        $color = $this->evidence->solidFillColor($layer, $fill);
        if (null === $color) return null;
        if ($this->runtimeIslands->isRuntimeDomTarget($fill) || $this->referenced($fill)) return null;
        if (array() !== $this->styles->matchingRules($fill, 'state-families')) return null;
        foreach (self::STATES as $state) {
            if (null !== $this->styleResolver->statePaintValue($fill, $state, 'background-color')) return null;
        }
        return $this->structureSelectorsHold($layer, $fill) ? $color : null;
    }

    /**
     * Whether no author selector can match differently once the fill is gone.
     *
     * The fill is an empty only child, so dropping it changes no sibling
     * position, and only two selector shapes can read it: `:has(R)` where the
     * fill can be the subject of R, and `:empty` or `:blank` on the layer. Any
     * other selector matches the same elements before and after. Each shape is
     * tested over-broadly (R anchored at any element, the layer against the
     * compound without the emptiness test), and a selector the matcher does not
     * support keeps the fill.
     */
    private function structureSelectorsHold(DOMElement $layer, DOMElement $fill): bool
    {
        foreach ($this->structureSelectors() as [$kind, $selector]) {
            $match = CssSelectorMatcher::matches('has' === $kind ? $fill : $layer, $this->styles->parsedSelector($selector), true);
            if (! $match['supported'] || $match['matches']) return false;
        }
        return true;
    }

    /**
     * Selectors a dropped fill could change, from every author rule: each
     * `:has()` argument anchored at any element, and each compound that tests
     * emptiness with the test removed.
     *
     * @return list<array{0: 'has'|'empty', 1: string}>
     */
    private function structureSelectors(): array
    {
        if (null !== $this->structureSelectors) return $this->structureSelectors;
        $selectors = array();
        foreach ($this->authorStyles->styleRules() as $rule) {
            foreach ((array) ($rule['selectors'] ?? array()) as $entry) {
                $text = (string) ($entry['selector'] ?? '');
                if (1 !== preg_match('/:(?:has\(|empty\b|blank\b)/i', $text)) continue;
                foreach (self::hasArguments($text) as $argument) {
                    $selectors[] = array('has', '* ' . self::withoutFocus($argument));
                }
                foreach (self::emptinessCompounds($text) as $compound) {
                    $selectors[] = array('empty', $compound);
                }
            }
        }
        return $this->structureSelectors = $selectors;
    }

    /** @return list<string> The relative selectors inside every `:has()`. */
    private static function hasArguments(string $selector): array
    {
        $arguments = array();
        $offset = 0;
        while (false !== ($at = stripos($selector, ':has(', $offset))) {
            $open = $at + 4;
            $close = self::closingParen($selector, $open);
            if (null === $close) return array('');
            foreach (self::topLevelSplit(substr($selector, $open + 1, $close - $open - 1), ',') as $argument) {
                $arguments[] = trim($argument);
            }
            $offset = $open + 1;
        }
        return $arguments;
    }

    /**
     * A `:has()` argument with its focus tests settled for the fill.
     *
     * The fill holds only class, id, style and data attributes and no
     * children, so it is never focused and contains no focus: a focus test in
     * the argument's subject compound is false for it. Elsewhere one is
     * widened to match any element, unless the argument negates something,
     * where widening would narrow; there it stays and keeps the fill.
     */
    private static function withoutFocus(string $argument): string
    {
        $focus = '/:focus(?:-visible|-within)?(?![\w(-])/i';
        $subject = self::subjectStart($argument);
        $context = substr($argument, 0, $subject);
        if (! str_contains(strtolower($context), ':not(')) $context = (string) preg_replace($focus, ':is(*)', $context);
        return $context . preg_replace($focus, ':not(*)', substr($argument, $subject));
    }

    /** Offset where the last top-level compound of a selector starts. */
    private static function subjectStart(string $selector): int
    {
        $depth = 0;
        $quote = '';
        $start = 0;
        for ($i = 0, $n = strlen(rtrim($selector)); $i < $n; ++$i) {
            $char = $selector[$i];
            if ('' !== $quote) {
                if ('\\' === $char) ++$i;
                elseif ($char === $quote) $quote = '';
                continue;
            }
            if ('"' === $char || "'" === $char) $quote = $char;
            elseif ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
            elseif (0 === $depth && 1 === preg_match('/[\s>+~]/', $char)) $start = $i + 1;
        }
        return $start;
    }

    /** @return list<string> Each selector prefix ending at a compound that tests `:empty` or `:blank`, without the test. */
    private static function emptinessCompounds(string $selector): array
    {
        $compounds = array();
        foreach (self::topLevelSplit($selector, ',') as $alternative) {
            if (1 !== preg_match('/:(?:empty|blank)\b/i', $alternative, $found, PREG_OFFSET_CAPTURE)) continue;
            $end = self::compoundEnd($alternative, (int) $found[0][1]);
            $prefix = substr($alternative, 0, $end);
            $prefix = (string) preg_replace('/:(?:empty|blank)\b|::?(?:before|after|marker|placeholder|selection|first-line|first-letter)\b/i', '', $prefix);
            $compounds[] = '' === trim($prefix) || 1 === preg_match('/[\s>+~]$/', rtrim($prefix, ' ')) ? '*' : trim($prefix);
        }
        return $compounds;
    }

    private static function closingParen(string $text, int $open): ?int
    {
        $depth = 0;
        $quote = '';
        for ($i = $open, $n = strlen($text); $i < $n; ++$i) {
            $char = $text[$i];
            if ('' !== $quote) {
                if ('\\' === $char) ++$i;
                elseif ($char === $quote) $quote = '';
                continue;
            }
            if ('"' === $char || "'" === $char) $quote = $char;
            elseif ('(' === $char || '[' === $char) ++$depth;
            elseif ((')' === $char || ']' === $char) && 0 === --$depth) return $i;
        }
        return null;
    }

    /** End offset of the compound around `$from`: the next top-level combinator, comma or the end. */
    private static function compoundEnd(string $text, int $from): int
    {
        $depth = 0;
        $quote = '';
        for ($i = $from, $n = strlen($text); $i < $n; ++$i) {
            $char = $text[$i];
            if ('' !== $quote) {
                if ('\\' === $char) ++$i;
                elseif ($char === $quote) $quote = '';
                continue;
            }
            if ('"' === $char || "'" === $char) $quote = $char;
            elseif ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
            elseif (0 === $depth && 1 === preg_match('/[\s>+~,]/', $char)) return $i;
        }
        return strlen($text);
    }

    /** @return list<string> */
    private static function topLevelSplit(string $text, string $separator): array
    {
        $parts = array();
        $depth = 0;
        $quote = '';
        $start = 0;
        for ($i = 0, $n = strlen($text); $i < $n; ++$i) {
            $char = $text[$i];
            if ('' !== $quote) {
                if ('\\' === $char) ++$i;
                elseif ($char === $quote) $quote = '';
                continue;
            }
            if ('"' === $char || "'" === $char) $quote = $char;
            elseif ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
            elseif (0 === $depth && $char === $separator) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($text, $start);
        return $parts;
    }

    /** Whether a link, label, ARIA relation or page script names the fill by its id. */
    private function referenced(DOMElement $fill): bool
    {
        $id = trim($fill->getAttribute('id'));
        if ('' === $id) return false;
        if (str_contains($this->evidence->sourceScriptText(), $id)) return true;
        $document = $fill->ownerDocument;
        if (null === $document) return true;
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->isSameNode($fill)) continue;
            $href = SourceDom::attr($element, 'href');
            if (false !== ($hash = strpos($href, '#')) && rawurldecode(substr($href, $hash + 1)) === $id) return true;
            foreach (array('for', 'aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-activedescendant', 'list', 'form', 'headers', 'popovertarget', 'commandfor') as $attribute) {
                if (in_array($id, SourceDom::tokens(SourceDom::attr($element, $attribute)), true)) return true;
            }
        }
        return false;
    }
}
