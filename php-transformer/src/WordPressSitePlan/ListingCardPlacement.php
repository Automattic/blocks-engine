<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * A script-driven gallery places each card at its own offsets inside a box of
 * a fixed height. A post template repeats one card, so every post would land
 * on the same spot. The offsets describe rows and columns: the post template
 * becomes that grid, its card flows, and the box can grow.
 */
final class ListingCardPlacement
{
    private const GEOMETRY = '/(?<![\w-])be-inline-geometry-[0-9a-f]{16}(?:-[0-9a-f]{16})?(?![\w-])/';
    private const PROPERTIES = array('position', 'inset', 'top', 'left', 'width', 'height');
    private const GRID = '.wp-block-post-template.is-layout-grid';

    /** @var array<string,array<string,string>> Declarations by geometry class. */
    private array $geometry;

    /** @var array<string,string> Grid gap by the placed box's own classes. */
    private array $gaps = array();

    /** @var array<string,string> Declarations that release a class inside a card, by class. */
    private array $cards = array();

    /** @var array<string,string> Declarations that let a list's box grow, by class. */
    private array $boxes = array();

    /** @param array<int,array<string,mixed>> $assets */
    public function __construct(array $assets = array())
    {
        $this->geometry = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !str_contains($asset['content'], 'be-inline-geometry-')) continue;
            $css = $asset['content'];
            foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
                if ('{' !== $css[$boundary]) continue;
                $classes = self::subjects(substr($css, $start, $boundary - $start));
                if (array() === $classes) continue;
                foreach (CssRuleAnalyzer::declarations(substr($css, $boundary + 1, $end - $boundary - 1), self::PROPERTIES) as ['name' => $name, 'value' => $value]) {
                    foreach ($classes as $class) $this->geometry[$class][$name] = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value)));
                }
            }
        }
    }

    /**
     * The post template's layout for cards placed by offsets, or null when
     * the cards already flow.
     *
     * @param list<array{offset:int,length:int}> $cards In document order.
     * @return array{layout:array<string,mixed>,style?:array<string,mixed>}|null
     */
    public function grid(BlockMarkupIndex $index, array $cards): ?array
    {
        $boxes = array();
        foreach ($cards as $card) {
            $box = $this->placedBox($index, $card);
            if (null === $box) return null;
            $boxes[] = $box;
        }
        if (array() === $boxes) return null;
        $lefts = array_values(array_unique(array_column($boxes, 'left')));
        sort($lefts);
        $columns = count($lefts);
        $key = $columns . ' ' . $boxes[0]['key'];
        $gap = self::gap($boxes, $lefts);
        // One card shows no gap; another list of the same cards does.
        if (1 === count($boxes)) {
            foreach ($this->gaps as $known => $value) if (str_ends_with($known, ' ' . $boxes[0]['key'])) { $gap = $value; $columns = (int) $known; break; }
        } elseif (null !== $gap) {
            $this->gaps[$key] = $gap;
        }
        $release = 'position:relative!important;inset:auto!important' . (1 === count(array_unique(array_column($boxes, 'height'))) ? '' : ';height:auto!important');
        foreach ($boxes as $box) foreach ($box['classes'] as $class) $this->cards[$class] = $release;
        $bottom = max(array_map(static fn(array $box): float => $box['top'] + $box['height'], $boxes));
        for ($parent = $index->parent($cards[0]); null !== $parent; $parent = $index->parent($parent)) {
            foreach ($this->classes($index, $parent) as $class) {
                $height = self::pixels($this->geometry[$class]['height'] ?? '');
                // A shorter box clips or scrolls its list.
                if (null !== $height && $height + 2 >= $bottom) $this->boxes[$class] = 'height:auto!important;min-height:' . $this->geometry[$class]['height'] . '!important';
            }
        }
        $grid = array('layout' => array('type' => 'grid', 'columnCount' => $columns));
        if (null !== $gap) $grid = array('style' => array('spacing' => array('blockGap' => $gap))) + $grid;

        return $grid;
    }

    /** @param list<array<string,mixed>> $assets @return list<array<string,mixed>> */
    public function project(array $assets): array
    {
        if (array() === $this->cards) return $assets;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !str_contains($asset['content'], 'be-inline-geometry-')) continue;
            $content = $transformer->transformStyleRules($asset['content'], function (string $prelude, string $body): string {
                $rule = $prelude . '{' . $body . '}';
                if (array() === CssRuleAnalyzer::declarations($body, self::PROPERTIES)) return $rule;
                foreach (CssValueSplitter::splitTopLevel($prelude, array(',')) as $selector) {
                    $class = self::subjects($selector)[0] ?? null;
                    if (null === $class) continue;
                    $selector = trim($selector);
                    if (isset($this->cards[$class])) $rule .= $selector . ':is(' . self::GRID . ' *){' . $this->cards[$class] . '}';
                    if (isset($this->boxes[$class])) $rule .= $selector . ':has(' . self::GRID . '){' . $this->boxes[$class] . '}';
                }
                return $rule;
            });
            if ($content !== $asset['content']) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $content);
        }

        return $assets;
    }

    /**
     * The absolutely placed box that holds the whole card: its root, or the
     * only block inside it.
     *
     * @param array{offset:int,length:int} $card
     * @return array{left:float,top:float,width:float,height:float,classes:list<string>,key:string}|null
     */
    private function placedBox(BlockMarkupIndex $index, array $card): ?array
    {
        $range = null;
        foreach ($index->ranges() as $candidate) if ($candidate['offset'] === $card['offset']) { $range = $candidate; break; }
        for (; null !== $range; $range = 1 === count($children = $index->children($range)) ? $children[0] : null) {
            $classes = $this->classes($index, $range);
            $box = array_merge(array(), ...array_map(fn(string $class): array => $this->geometry[$class], $classes));
            if ('absolute' !== ($box['position'] ?? null)) continue;
            $inset = preg_split('/\s+/', $box['inset'] ?? '') ?: array();
            $sides = array(
                'top' => self::pixels($box['top'] ?? $inset[0] ?? ''),
                'left' => self::pixels($box['left'] ?? $inset[3] ?? $inset[1] ?? $inset[0] ?? ''),
                'width' => self::pixels($box['width'] ?? ''),
                'height' => self::pixels($box['height'] ?? ''),
            );
            if (in_array(null, $sides, true)) return null;
            $own = (string) preg_replace(self::GEOMETRY, '', $this->className($index, $range));
            return $sides + array('classes' => $classes, 'key' => trim((string) preg_replace('/\s+/', ' ', $own)));
        }

        return null;
    }

    /**
     * The gap of boxes that fill rows from left to right, or null when their
     * offsets describe no such grid.
     *
     * @param list<array{left:float,top:float,width:float,height:float}> $boxes
     * @param list<float> $lefts
     */
    private static function gap(array $boxes, array $lefts): ?string
    {
        $columns = count($lefts);
        $rows = array();
        $across = array();
        foreach ($boxes as $position => $box) {
            if ($box['left'] !== $lefts[$position % $columns]) return null;
            if ($position % $columns > 0) {
                $previous = $boxes[$position - 1];
                if (abs($previous['top'] - $box['top']) > 1) return null;
                $across[] = $box['left'] - $previous['left'] - $previous['width'];
            }
            if ($position >= $columns) $rows[] = $box['top'] - $boxes[$position - $columns]['top'] - $boxes[$position - $columns]['height'];
        }
        foreach (array($rows, $across) as $gaps) if (array() !== $gaps && (min($gaps) < 0 || max($gaps) - min($gaps) > 1)) return null;
        $size = static fn(array $gaps): string => round($gaps[0], 2) . 'px';
        if (array() === $rows && array() === $across) return null;

        return $size(array() === $rows ? $across : $rows) . (array() === $across || array() === $rows || $size($rows) === $size($across) ? '' : ' ' . $size($across));
    }

    /** @param array{offset:int,length:int} $range @return list<string> Geometry classes whose declarations are known. */
    private function classes(BlockMarkupIndex $index, array $range): array
    {
        preg_match_all(self::GEOMETRY, $this->className($index, $range), $matches);

        return array_values(array_filter(array_unique($matches[0]), fn(string $class): bool => isset($this->geometry[$class])));
    }

    /** @param array{offset:int,length:int} $range */
    private function className(BlockMarkupIndex $index, array $range): string
    {
        return (string) (PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length']))['className'] ?? '');
    }

    private static function pixels(string $value): ?float
    {
        return 1 === preg_match('/^(-?\d+(?:\.\d+)?)(?:px)?$/D', $value, $match) && ('0' === $match[1] || str_ends_with($value, 'px')) ? (float) $match[1] : null;
    }

    /** @return list<string> The geometry class each selector styles, where it names one. */
    private static function subjects(string $prelude): array
    {
        $classes = array();
        foreach (CssValueSplitter::splitTopLevel((string) preg_replace('~/\*.*?\*/~s', '', $prelude), array(',')) as $selector) {
            if (1 === preg_match('/(?:^|\s)(?:\.(be-inline-geometry-[0-9a-f-]+))+(?::where\([^()]*(?:\([^()]*\)[^()]*)*\))?$/', trim($selector), $match)) $classes[] = $match[1];
        }

        return $classes;
    }
}
