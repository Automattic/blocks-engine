<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/**
 * Selector arms whose subject steps aside for a value every element it can
 * style on one document already carries. Projection restates an author rule
 * on a block with guards such as `:not(.has-background)` or
 * `:not([style*="padding"])`, so the block's own value wins. When every
 * element of the document the arm can style carries the excluded class or
 * inline style in its markup, the arm matches nothing there, yet each
 * visitor of that route downloads it.
 *
 * The proof reads what the document renders as block markup (its own
 * blocks, the template parts only its template renders and everything
 * every route renders) and assumes anything WordPress, a script or a runtime
 * record can add at render is there:
 *
 * - The arm is anchored at its first compound naming a reliable class: one
 *   only markup spelling it puts on an element. That excludes classes
 *   WordPress or the engine add at render, classes a script, a runtime
 *   record or the document's metadata names, and classes a dynamic block
 *   renders from its attributes (their `className` occurrences outnumber the
 *   elements carrying them). Compounds before the anchor are dropped, so the
 *   arm only grows.
 * - Below the anchor every block must be a static one, whose saved markup is
 *   what renders; each later compound is read through its combinator (child
 *   or descendant; a sibling combinator leaves the arm alone). WordPress
 *   adds classes at render only to a block's wrapper element, and never
 *   a block's element class (`wp-block-button__link`), so a class
 *   requirement an element does not meet holds anyway when a script names
 *   it, when it is neither reliable nor one WordPress adds, or when it is
 *   one WordPress adds other than an element class and the element is a
 *   block wrapper.
 * - Pseudo-classes, attribute tests and the subject's other guards are not
 *   read, which again only grows the arm.
 *
 * The arm is excluded when it can style some element and every element it
 * can style carries one of the subject's excluded classes (that no script
 * names) or excluded inline style text in its markup.
 */
final class ExcludedGuardArms
{
    /** Blocks whose saved markup is what the front end renders inside them. */
    private const STATIC_BLOCKS = array('group', 'columns', 'column', 'paragraph', 'heading', 'buttons', 'button', 'list', 'list-item', 'separator', 'spacer', 'quote', 'pullquote', 'preformatted', 'code', 'verse', 'details', 'table', 'media-text');

    /** @var array<int,array<string,true>> Element id => its markup classes. */
    private array $classLists = array();
    /** @var array<string,list<DOMElement>> */
    private array $byClass = array();
    /** @var array<int,bool> */
    private array $wrappers = array();
    /** @var array<int,bool> */
    private array $dynamic = array();

    /**
     * @param string $markup Everything the document renders as block markup.
     * @param array<string,true> $reliable Classes only markup puts on an element (see the class summary); those a dynamic block renders are dropped here.
     * @param string $scripts Every shipped script's text.
     * @param callable(string):bool $generated Whether WordPress or the engine may add a class at render.
     * @return array<string,true> Trimmed arm text => true.
     */
    public static function excluded(string $markup, array $reliable, string $scripts, callable $generated, string $css): array
    {
        $self = new self();
        $dom = HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
        foreach ($dom->getElementsByTagName('*') as $element) {
            $classes = preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $self->classLists[spl_object_id($element)] = array_fill_keys($classes, true);
            foreach (array_unique($classes) as $class) $self->byClass[$class][] = $element;
        }
        // A class a dynamic block renders from its attributes is spelled in
        // more `className` attributes than elements carry it.
        if (preg_match_all('/"className"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $markup, $names)) {
            $counts = array();
            foreach ($names[1] as $name) {
                $value = json_decode('"' . $name . '"');
                foreach (is_string($value) ? array_unique(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array() as $class) $counts[$class] = ($counts[$class] ?? 0) + 1;
            }
            foreach ($counts as $class => $count) {
                if ($count > count($self->byClass[(string) $class] ?? array())) unset($reliable[(string) $class]);
            }
        }
        $excluded = $verdicts = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use ($self, $reliable, $scripts, $generated, &$excluded, &$verdicts): void {
            foreach ($ancestors as $ancestor) if (1 === preg_match('/^@scope\b/i', ltrim($ancestor))) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $arm = trim($arm);
                if ('' === $arm || isset($verdicts[$arm])) continue;
                $verdicts[$arm] = $self->excludes($arm, $reliable, $scripts, $generated);
                if ($verdicts[$arm]) $excluded[$arm] = true;
            }
        });
        return $excluded;
    }

