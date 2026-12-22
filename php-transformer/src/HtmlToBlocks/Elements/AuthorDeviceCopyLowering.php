<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutGeometryState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * One document can ship the same content twice, a desktop copy and a mobile
 * copy, with media queries showing exactly one copy at each width. Lowered
 * as written, the page holds two editable blocks, and editing one leaves the
 * other width's copy stale.
 *
 * Sibling copies with the same structure, text and image sources whose own
 * `display` never shows both at one width become one: the copy shown
 * at rest stays (the first when both or neither are), and at the widths only
 * the dropped copy showed, each kept element takes the declarations the
 * dropped copy resolved to there, as conditional carrier rules. Copies visible
 * at the same width are repeated content and stay separate. So do copies with
 * other content between them: one block cannot hold both places in the reading
 * order. Capture-tagged device variants are owned elsewhere.
 */
final class AuthorDeviceCopyLowering
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly LayoutGeometryState $geometry
    ) {
    }

    /** Whether any copy was dropped. */
    public function lower(DOMElement $root, string $authorCss): bool
    {
        // Without a media query no copy can be hidden at some width only.
        if (false === stripos($authorCss, '@media')) return false;
        $folded = false;
        $parents = array();
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && $element->childElementCount > 1) $parents[] = $element;
        }
        foreach ($parents as $parent) {
            if (!$parent->isConnected) continue;
            $copies = array();
            foreach (iterator_to_array($parent->childNodes) as $child) {
                if (!$child instanceof DOMElement || $child->hasAttribute('hidden') || SourceDom::isDeviceVisibilityCarrier($child) || SourceDom::isDocumentVariantRoot($child)) continue;
                $signature = $this->signature($child);
                if (null === $signature) continue;
                foreach ($copies[$signature] ?? array() as $index => $kept) {
                    if (self::separated($kept, $child)) continue;
                    // The copy shown at rest stays: the editor and the design
                    // system read an element's resting presentation.
                    $keepLater = !$this->showsAtRest($kept) && $this->showsAtRest($child);
                    if ($keepLater ? $this->fold($child, $kept) : $this->fold($kept, $child)) {
                        if ($keepLater) $copies[$signature][$index] = $child;
                        $folded = true;
                        continue 2;
                    }
                }
                $copies[$signature][] = $child;
            }
        }

        return $folded;
    }

    /**
     * Structure, text and image sources, or null for a copy with neither text
     * nor media. Copies holding links are menus and chrome, which navigation
     * and global shell normalization own.
     */
    private function signature(DOMElement $element): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
        $parts = array(strtolower($element->tagName));
        $media = false;
        foreach (array_merge(array($element), iterator_to_array($element->getElementsByTagName('*'))) as $index => $descendant) {
            $tag = strtolower($descendant->tagName);
            if ('nav' === $tag || ('a' === $tag && $descendant->hasAttribute('href'))) return null;
            if (0 < $index) $parts[] = $tag;
            if ('img' === $tag) {
                $parts[] = $descendant->getAttribute('src');
                $media = true;
            }
        }

        return '' === $text && !$media ? null : $text . "\0" . implode("\0", $parts);
    }

    /** Whether the element's own unconditional `display` draws a box. */
    private function showsAtRest(DOMElement $element): bool
    {
        return 'none' !== CssValueInspector::declared($this->styleResolver->resolvedPresentationDeclarations($element), 'display');
    }

    /** Whether an element or text stands between two siblings, `$first` leading. */
    private static function separated(DOMElement $first, DOMElement $second): bool
    {
        for ($node = $first->nextSibling; null !== $node && $node !== $second; $node = $node->nextSibling) {
            if ($node instanceof DOMElement) {
                if (!in_array(strtolower($node->tagName), array('script', 'style', 'template'), true)) return true;
            } elseif (XML_COMMENT_NODE !== $node->nodeType && '' !== trim((string) $node->textContent)) {
                return true;
            }
        }

        return false;
    }

    /** Drop `$copy` into `$kept` when their visibility never overlaps. */
    private function fold(DOMElement $kept, DOMElement $copy): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $pairs = array_map(null, array_merge(array($kept), iterator_to_array($kept->getElementsByTagName('*'))), array_merge(array($copy), iterator_to_array($copy->getElementsByTagName('*'))));
        $widths = array(StyleResolver::MOBILE_REFERENCE_WIDTH);
        foreach (array_merge(...$pairs) as $element) {
            array_push($widths, ...$conditional->propertyViewportWidths($element, array_keys($conditional->authorDeclaredValuesAtAnyViewport($element, null))));
        }
        $widths = array_values(array_unique($widths, SORT_REGULAR));
        sort($widths, SORT_NUMERIC);

        // Per width the dropped copy shows at, what each kept element must restate.
        $restated = array();
        $keptShows = $copyShows = false;
        foreach ($widths as $index => $width) {
            $keptVisible = $conditional->displaysAtWidth($kept, $width);
            $copyVisible = $conditional->displaysAtWidth($copy, $width);
            if ($keptVisible && $copyVisible) return false;
            $keptShows = $keptShows || $keptVisible;
            $copyShows = $copyShows || $copyVisible;
            if (!$copyVisible) continue;
            foreach ($pairs as $path => [$keptElement, $copyElement]) {
                // A declaration only the kept copy makes is reverted to what
                // the dropped copy had without it.
                $keptDeclarations = $conditional->resolvedDeclarationsAtWidth($keptElement, $width);
                $declarations = array_diff_assoc(
                    $conditional->resolvedDeclarationsAtWidth($copyElement, $width) + array_fill_keys(array_keys($keptDeclarations), 'revert'),
                    $keptDeclarations
                );
                if (array() !== $declarations) $restated[$path][$index] = $declarations;
            }
        }
        if (!$keptShows || !$copyShows) return false;

        foreach ($restated as $path => $byWidth) {
            $css = '';
            foreach ($this->ranges($widths, $byWidth) as [$query, $declarations]) {
                $body = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . preg_replace('/\s*!important\s*$/i', '', $value) . '!important', array_keys($declarations), $declarations));
                $css .= ('' === $query ? '' : '@media ' . $query . '{') . ".\0{" . $body . '}' . ('' === $query ? '' : '}');
            }
            if ('' === $css) continue;
            // Source classes pass into className; generated geometry carriers do not.
            $carrier = 'be-device-copy-' . substr(hash('sha256', $css), 0, 16);
            $this->geometry->registerRule($carrier, str_replace("\0", $carrier, $css));
            $element = $pairs[$path][0];
            $element->setAttribute('class', SourceDom::mergeClassNames($element->getAttribute('class'), $carrier));
        }
        $copy->parentNode?->removeChild($copy);

        return true;
    }

    /**
     * Consecutive sampled widths restating the same declarations, as media
     * queries. A range ends just before the next sampled width.
     *
     * @param list<float> $widths
     * @param array<int, array<string, string>> $byWidth
     * @return list<array{0: string, 1: array<string, string>}>
     */
    private function ranges(array $widths, array $byWidth): array
    {
        $ranges = array();
        $last = count($widths) - 1;
        foreach ($byWidth as $index => $declarations) {
            $previous = array() === $ranges ? null : $ranges[ count($ranges) - 1 ];
            if (null !== $previous && $previous[1] === $index - 1 && $previous[2] === $declarations) {
                $ranges[ count($ranges) - 1 ][1] = $index;
                continue;
            }
            $ranges[] = array($index, $index, $declarations);
        }

        return array_map(static function (array $range) use ($widths, $last): array {
            $features = array();
            if (0 < $range[0]) $features[] = '(min-width:' . $widths[ $range[0] ] . 'px)';
            if ($last > $range[1]) $features[] = '(max-width:' . ($widths[ $range[1] + 1 ] - 0.02) . 'px)';
            return array(implode(' and ', $features), $range[2]);
        }, $ranges);
    }
}
