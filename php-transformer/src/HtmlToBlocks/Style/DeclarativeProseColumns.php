<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFluidLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * Resolve only normal block flow, stretched single-column flex flow, single
 * line flex rows whose items have definite bases, and explicit grids
 * (`<n>fr`, `minmax(0, <n>fr)`, length or percentage tracks, items
 * auto-placed or placed by their start line), with relative offsets; unknown
 * layouts fail closed.
 */
final class DeclarativeProseColumns
{
    /**
     * The widest body paragraph's column at each resolved viewport, when one
     * is placed off centre. A column centred at every resolved viewport is
     * constrained layout's native shape: it is reported as its width at the
     * widest of them instead, when a box narrows it.
     *
     * @return array{columns:list<array{viewport:int,left:float,width:float}>,centered_width:?float}
     */
    public static function collect(DOMElement $body, StyleResolver $resolver): array
    {
        $columns = array();
        // A paragraph authored later carries no source class: only the rules a
        // bare paragraph matches style it.
        $bare = $body->ownerDocument?->createElement('p') ?: null;
        $rem = $resolver->typography()->documentRootFontSize($body);
        foreach (array(390, 1440) as $viewport) {
            $best = null;
            // Declared values at this viewport, custom properties resolved.
            $declared = static fn(DOMElement $element, array $properties): array => array_map(static fn(string $value): string => str_contains($value, 'var(') ? $resolver->customProperties->resolveAtViewport($value, $element, $viewport) : $value, $resolver->authorViewport->atViewport($element, $properties, $viewport));
            $visit = function (DOMElement $element, float $left, float $available, bool $flexItem = false, bool $gridItem = false, ?float $used = null, bool $narrowed = false) use (&$visit, &$best, $resolver, $viewport, $bare, $rem, $declared): void {
                $properties = array('display', 'position', 'left', 'right', 'visibility', 'width', 'max-width', 'padding', 'padding-left', 'padding-right', 'margin', 'margin-left', 'margin-right', 'margin-inline', 'grid-template-columns', 'gap', 'column-gap', 'flex-direction', 'flex-flow', 'flex-wrap', 'justify-content', 'align-items', 'align-self', 'justify-self', 'grid-column-start', 'grid-column', 'grid-area');
                $s = $declared($element, $properties);
                $tag = strtolower($element->tagName);
                if (in_array($tag, array('header', 'footer', 'nav', 'aside', 'form'), true) || $element->hasAttribute('hidden') || in_array($s['display'] ?? '', array('none', 'inline-flex'), true) || in_array($s['position'] ?? '', array('absolute', 'fixed'), true) || 'hidden' === ($s['visibility'] ?? '')) return;
                // A column flex container stretches each item across its inline
                // size, as block flow does; a row places its items side by side.
                $flex = 'flex' === ($s['display'] ?? '');
                $row = $flex && !self::stretchedColumn($s);
                if ($row && !self::singleLineRow($s)) return;
                if ($flexItem && !in_array(strtolower(trim($s['align-self'] ?? '')), array('', 'auto', 'normal', 'stretch'), true)) return;
                // A grid item starts at its track's start edge unless aligned
                // elsewhere in it.
                if ($gridItem && !in_array(strtolower(trim($s['justify-self'] ?? '')), array('', 'auto', 'normal', 'stretch', 'start', 'self-start', 'flex-start', 'left'), true)) return;
                // A contents box generates no box: its children lay out in
                // the containing block it was given.
                if ('contents' === ($s['display'] ?? '')) {
                    foreach ($element->childNodes as $child) if ($child instanceof DOMElement) $visit($child, $left, $available, $flexItem, $gridItem, $used, $narrowed);
                    return;
                }
                $length = static fn(string $value): ?float => CssFluidLength::evaluate($value, $viewport, 900, $available, null, $rem);
                $margin = CssValueSplitter::splitTopLevelWhitespace(trim($s['margin'] ?? '0')) ?: array('0');
                $inline = CssValueSplitter::splitTopLevelWhitespace(trim($s['margin-inline'] ?? ''));
                $ml = $s['margin-left'] ?? $inline[0] ?? ($margin[3] ?? $margin[1] ?? $margin[0]);
                $mr = $s['margin-right'] ?? $inline[1] ?? $inline[0] ?? ($margin[1] ?? $margin[0]);
                // An auto-width box fills its containing block less its own
                // non-auto horizontal margins; a flex item's size is the flex
                // line's to give.
                $fill = $available - ('auto' === $ml ? 0 : ($length($ml) ?? 0)) - ('auto' === $mr ? 0 : ($length($mr) ?? 0));
                $width = null !== $used ? $used : (isset($s['width']) && 'auto' !== strtolower(trim($s['width'])) ? $length($s['width']) : $fill);
                if (null === $width) return;
                // Native paragraphs occupy their containing block's column; a
                // max-width a bare paragraph also gets styles authored ones in
                // place. One its own source classes give it narrows the column.
                if (isset($s['max-width']) && null !== ($max = $length($s['max-width']))) {
                    if ('p' !== $tag || null === $bare || ($resolver->authorViewport->atViewport($bare, array('max-width'), $viewport)['max-width'] ?? null) !== $s['max-width']) $width = min($width, $max);
                }
                // A box narrower than the space it fills authors a column; one
                // only margins or padding inset spans the viewport.
                $narrowed = $narrowed || $width < $fill - 1;
                $left += 'auto' === $ml ? max(0, ($available - $width) / 2) : ($length($ml) ?? 0);
                // A relatively positioned box renders shifted by its offset,
                // its content with it.
                if ('relative' === ($s['position'] ?? '')) {
                    $offset = isset($s['left']) && 'auto' !== $s['left'] ? $length($s['left']) : (isset($s['right']) && 'auto' !== $s['right'] && null !== ($right = $length($s['right'])) ? -$right : 0.0);
                    if (null === $offset) return;
                    $left += $offset;
                }
                $padding = CssValueSplitter::splitTopLevelWhitespace(trim($s['padding'] ?? '0')) ?: array('0');
                $pl = $length($s['padding-left'] ?? ($padding[3] ?? $padding[1] ?? $padding[0])) ?? 0;
                $pr = $length($s['padding-right'] ?? ($padding[1] ?? $padding[0])) ?? 0;
                $left += $pl;
                $width -= $pl + $pr;
                if ('p' === $tag && '' !== trim($element->textContent) && $width > ($best['width'] ?? 0) && $left >= 0 && $left + $width <= $viewport + 1) $best = array('viewport' => $viewport, 'left' => $left, 'width' => $width, 'narrowed' => $narrowed);
                $children = array_values(iterator_to_array($element->childNodes));
                $children = array_values(array_filter($children, static fn($child): bool => $child instanceof DOMElement));
                $gap = $length($s['column-gap'] ?? $s['gap'] ?? '0') ?? 0;
                $tracks = null;
                if ('grid' === ($s['display'] ?? '')) {
                    // Fixed tracks (lengths, or percentages of the grid's
                    // content box) take their size; flexible tracks share
                    // what remains.
                    $sizes = $fractions = array();
                    foreach (CssValueSplitter::splitTopLevelWhitespace(trim($s['grid-template-columns'] ?? '')) as $track) {
                        $fraction = self::fraction($track);
                        $size = null === $fraction ? CssFluidLength::evaluate($track, $viewport, 900, $width, null, $rem) : null;
                        if (null === $fraction && (null === $size || $size < 0)) return;
                        $sizes[] = $size;
                        $fractions[] = $fraction ?? 0.0;
                    }
                    if (array() === $sizes) return;
                    $free = max(0.0, $width - $gap * (count($sizes) - 1) - array_sum(array_filter($sizes, 'is_float')));
                    $flexible = array_sum($fractions);
                    $tracks = array();
                    foreach ($sizes as $index => $size) $tracks[] = $size ?? ($flexible > 0 ? $free * $fractions[$index] / $flexible : 0.0);
                }
                if ($row) {
                    // In-flow items take their definite basis (a definite
                    // width under an auto basis) and margins, then share the
                    // remaining space by their grow factors; a line that
                    // overflows or packs leftover space elsewhere is unknown.
                    $items = array();
                    foreach ($children as $child) {
                        $c = $declared($child, array('display', 'position', 'flex', 'flex-grow', 'flex-basis', 'width', 'margin', 'margin-left', 'margin-right'));
                        if ('none' === ($c['display'] ?? '') || in_array($c['position'] ?? '', array('absolute', 'fixed'), true)) continue;
                        if (null === ($item = self::flexItem($c))) return;
                        [$grow, $basis] = $item;
                        if ('auto' === $basis) $basis = $c['width'] ?? 'auto';
                        $size = CssFluidLength::evaluate($basis, $viewport, 900, $width, null, $rem);
                        $margins = CssValueSplitter::splitTopLevelWhitespace(trim($c['margin'] ?? '0')) ?: array('0');
                        $outer = 0.0;
                        $autoMargin = false;
                        foreach (array($c['margin-left'] ?? ($margins[3] ?? $margins[1] ?? $margins[0]), $c['margin-right'] ?? ($margins[1] ?? $margins[0])) as $side) {
                            if ('auto' === $side) { $autoMargin = true; continue; }
                            if (null === ($side = CssFluidLength::evaluate($side, $viewport, 900, $width, null, $rem))) return;
                            $outer += $side;
                        }
                        if (null === $size || $size < 0) return;
                        $items[] = array($child, $grow, $size, $outer, $autoMargin);
                    }
                    $free = $width - $gap * max(0, count($items) - 1) - array_sum(array_map(static fn(array $item): float => $item[2] + $item[3], $items));
                    $grows = array_sum(array_column($items, 1));
                    // Leftover space goes to auto margins or justify-content,
                    // which this does not place.
                    $leftover = $free > 1 && 0.0 === (float) $grows;
                    if ($free < -1 || ($leftover && (in_array(true, array_column($items, 4), true) || !in_array(strtolower(trim($s['justify-content'] ?? '')), array('', 'normal', 'start', 'flex-start', 'left'), true)))) return;
                    $offset = 0.0;
                    foreach ($items as [$child, $grow, $size, $outer]) {
                        $size += $grows > 0 ? max(0.0, $free) * $grow / $grows : 0.0;
                        $visit($child, $left + $offset, $size + $outer, false, false, $size, $narrowed);
                        $offset += $size + $outer + $gap;
                    }
                    return;
                }
                $auto = 0;
                foreach ($children as $child) {
                    if (null === $tracks) { $visit($child, $left, $width, $flex, false, null, $narrowed); continue; }
                    // Auto-placed items fill the tracks in order, row by row;
                    // an item may name its start line.
                    $column = self::startLine($resolver->authorViewport->atViewport($child, array('grid-column-start', 'grid-column', 'grid-area'), $viewport));
                    $column ??= $auto++ % count($tracks);
                    if ($column < count($tracks) && $tracks[$column] > 0) {
                        $offset = array_sum(array_slice($tracks, 0, $column)) + $column * $gap;
                        $visit($child, $left + $offset, $tracks[$column], false, true, null, $narrowed);
                    }
                }
            };
            $visit($body, 0, $viewport);
            if (null !== $best) $columns[] = $best;
        }
        // Constrained layout centres its column, so a centred column needs
        // only its width, and only when a box narrows it: one only margins
        // or padding inset is the page's full width. An off-centre one keeps
        // its margins, at every viewport the column is resolved at.
        $centered = static fn(array $column): bool => abs($column['left'] - ($column['viewport'] - $column['left'] - $column['width'])) <= 1;
        $widest = array() === $columns ? null : $columns[count($columns) - 1];
        $strip = static fn(array $column): array => array('viewport' => $column['viewport'], 'left' => $column['left'], 'width' => $column['width']);
        if (array() === array_filter($columns, static fn(array $column): bool => !$centered($column))) return array('columns' => array(), 'centered_width' => null !== $widest && $widest['narrowed'] ? $widest['width'] : null);
        return array('columns' => array_map($strip, $columns), 'centered_width' => null);
    }