    /**
     * @param array<string,true> $reliable
     * @param callable(string):bool $generated
     */
    private function excludes(string $arm, array $reliable, string $scripts, callable $generated): bool
    {
        if (str_contains($arm, '&') || !str_contains($arm, ':not(')) return false;
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if (!$tokens['supported'] || array() === $tokens['compounds']) return false;
        $guards = self::guards((string) end($tokens['compounds']));
        $guards = array_values(array_filter($guards, static fn(array $guard): bool => 'style' === $guard[0] || !str_contains($scripts, $guard[1])));
        if (array() === $guards) return false;
        $compounds = array();
        $first = null;
        foreach ($tokens['compounds'] as $index => $compound) {
            $classes = RouteStylesheetDeliveries::requiredClasses($compound);
            if (null === $first && array() === array_filter($classes, static fn(string $class): bool => isset($reliable[$class]))) continue;
            $combinator = null === $first ? null : trim($tokens['combinators'][$index - 1] ?? ' ');
            if (null !== $combinator && !in_array($combinator, array('', '>'), true)) return false;
            $first ??= $index;
            $compounds[] = array(
                'type' => 1 === preg_match('/^[a-zA-Z][\w-]*/', $compound, $type) ? strtolower($type[0]) : null,
                'classes' => $classes,
                'child' => '>' === $combinator,
            );
        }
        if (array() === $compounds) return false;
        $holds = function (DOMElement $element, array $compound) use ($reliable, $scripts, $generated): bool {
            if (null !== $compound['type'] && strtolower($element->tagName) !== $compound['type']) return false;
            $id = spl_object_id($element);
            $classes = $this->classLists[$id] ?? array();
            foreach ($compound['classes'] as $class) {
                if (isset($classes[$class])) continue;
                if (isset($reliable[$class])) return false;
                if (str_contains($scripts, $class)) continue;
                if (!$generated($class) || (!str_contains($class, '__') && $this->wrapper($element))) continue;
                return false;
            }
            return true;
        };
        $rarest = null;
        foreach ($compounds[0]['classes'] as $class) {
            if (!isset($reliable[$class])) continue;
            $carriers = $this->byClass[$class] ?? array();
            if (null === $rarest || count($carriers) < count($rarest)) $rarest = $carriers;
        }
        $matched = array();
        foreach ($rarest ?? array() as $element) if ($holds($element, $compounds[0])) $matched[spl_object_id($element)] = $element;
        for ($i = 1, $count = count($compounds); $i < $count && array() !== $matched; ++$i) {
            $next = array();
            foreach ($matched as $element) {
                if ($this->rendersDynamically($element)) return false;
                $candidates = $compounds[$i]['child'] ? $element->childNodes : $element->getElementsByTagName('*');
                foreach ($candidates as $candidate) {
                    if ($candidate instanceof DOMElement && $holds($candidate, $compounds[$i])) $next[spl_object_id($candidate)] = $candidate;
                }
            }
            $matched = $next;
        }
        if (array() === $matched) return false;
        foreach ($matched as $element) {
            $classes = $this->classLists[spl_object_id($element)] ?? array();
            $style = (string) $element->getAttribute('style');
            $held = false;
            foreach ($guards as [$kind, $value]) {
                if ('class' === $kind ? isset($classes[$value]) : str_contains($style, $value)) { $held = true; break; }
            }
            if (!$held) return false;
        }
        return true;
    }

    /** Whether $element is a block's wrapper: the first element after its opening block comment. */
    private function wrapper(DOMElement $element): bool
    {
        return $this->wrappers[spl_object_id($element)] ??= (static function (DOMElement $element): bool {
            for ($node = $element->previousSibling; null !== $node; $node = $node->previousSibling) {
                if (XML_TEXT_NODE === $node->nodeType && '' === trim((string) $node->nodeValue)) continue;
                return XML_COMMENT_NODE === $node->nodeType && 1 === preg_match('/^\s*wp:/', (string) $node->nodeValue);
            }
            return false;
        })($element);
    }

    /** Whether a block other than a static one sits inside $element. */
    private function rendersDynamically(DOMElement $element): bool
    {
        return $this->dynamic[spl_object_id($element)] ??= (static function (DOMElement $element): bool {
            foreach ((new \DOMXPath($element->ownerDocument))->query('.//comment()', $element) ?: array() as $comment) {
                if (1 !== preg_match('/^\s*wp:([a-z0-9\/-]+)/', (string) $comment->nodeValue, $block)) continue;
                $name = str_starts_with($block[1], 'core/') ? substr($block[1], 5) : $block[1];
                if (!in_array($name, self::STATIC_BLOCKS, true)) return true;
            }
            return false;
        })($element);
    }

    /**
     * The subject's top-level exclusions of one class or inline style text.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function guards(string $compound): array
    {
        $guards = array();
        $length = strlen($compound);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('\\' === $char) { ++$i; continue; }
            if (null !== $quote) { if ($char === $quote) $quote = null; continue; }
            if ('"' === $char || "'" === $char) { $quote = $char; continue; }
            if (0 === $depth && ':' === $char && 0 === substr_compare($compound, ':not(', $i, 5, true)) {
                $open = $i + 5;
                $level = 1;
                $inner = null;
                for ($end = $open; $end < $length && $level > 0; ++$end) {
                    $c = $compound[$end];
                    if ('\\' === $c) ++$end;
                    elseif (null !== $inner) { if ($c === $inner) $inner = null; }
                    elseif ('"' === $c || "'" === $c) $inner = $c;
                    elseif ('(' === $c || '[' === $c) ++$level;
                    elseif (')' === $c || ']' === $c) --$level;
                }
                if (0 !== $level) return array();
                $argument = trim(substr($compound, $open, $end - 1 - $open));
                if (1 === preg_match('/^\.(-?[_a-zA-Z][\w-]*)$/D', $argument, $match)) $guards[] = array('class', $match[1]);
                elseif (1 === preg_match('/^\[\s*style\s*\*=\s*(?:"([^"\\\\]+)"|\'([^\'\\\\]+)\'|([\w-]+))\s*\]$/D', $argument, $match)) $guards[] = array('style', $match[1] . ($match[2] ?? '') . ($match[3] ?? ''));
                $i = $end - 1;
                continue;
            }
            if ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
        }
        return $guards;
    }
}