    /**
     * A flexible track's fraction: `<n>fr`, or `minmax(<min>, <n>fr)` with a
     * zero or automatic minimum, which shares free space the same way.
     */
    private static function fraction(string $track): ?float
    {
        $track = strtolower(trim($track));
        if (1 === preg_match('/^(\d*\.?\d+)fr$/', $track, $match)) return (float) $match[1];
        if (1 === preg_match('/^minmax\(\s*(?:0|0px|auto)\s*,\s*(\d*\.?\d+)fr\s*\)$/', $track, $match)) return (float) $match[1];
        return null;
    }

    /**
     * The zero-based column track a grid item names as its start line, or
     * null when it is auto-placed.
     *
     * @param array<string,string> $s
     */
    private static function startLine(array $s): ?int
    {
        $start = $s['grid-column-start'] ?? null;
        if (null === $start && isset($s['grid-column'])) $start = explode('/', $s['grid-column'])[0];
        if (null === $start && isset($s['grid-area'])) $start = explode('/', $s['grid-area'])[1] ?? null;
        return null !== $start && 1 === preg_match('/^\s*([1-9]\d*)\s*$/', $start, $match) ? (int) $match[1] - 1 : null;
    }

    /** @param array<string,string> $s */
    private static function singleLineRow(array $s): bool
    {
        $flow = preg_split('/\s+/', strtolower(trim(($s['flex-direction'] ?? '') . ' ' . ($s['flex-flow'] ?? '') . ' ' . ($s['flex-wrap'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        return array() === array_diff($flow, array('row', 'nowrap'));
    }

    /**
     * A flex item's grow factor and basis from `flex`, `flex-grow` and
     * `flex-basis`, or null when they are not plain values.
     *
     * @param array<string,string> $c
     * @return array{0:float,1:string}|null
     */
    private static function flexItem(array $c): ?array
    {
        $grow = 0.0;
        $basis = 'auto';
        $flex = strtolower(trim($c['flex'] ?? ''));
        if ('' !== $flex) {
            $parts = CssValueSplitter::splitTopLevelWhitespace($flex);
            if ('none' === $flex) $parts = array('0', '0', 'auto');
            elseif ('auto' === $flex) $parts = array('1', '1', 'auto');
            elseif ('initial' === $flex) $parts = array('0', '1', 'auto');
            elseif (!is_numeric($parts[0])) array_unshift($parts, '1', '1');
            if (!is_numeric($parts[0]) || (isset($parts[1]) && !is_numeric($parts[1])) || count($parts) > 3) return null;
            $grow = (float) $parts[0];
            $basis = $parts[2] ?? '0%';
        }
        if (isset($c['flex-grow'])) {
            if (!is_numeric(trim($c['flex-grow']))) return null;
            $grow = (float) trim($c['flex-grow']);
        }
        if (isset($c['flex-basis'])) $basis = strtolower(trim($c['flex-basis']));
        return array($grow, 'content' === $basis ? 'auto' : $basis);
    }

    /** @param array<string,string> $s */
    private static function stretchedColumn(array $s): bool
    {
        $direction = preg_split('/\s+/', strtolower(trim(($s['flex-direction'] ?? '') . ' ' . ($s['flex-flow'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        if (array() === array_intersect($direction, array('column', 'column-reverse')) || array() !== array_intersect($direction, array('row', 'row-reverse'))) return false;
        return in_array(strtolower(trim($s['align-items'] ?? '')), array('', 'normal', 'stretch'), true);
    }
}
