<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * States a block style that repeats across blocks once, in theme.json, and
 * drops it from those blocks' inline style (#7120, #7274). Two forms:
 *
 * - Block-type style (`styles.blocks.<block>`): only the declarations every
 *   block of the type carries on the whole site, so it restyles no block and
 *   a block an owner adds looks like the others. Limited to types with one
 *   job (DEFAULT_TYPES); a general container or text block never gets one.
 * - Block style variation (`styles.blocks.<block>.variations.<slug>`): an
 *   identical style set on several blocks, which get `is-style-<slug>`. It is
 *   opt-in, so it reaches only the blocks that carry its class.
 *
 * WordPress prints both at specificity 0-1-0, in Global Styles and after it,
 * on the frontend and in the editor canvas, behind the source sheets. An
 * inline value moves only when no delivered rule that reaches the block could
 * win over that with another value (see candidates()); a block with its own
 * value keeps it inline, which still wins.
 *
 * @internal
 */
final class RepeatedBlockStyles
{
    /**
     * Block types that may get a block-type style. Each is one part of one
     * widget, so a value all of them share is that widget's design.
     */
    private const DEFAULT_TYPES = array('core/accordion-item', 'core/accordion-heading', 'core/details');

    /**
     * The root tag each block type's selector reaches (`p`,
     * `.wp-block-list > li`, the block class for the others), and the style
     * families a type's root selector carries when its other supports target
     * an inner element (image borders and dimensions style the `img`, an
     * accordion heading's padding its toggle).
     */
    private const VARIATION_ROOTS = array(
        'core/paragraph' => array('tag' => 'p'),
        'core/heading' => array('class' => 'wp-block-heading'),
        'core/list' => array('class' => 'wp-block-list'),
        'core/list-item' => array('tag' => 'li', 'parent_class' => 'wp-block-list'),
        'core/image' => array('class' => 'wp-block-image', 'families' => array('spacing' => array('margin'))),
        'core/group' => array('class' => 'wp-block-group'),
        'core/details' => array('class' => 'wp-block-details'),
        'core/accordion-item' => array('class' => 'wp-block-accordion-item'),
        'core/accordion-heading' => array('class' => 'wp-block-accordion-heading', 'families' => array('typography' => array('fontFamily', 'fontSize', 'fontStyle', 'fontWeight', 'lineHeight', 'textTransform'))),
    );

    /** Group tags with no user-agent margin. */
    public const MARGINLESS_GROUP_TAGS = array('div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'nav');

    private const MIN_REPEATS = 2;

    /**
     * @param array<string,array{markup:string}> $documents Emitted documents by key.
     * @param list<string> $observed Other emitted markup the theme renders, read but never rewritten.
     * @param list<array<string,mixed>> $assets Delivered stylesheet assets.
     * @param list<string> $anchors Block markup runtime bindings search for.
     * @param array<string,mixed> $theme The theme.json the hoisted styles merge into.
     * @return array{markup:array<string,string>,blocks:array<string,array<string,mixed>>}
     */
    public static function hoist(array $documents, array $observed, array $assets, array $anchors = array(), array $theme = array()): array
    {
        [$rules, $styleTests, $constants] = self::rules($assets);
        $candidates = self::candidates($documents, $rules, $styleTests, $constants, $anchors, $theme);
        $defaults = self::defaults($documents, $observed, $candidates, $theme);
        foreach ($candidates as $index => $block) $candidates[$index]['moved'] = self::withoutPaths($block['moved'], $defaults[$block['name']] ?? array());
        [$variations, $slugs] = self::variations($candidates);
        $edits = array();
        foreach ($candidates as $index => $block) {
            $slug = $slugs[$index] ?? null;
            $shared = array_replace_recursive($defaults[$block['name']] ?? array(), null === $slug ? array() : $block['moved']);
            if (array() !== $shared) $edits[$block['document']][$block['offset']] = array($block, $slug, $shared);
        }
        $markup = array();
        foreach ($edits as $key => $changes) {
            krsort($changes);
            $markup[$key] = $documents[$key]['markup'];
            foreach ($changes as [$block, $slug, $shared]) $markup[$key] = self::withSharedStyle($markup[$key], $block, $slug, $shared);
        }
        return array('markup' => $markup, 'blocks' => array_replace_recursive($defaults, $variations));
    }

    /**
     * Block-type styles: the declarations every block of a type carries.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function defaults(array $documents, array $observed, array $candidates, array $theme): array
    {
        $blocks = array();
        $exposed = array();
        foreach (array_merge(array_column($documents, 'markup'), $observed) as $markup) {
            foreach (self::DEFAULT_TYPES as $type) {
                $class = self::VARIATION_ROOTS[$type]['class'];
                if (!str_contains($markup, $class)) continue;
                $exposed[$type] = ($exposed[$type] ?? 0) + (int) preg_match_all('/\sclass="(?:[^"]*\s)?' . $class . '(?:\s[^"]*)?"/', $markup);
            }
            if (array() === $exposed) continue;
            foreach (self::blocks($markup) as $block) if (in_array($block['name'], self::DEFAULT_TYPES, true)) $blocks[$block['name']][] = $block;
        }
        $styles = array();
        foreach ($blocks as $type => $typed) {
            // An element the selector reaches that is no block of the type.
            if (count($typed) !== ($exposed[$type] ?? 0)) continue;
            $shared = null;
            foreach ($typed as $block) {
                $style = self::partition(self::styleOf($block))[0];
                $shared = null === $shared ? $style : self::commonStyle($shared, $style);
            }
            $shared = self::withoutPaths($shared ?? array(), $theme['styles']['blocks'][$type] ?? array());
            $moving = array_filter($candidates, static fn(array $block): bool => $block['name'] === $type);
            if (array() !== $shared && count($moving) >= self::MIN_REPEATS && null !== self::styleDeclarations($shared)) $styles[$type] = $shared;
        }
        return $styles;
    }

    /** @return array<string,mixed> A block's `style` attribute. */
    private static function styleOf(array $block): array
    {
        return json_decode(json_encode($block['attributes']->style ?? new \stdClass(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The style values both sets hold. */
    private static function commonStyle(array $a, array $b): array
    {
        $common = array();
        foreach ($a as $key => $value) {
            if (is_array($value)) $value = is_array($b[$key] ?? null) ? self::commonStyle($value, $b[$key]) : array();
            elseif ($value !== ($b[$key] ?? null)) continue;
            if (array() !== $value) $common[$key] = $value;
        }
        return $common;
    }

    /** The style without every path another style sets. */
    private static function withoutPaths(array $style, array $dropped): array
    {
        foreach ($style as $key => $value) {
            if (!array_key_exists($key, $dropped)) continue;
            $style[$key] = is_array($value) && is_array($dropped[$key]) ? self::withoutPaths($value, $dropped[$key]) : array();
            if (array() === $style[$key]) unset($style[$key]);
        }
        return $style;
    }

    /**
     * The blocks whose inline style set (colours aside) a theme.json style
     * renders the same. Only root style
     * supports with a proven inline serialization are eligible, and only on
     * blocks whose root tag the type's selector reaches. Colours stay on the
     * block (their `has-*` marker classes are part of its saved markup), and an
     * unknown property leaves the entire set inline.
     *
     * Core prints a variation as `:root :where(<block selector>.is-style-slug)`
     * (0-1-0) after the block type's own style, so it wins over:
     *
     * - top-level element styles, which core prints bare (`h2{…}`,
     *   `h1, h2, h3, h4, h5, h6{…}`, 0-0-1): only block-scoped element
     *   styles (`styles.blocks.<x>.elements.h2`, 0-1-0, printed in another
     *   block's node) compete with a heading variation;
     * - root layout margins (`:root :where(.is-layout-flow) > *`), printed
     *   before every block node. Root `> :first-child` rules are 0-2-0, so
     *   margins move only when the theme suppresses the root block gap
     *   (`styles.spacing.blockGap: false`), and only where `layoutAllows()`
     *   proves no per-container gap rule or alignment reaches the block.
     *
     * Delivered rules are compared per longhand: a rule that reaches the block
     * and can outrank the variation blocks the set only when it sets a moved
     * longhand to a different value. Delivered route CSS follows global styles:
     * equal specificity competes, but non-important rules below 0-1-0 cannot.
     * A rule that tests the `style` attribute itself must match as before.
     *
     * @param array<string,mixed> $theme
     * @return list<array<string,mixed>> Blocks with their `document` and `moved` style.
     */
    private static function candidates(array $documents, array $rules, array $styleTests, array $constants, array $anchors, array $theme): array
    {
        $candidates = array();
        $margins = false === ($theme['styles']['spacing']['blockGap'] ?? null);
        $headingCompetitors = self::headingCompetitors($theme);
        foreach ($documents as $key => $document) {
            $protected = self::protectedRanges($document['markup'], $anchors);
            foreach (self::blocks($document['markup']) as $block) {
                $root = self::VARIATION_ROOTS[$block['name']] ?? null;
                $attrs = $block['attributes'];
                if (null === $root || !$attrs instanceof \stdClass || null === $block['tag'] || !self::variationReaches($block, $root)) continue;
                if (BlockAttributes::encode($attrs) !== $block['json']) continue;
                if (isset($attrs->align) || isset($attrs->metadata->blocksEngineRuntimeAttributes) || str_contains((string) ($attrs->className ?? ''), 'is-style-')) continue;
                $blocked = false;
                foreach ($protected as [$start, $end]) if ($block['offset'] >= $start && $block['offset'] < $end) $blocked = true;
                if ($blocked) continue;
                // Preset attributes stay on the block: they serialize as `has-*`
                // classes, not inline declarations a variation could replace.
                $moved = self::partition(self::styleOf($block))[0];
                if (array() === $moved) continue;
                if (isset($root['families']) && array() !== array_diff_key($moved, $root['families'])) continue;
                foreach ($root['families'] ?? array() as $family => $keys) if (array() !== array_diff_key($moved[$family] ?? array(), array_flip($keys))) $blocked = true;
                $declarations = self::styleDeclarations($moved);
                if ($blocked || null === $declarations || array() === $declarations) continue;
                $classes = self::classes($block['tag']['html']);
                $inline = CssRuleAnalyzer::declarationList(HtmlTagScanner::attribute($block['tag']['html'], 'style'));
                $longhands = array();
                foreach ($declarations as $property => $value) {
                    $matches = array_values(array_filter($inline, static fn(array $d): bool => $d['name'] === $property));
                    if (array(array('name' => $property, 'value' => $value)) !== $matches) $blocked = true;
                    if (str_starts_with($property, 'margin-') && (!$margins || !self::layoutAllows($block, substr($property, 7)))) $blocked = true;
                    // `:root :where(p.has-background)` and
                    // `h2:where(.wp-block-heading).has-background` set padding;
                    // a group's `:where(.wp-block-group.has-background)` always loses.
                    if (str_starts_with($property, 'padding-') && !in_array($block['name'], array('core/group', 'core/accordion-item'), true) && in_array('has-background', $classes, true)) $blocked = true;
                    // Core scopes list borders and shadows to non-nested lists.
                    if ((str_starts_with($property, 'border-') || 'box-shadow' === $property) && in_array($block['name'], array('core/list', 'core/list-item'), true) && $block['list_depth'] > ('core/list' === $block['name'] ? 0 : 1)) $blocked = true;
                    if (in_array($block['name'], array('core/heading', 'core/accordion-heading'), true) && isset($headingCompetitors[$property])) $blocked = true;
                    $value = strtr($value, $constants);
                    $longhands += self::longhands($property, $value) ?? array($property => $value);
                }
                foreach ($rules as $rule) {
                    if ($blocked) break;
                    if ($rule['loses']) continue;
                    if (null === $rule['longhands']) {
                        $competing = array_filter(array_keys($declarations), static fn(string $property): bool => self::competes($property, $rule['property']));
                        if (array() !== $competing && self::ruleReaches($block, $rule)) $blocked = true;
                        continue;
                    }
                    foreach ($rule['longhands'] as $longhand => $value) {
                        if (!isset($longhands[$longhand]) || self::sameCss($value, $longhands[$longhand], $theme)) continue;
                        if (self::ruleReaches($block, $rule)) $blocked = true;
                        break;
                    }
                }
                if ($blocked || self::testsStyle($block, $styleTests, $declarations)) continue;
                $candidates[] = array('document' => $key, 'moved' => $moved) + $block;
            }
        }
        return $candidates;
    }

    /**
     * Whether a delivered selector testing the `style` attribute would match
     * another set of elements once the declarations leave the block.
     */
    private static function testsStyle(array $block, array $styleTests, array $declarations): bool
    {
        if (!isset($block['element']) || array() === $styleTests) return false;
        $element = $block['element'];
        $style = $element->getAttribute('style');
        $kept = self::styleWithout($style, $declarations);
        foreach ($styleTests as [$selector, $subject]) {
            // The type and classes alone rule out an element whose state
            // pseudo-classes cannot be evaluated here.
            if (null !== $subject && !CssSelectorMatcher::matches($element, $subject)['matches']) continue;
            $before = CssSelectorMatcher::matches($element, $selector);
            '' === $kept ? $element->removeAttribute('style') : $element->setAttribute('style', $kept);
            $after = CssSelectorMatcher::matches($element, $selector);
            $element->setAttribute('style', $style);
            if (!$before['supported'] || !$after['supported'] || $before['matches'] !== $after['matches']) return true;
        }
        return false;
    }

    /** @param array<string,string> $declarations */
    private static function styleWithout(string $style, array $declarations): string
    {
        $kept = array_filter(CssRuleAnalyzer::declarationList($style), static fn(array $d): bool => !isset($declarations[$d['name']]));
        return implode(';', array_map(static fn(array $d): string => $d['name'] . ':' . $d['value'], $kept));
    }

    /**
     * Block style variations for the exact style sets that repeat.
     *
     * @return array{0:array<string,array<string,mixed>>,1:array<int,string>} Styles by block, and each moved candidate's slug.
     */
    private static function variations(array $candidates): array
    {
        $groups = array();
        foreach ($candidates as $index => $block) {
            if (array() === $block['moved']) continue;
            self::sortStyle($block['moved']);
            $signature = $block['name'] . ':' . json_encode($block['moved'], JSON_THROW_ON_ERROR);
            $groups[$signature]['style'] = $block['moved'];
            $groups[$signature]['blocks'][$index] = $block;
        }
        $styles = array();
        $slugs = array();
        $used = array();
        // Allocate site-wide names in type/signature order, independent of
        // route traversal order (including types such as list/list-item).
        uksort($groups, static fn(string $a, string $b): int => strcmp(explode(':', $a, 2)[0], explode(':', $b, 2)[0]) ?: strcmp($a, $b));
        foreach ($groups as $group) {
            if (count($group['blocks']) < self::MIN_REPEATS) continue;
            $type = reset($group['blocks'])['name'];
            $base = self::sharedClass($group['blocks'], static fn(array $block): array => self::classes($block['tag']['html']))
                ?? self::sharedClass($group['blocks'], static fn(array $block): array => ($block['element'] ?? null)?->parentNode instanceof \DOMElement ? preg_split('/\s+/', $block['element']->parentNode->getAttribute('class')) ?: array() : array())
                ?? substr($type, 5);
            $slug = $base;
            $suffix = 2;
            while (isset($used[$type][$slug])) $slug = $base . '-' . $suffix++;
            if (!self::shrinks($group['blocks'], $slug, self::styleDeclarations($group['style']) ?? array())) continue;
            $used[$type][$slug] = true;
            $styles[$type]['variations'][$slug] = $group['style'];
            $slugs += array_fill_keys(array_keys($group['blocks']), $slug);
        }
        return array($styles, $slugs);
    }

    /** The first authored class every block of the group reads. */
    private static function sharedClass(array $blocks, callable $read): ?string
    {
        $shared = null;
        foreach ($blocks as $block) {
            $classes = array_values(array_filter($read($block), static fn(string $class): bool => 1 === preg_match('/^(?!be-|wp-|has-|is-|blocks-engine-)[a-z][a-z0-9-]{0,39}$/', $class)));
            $shared = null === $shared ? $classes : array_values(array_intersect($shared, $classes));
        }
        return $shared[0] ?? null;
    }

    /**
     * Whether the documents get lighter. WordPress prints a variation's rule
     * once in each view that uses it, and marks every block with the
     * variation's class and that rule's own instance class.
     */
    private static function shrinks(array $blocks, string $slug, array $declarations): bool
    {
        $css = 0;
        foreach ($declarations as $property => $value) $css += strlen($property . ':' . $value . ';');
        $classes = 2 * strlen(' is-style-' . $slug) + strlen('--00');
        $rule = strlen(':root :where(.wp-block-.){}') + strlen(reset($blocks)['name']) + $classes + $css;
        $documents = array_unique(array_column($blocks, 'document'));
        return count($blocks) * ($css - $classes) > count($documents) * $rule;
    }

    /**
     * Delivered rules that can set a property a style moves, and the selectors
     * that test the `style` attribute.
     *
     * @return array{0:list<array<string,mixed>>,1:list<array{0:array<string,mixed>,1:?array<string,mixed>}>,2:array<string,string>}
     */
    private static function rules(array $assets): array
    {
        // A rule can block a set only through a property a variation moves:
        // one of the style map's declarations or the longhands they expand
        // to. Every other declaration of every delivered sheet (layout,
        // custom properties, each device's gated copy) is never compared, so
        // it is not collected or parsed.
        $movable = array_fill_keys(self::styleMap(), true);
        $movedLonghands = $movable;
        foreach ($movable as $property => $_) $movedLonghands += self::longhands($property, '0') ?? array();
        $styleTests = array();
        $constants = self::constants($assets);
        $rules = self::deliveredRules($assets, $styleTests, $constants, static function (string $property, string $value) use ($movable, $movedLonghands): bool {
            $longhands = self::longhands($property, $value);
            if (null !== $longhands) return array() !== array_intersect_key($longhands, $movedLonghands);
            foreach ($movable as $moved => $_) if (self::competes((string) $moved, $property)) return true;
            return false;
        });
        foreach ($rules as $index => $rule) {
            $rules[$index]['longhands'] = self::longhands($rule['property'], $rule['value']);
            // Unsupported selectors remain competitors; their zero counts are
            // not proof of low specificity. Conditional/layered rules remain
            // conservative too (important layers reverse cascade order).
            $counts = CssSelectorMatcher::specificityCounts($rule['parsed']);
            $rules[$index]['loses'] = $rule['unconditional'] && ($rule['parsed']['supported'] ?? false)
                && 0 === $counts['ids'] && 0 === $counts['classes']
                && 1 !== preg_match('/!\s*important\s*$/i', $rule['value']);
        }
        return array($rules, array_values($styleTests), $constants);
    }

    /** Whether the variation selector (`<block selector>.is-style-x`) reaches the block's root tag. */
    private static function variationReaches(array $block, array $root): bool
    {
        if (isset($root['tag']) && $root['tag'] !== $block['tag']['name']) return false;
        if (isset($root['class']) && !in_array($root['class'], self::classes($block['tag']['html']), true)) return false;
        if (!isset($root['parent_class'])) return true;
        $parent = isset($block['element']) ? $block['element']->parentNode : null;
        return $parent instanceof \DOMElement && in_array($root['parent_class'], preg_split('/\s+/', trim($parent->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }

    /**
     * Splits a block style into the values a variation can carry and the ones
     * that stay on the block. Text, background and top-level border colours
     * add `has-text-color`, `has-background` and `has-border-color` to the
     * saved markup, which the block would no longer reproduce without them.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private static function partition(array $style): array
    {
        $kept = array();
        if (isset($style['color'])) {
            $kept['color'] = $style['color'];
            unset($style['color']);
        }
        if (isset($style['border']['color'])) {
            $kept['border']['color'] = $style['border']['color'];
            unset($style['border']['color']);
            if (array() === $style['border']) unset($style['border']);
        }
        return array($style, $kept);
    }

    /**
     * CSS properties block-scoped heading element styles set. Core prints
     * those as `:root :where(.wp-block-x h2)` (0-1-0) in another block's node,
     * which may follow `core/heading`'s variations; top-level element styles
     * print bare (`h2`, 0-0-1) and always lose to a variation.
     *
     * @return array<string,true>
     */
    private static function headingCompetitors(array $theme): array
    {
        $properties = array();
        foreach ($theme['styles']['blocks'] ?? array() as $styles) {
            foreach (array('heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $element) {
                $style = $styles['elements'][$element] ?? null;
                if (!is_array($style)) continue;
                unset($style[':hover'], $style[':focus'], $style[':active'], $style[':visited'], $style[':focus-visible']);
                $declarations = self::styleDeclarations($style);
                // Unknown element styles compete for every property.
                if (null === $declarations) return array_fill_keys(array_values(self::styleMap()), true) + array('margin-top' => true, 'margin-bottom' => true, 'margin-left' => true, 'margin-right' => true);
                foreach (array_keys($declarations) as $property) {
                    foreach (array_keys(self::longhands($property, 'initial') ?? array($property => true)) as $longhand) $properties[$longhand] = true;
                    $properties[$property] = true;
                }
            }
        }
        return $properties;
    }

    private static function sortStyle(array &$style): void
    {
        ksort($style);
        foreach ($style as &$value) if (is_array($value)) self::sortStyle($value);
    }

    /** @return array<string,string> theme.json style paths and the declarations core serializes inline. */
    private static function styleMap(): array
    {
        $map = array(
            'typography.fontWeight' => 'font-weight', 'typography.fontStyle' => 'font-style',
            'typography.fontSize' => 'font-size', 'typography.fontFamily' => 'font-family',
            'typography.lineHeight' => 'line-height', 'typography.letterSpacing' => 'letter-spacing',
            'typography.textTransform' => 'text-transform', 'typography.textDecoration' => 'text-decoration',
            'shadow' => 'box-shadow',
            'color.text' => 'color', 'color.background' => 'background-color',
            'border.color' => 'border-color', 'border.style' => 'border-style', 'border.width' => 'border-width', 'border.radius' => 'border-radius',
        );
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            foreach (array('margin', 'padding') as $box) $map['spacing.' . $box . '.' . $side] = $box . '-' . $side;
            foreach (array('color', 'style', 'width') as $part) $map['border.' . $side . '.' . $part] = 'border-' . $side . '-' . $part;
        }
        return $map;
    }

    /** @return array<string,string>|null */
    private static function styleDeclarations(array $style, string $prefix = ''): ?array
    {
        $map = self::styleMap();
        $result = array();
        foreach ($style as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                $nested = self::styleDeclarations($value, $path . '.');
                if (null === $nested) return null;
                $result += $nested;
            } else {
                if (!isset($map[$path]) || !is_string($value)) return null;
                $result[$map[$path]] = self::declaration('', $value)[1];
            }
        }
        return $result;
    }

    /** Conservative overlap for declarations `longhands()` cannot expand. */
    private static function competes(string $property, string $other): bool
    {
        if (in_array($other, array('all', 'font', 'background', 'border', 'margin', 'padding'), true)) return 'all' === $other || str_starts_with($property, $other) || ('font' === $other && in_array($property, array('line-height', 'letter-spacing'), true));
        if ($property === $other) return true;
        if (str_starts_with($property, 'border-') && str_starts_with($other, 'border-')) return true;
        if (str_starts_with($property, 'margin-') && str_starts_with($other, 'margin-')) return true;
        return str_starts_with($property, 'padding-') && str_starts_with($other, 'padding-');
    }

    /**
     * The physical longhands a declaration sets (horizontal, left-to-right
     * writing), or null when its value cannot be expanded with certainty.
     *
     * @return array<string,string>|null
     */
    private static function longhands(string $property, string $value): ?array
    {
        $property = strtolower($property);
        $value = trim((string) preg_replace('/\s*!important\s*$/i', '', $value));
        $sides = array('top', 'right', 'bottom', 'left');
        if (in_array($property, array('all', 'font', 'background', 'border-image', 'border-block', 'border-inline'), true) || str_starts_with($property, 'border-block-') || str_starts_with($property, 'border-inline-') || str_contains($property, 'radius') && 'border-radius' !== $property) return null;
        $logical = array('margin-block-start' => 'margin-top', 'margin-block-end' => 'margin-bottom', 'margin-inline-start' => 'margin-left', 'margin-inline-end' => 'margin-right', 'padding-block-start' => 'padding-top', 'padding-block-end' => 'padding-bottom', 'padding-inline-start' => 'padding-left', 'padding-inline-end' => 'padding-right');
        if (isset($logical[$property])) return array($logical[$property] => $value);
        $tokens = self::tokens($value);
        if (in_array($property, array('margin', 'padding', 'border-width', 'border-style', 'border-color'), true)) {
            if (array() === $tokens || count($tokens) > 4) return null;
            $box = array($tokens[0], $tokens[1] ?? $tokens[0], $tokens[2] ?? $tokens[0], $tokens[3] ?? $tokens[1] ?? $tokens[0]);
            $result = array();
            foreach ($sides as $index => $side) $result[str_starts_with($property, 'border-') ? 'border-' . $side . substr($property, 6) : $property . '-' . $side] = $box[$index];
            return $result;
        }
        foreach (array('margin', 'padding') as $box) {
            if (in_array($property, array($box . '-block', $box . '-inline'), true)) {
                if (array() === $tokens || count($tokens) > 2) return null;
                [$first, $second] = str_ends_with($property, '-block') ? array('top', 'bottom') : array('left', 'right');
                return array($box . '-' . $first => $tokens[0], $box . '-' . $second => $tokens[1] ?? $tokens[0]);
            }
        }
        $edge = 'border' === $property ? $sides : (1 === preg_match('/^border-(top|right|bottom|left)$/', $property, $match) ? array($match[1]) : null);
        if (null === $edge) return array($property => $value);
        $parts = array('width' => 'medium', 'style' => 'none', 'color' => 'currentcolor');
        $seen = array();
        foreach ($tokens as $token) {
            $lower = strtolower($token);
            $part = in_array($lower, array('none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset'), true) ? 'style'
                : (1 === preg_match('/^(?:thin|medium|thick|0|[0-9]*\.?[0-9]+[a-z]+)$/', $lower) ? 'width'
                : (1 === preg_match('/^(?:#[0-9a-f]{3,8}|[a-z]+|(?:rgb|rgba|hsl|hsla)\([^()]*\))$/', $lower) ? 'color' : null));
            if (null === $part || isset($seen[$part]) || in_array($lower, array('inherit', 'initial', 'unset', 'revert', 'revert-layer'), true)) return null;
            $seen[$part] = true;
            $parts[$part] = $token;
        }
        $result = array();
        foreach ($edge as $side) foreach ($parts as $part => $token) $result['border-' . $side . '-' . $part] = $token;
        return $result;
    }

    /** @return list<string> Whitespace-separated tokens outside parentheses. */
    private static function tokens(string $value): array
    {
        $tokens = array();
        $depth = 0;
        $current = '';
        foreach (str_split($value) as $character) {
            if ('(' === $character) ++$depth;
            if (')' === $character) --$depth;
            if (0 === $depth && ctype_space($character)) {
                if ('' !== $current) $tokens[] = $current;
                $current = '';
                continue;
            }
            $current .= $character;
        }
        if ('' !== $current) $tokens[] = $current;
        return $tokens;
    }

    /** Equal computed values: zero lengths, case and whitespace inside functions are normalized. */
    private static function sameCss(string $a, string $b, array $theme): bool
    {
        $normalize = static function (string $value) use ($theme): string {
            $value = self::literalPreset($value, $theme);
            $value = strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $value)));
            $value = (string) preg_replace('/\s*([(),])\s*/', '$1', $value);
            // Only context-free colour notations: light-dark(), currentColor,
            // and other environment-dependent functions cannot prove equality.
            if (1 === preg_match('/^(?:#[0-9a-f]+|rgba?\([^()]*\))$/', $value)) {
                $color = CssColor::parse($value);
                if (null !== $color) return json_encode($color, JSON_THROW_ON_ERROR);
            }
            if (1 === preg_match('/^([+-]?(?:[0-9]*\.)?[0-9]+)(px|em|rem|%|pt|in|cm|mm|pc|q)?$/', $value, $match)) {
                $number = (float) $match[1];
                return 0.0 === $number ? '0' : (string) $number . ($match[2] ?? '');
            }
            return $value;
        };
        return $normalize($a) === $normalize($b);
    }

    /** Resolve only fixed literals from the theme's own preset definitions. */
    private static function literalPreset(string $value, array $theme): string
    {
        if (1 !== preg_match('/^(?:var:preset\|([a-z-]+)\|([a-z0-9-]+)|var\(--wp--preset--([a-z-]+?)--([a-z0-9-]+)\))$/i', trim($value), $match)) return $value;
        $kind = $match[1] ?: $match[3];
        $slug = $match[2] ?: $match[4];
        $paths = array('spacing' => array('spacing', 'spacingSizes', 'size'), 'font-size' => array('typography', 'fontSizes', 'size'), 'color' => array('color', 'palette', 'color'));
        if (!isset($paths[$kind])) return $value;
        [$section, $key, $field] = $paths[$kind];
        foreach ($theme['settings'][$section][$key] ?? array() as $preset) {
            if (($preset['slug'] ?? null) !== $slug) continue;
            if ('font-size' === $kind && false !== ($preset['fluid'] ?? $theme['settings']['typography']['fluid'] ?? false)) return $value;
            $literal = $preset[$field] ?? null;
            if (!is_string($literal)) return $value;
            if (1 === preg_match('/^(?:[+-]?(?:[0-9]*\.)?[0-9]+(?:px|em|rem|%|pt|in|cm|mm|pc|q)?|#[0-9a-f]{3,8}|rgba?\([^()]*\))$/i', trim($literal))) return $literal;
        }
        return $value;
    }

    /** The document with a shared style gone from one block, which names the variation holding it, if one does. */
    private static function withSharedStyle(string $markup, array $block, ?string $slug, array $shared): string
    {
        $attrs = $block['attributes'];
        $kept = self::withoutPaths(self::styleOf($block), $shared);
        unset($attrs->style);
        if (array() !== $kept) $attrs->style = json_decode(json_encode($kept, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $html = $tag = $block['tag']['html'];
        if (null !== $slug) {
            $class = 'is-style-' . $slug;
            $attrs->className = trim(($attrs->className ?? '') . ' ' . $class);
            $classes = trim(HtmlTagScanner::attribute($html, 'class') . ' ' . $class);
            $tag = str_contains($html, 'class="')
                ? (string) preg_replace_callback('/class="[^"]*"/', static fn(): string => 'class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"', $html, 1)
                : substr_replace($html, ' class="' . $class . '"', strlen($block['tag']['name']) + 1, 0);
        }
        $style = self::styleWithout(HtmlTagScanner::attribute($html, 'style'), self::styleDeclarations($shared) ?? array());
        $tag = (string) preg_replace_callback('/\sstyle="[^"]*"/i', static fn(): string => '' === $style ? '' : ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"', $tag, 1);
        $delimiter = '<!-- wp:' . substr($block['name'], 5) . (array() === get_object_vars($attrs) ? '' : ' ' . BlockAttributes::encode($attrs)) . ' -->';
        $between = substr($markup, $block['offset'] + strlen($block['delimiter']), $block['tag']['offset'] - $block['offset'] - strlen($block['delimiter']));
        return substr($markup, 0, $block['offset']) . $delimiter . $between . $tag . substr($markup, $block['tag']['offset'] + strlen($html));
    }

    /**
     * Each block's opening delimiter, attributes, root tag and parent.
     *
     * @return list<array<string,mixed>>
     */
    private static function blocks(string $markup): array
    {
        $blocks = array();
        $stack = array();
        if (!preg_match_all('/<!--\s+(\/)?wp:([a-z0-9-]+(?:\/[a-z0-9-]+)?)(?:\s+(\{.*?\}))?\s+(\/)?-->/s', $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return array();
        foreach ($matches as $match) {
            if ('/' === ($match[1][0] ?? '')) { array_pop($stack); continue; }
            $name = str_contains($match[2][0], '/') ? $match[2][0] : 'core/' . $match[2][0];
            $json = (string) ($match[3][0] ?? '');
            $attributes = '' === $json ? new \stdClass() : json_decode($json, false);
            $end = $match[0][1] + strlen($match[0][0]);
            $selfClosing = '/' === ($match[4][0] ?? '');
            $tag = null;
            if (!$selfClosing && 1 === preg_match('/\G\s*(<([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*>)/', $markup, $tagMatch, PREG_OFFSET_CAPTURE, $end)) {
                $tag = array('offset' => $tagMatch[1][1], 'html' => $tagMatch[1][0], 'name' => strtolower($tagMatch[2][0]));
            }
            $parent = array() === $stack ? null : $blocks[end($stack)];
            $margin = $attributes instanceof \stdClass && isset($attributes->style->spacing->margin) && $attributes->style->spacing->margin instanceof \stdClass ? array_filter(get_object_vars($attributes->style->spacing->margin), 'is_string') : array();
            $blocks[] = array(
                'name' => $name,
                'offset' => $match[0][1],
                'delimiter' => $match[0][0],
                'json' => $json,
                'attributes' => $attributes instanceof \stdClass ? $attributes : null,
                'tag' => $tag,
                'margin' => $margin,
                'parent_gap' => null === $parent ? null : ($parent['attributes']->style->spacing->blockGap ?? null),
                'list_depth' => count(array_filter($stack, static fn(int $index): bool => 'core/list' === $blocks[$index]['name'])),
            );
            if (!$selfClosing) $stack[] = count($blocks) - 1;
        }
        // Match delivered selectors against the actual tree, not against every
        // class mentioned anywhere in a selector (including :not() and ancestors).
        $html = $markup;
        foreach (array_reverse($blocks, true) as $index => $block) {
            if (null === $block['tag']) continue;
            $at = $block['tag']['offset'] + strlen($block['tag']['name']) + 1;
            $html = substr_replace($html, ' data-be-hoist="' . $index . '"', $at, 0);
        }
        $dom = HtmlSerialization::parseDocument('<!doctype html><html><body>' . $html . '</body></html>');
        foreach ((new \DOMXPath($dom))->query('//*[@data-be-hoist]') as $element) {
            $blocks[(int) $element->getAttribute('data-be-hoist')]['element'] = $element;
        }
        return $blocks;
    }

    /** @return list<string> */
    private static function classes(string $tag): array
    {
        return preg_split('/\s+/', trim(HtmlTagScanner::attribute($tag, 'class')), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /**
     * Whether no layout rule outranks a 0-1-0 style for the block's margin
     * side: its parent has no block gap (core prints the per-container gap rule
     * after global styles) unless both are zero, and alignment does not float
     * the box or set its inline margins.
     */
    private static function layoutAllows(array $block, string $side): bool
    {
        $attributes = $block['attributes'];
        $value = $block['margin'][$side] ?? null;
        if (null !== $block['parent_gap'] && (!in_array($side, array('top', 'bottom'), true) || !is_string($block['parent_gap']) || !is_string($value) || !self::sameValue($block['parent_gap'], '0px') || !self::sameValue($value, '0px'))) return false;
        return !(isset($attributes->align) && (!in_array($side, array('top', 'bottom'), true) || !in_array($attributes->align, array('center', 'wide', 'full'), true)));
    }

    /** @return array{0:string,1:string} The inline declaration core serializes for a margin side. */
    private static function declaration(string $side, string $value): array
    {
        $css = (string) preg_replace_callback('/var:preset\|([a-z0-9-]+)\|([a-z0-9-]+)/i', static fn(array $match): string => 'var(--wp--preset--' . $match[1] . '--' . $match[2] . ')', $value);
        return array('margin-' . $side, $css);
    }

    /**
     * Delivered rules, retaining selectors and values for conservative matching.
     *
     * @param array<string,array{0:array<string,mixed>,1:?array<string,mixed>}> $styleTests Selectors that test the `style` attribute, with their plain subject.
     * @param array<string,string> $constants Values to read `var(--name)` as.
     * @param callable(string,string):bool $relevant Declarations to keep, by property and value.
     */
    private static function deliveredRules(array $assets, array &$styleTests, array $constants, callable $relevant): array
    {
        $rules = array();
        // One parse per distinct selector, shared by every declaration row and
        // every sheet repeating it. The matcher's own cache is bounded and may
        // already be full, so rows would otherwise each hold a separate copy.
        $parsed = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use (&$rules, &$parsed, &$styleTests, $constants, $relevant): void {
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                    if (str_contains($selector, '[style')) $styleTests[$selector] = array($parsed[$selector] ??= CssSelectorMatcher::parse($selector), self::plainSubject($selector));
                    foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                        $declaration['value'] = strtr($declaration['value'], $constants);
                        if (!$relevant($declaration['name'], $declaration['value'])) continue;
                        $rules[] = array('selector' => $selector, 'parsed' => $parsed[$selector] ??= CssSelectorMatcher::parse($selector), 'property' => $declaration['name'], 'value' => $declaration['value'], 'unconditional' => array() === $ancestors);
                    }
                }
            });
        }
        return $rules;
    }

    /**
     * Custom properties that hold one literal everywhere: set on `:root`, and
     * to nothing else by any rule.
     *
     * @return array<string,string> Values by their `var(--name)` reference.
     */
    private static function constants(array $assets): array
    {
        $values = array();
        $rooted = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !str_contains($asset['content'], '--')) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use (&$values, &$rooted): void {
                if (!str_contains($body, '--')) return;
                foreach (CssRuleAnalyzer::declarationList($body) as $declaration) {
                    if (!str_starts_with($declaration['name'], '--')) continue;
                    $values[$declaration['name']][$declaration['value']] = true;
                    if (':root' === trim($prelude) && array() === $ancestors) $rooted[$declaration['name']] = true;
                }
            });
        }
        $constants = array();
        foreach (array_intersect_key($values, $rooted) as $name => $set) {
            $value = (string) array_key_first($set);
            if (1 === count($set) && !str_contains($value, 'var(')) $constants['var(' . $name . ')'] = $value;
        }
        return $constants;
    }

    /** A selector's rightmost type and classes, which match at least every element it matches. */
    private static function plainSubject(string $selector): ?array
    {
        // A single compound in `:where()` or `:is()` is part of the subject.
        $plain = (string) preg_replace('/:(?:where|is)\((\.[\w.-]+)\)/i', '$1', $selector);
        $plain = (string) preg_replace(array('/\[[^\]]*\]/', '/::?[a-z-]+(\((?:[^()]++|(?1))*\))?/i'), '', $plain);
        return 1 === preg_match('/[\w-]*(?:\.[\w-]+)*$/', rtrim($plain), $match) && '' !== $match[0] ? CssSelectorMatcher::parse($match[0]) : null;
    }

    /** Equivalent zero units are safe even for a shorthand with several sides. */
    private static function sameValue(string $css, string $value): bool
    {
        $css = trim((string) preg_replace('/\s*!important\s*$/i', '', $css));
        if ($css === $value) return true;
        return 1 === preg_match('/^0(?:\.0+)?(?:px|em|rem|%)?$/', $value)
            && 1 === preg_match('/^0(?:\.0+)?(?:px|em|rem|%)?(?:\s+0(?:\.0+)?(?:px|em|rem|%)?){0,3}$/', $css);
    }

    private static function ruleReaches(array $block, array $rule): bool
    {
        // A pseudo-element box inherits the element's computed values, which
        // moving a declaration from inline to a variation does not change.
        if (1 === preg_match('/::?(?:before|after|marker|placeholder|selection|backdrop|first-line|first-letter|file-selector-button)\s*$/i', (string) ($rule['selector'] ?? ''))) return false;
        if (!isset($block['element'])) return true;
        $match = CssSelectorMatcher::matches($block['element'], $rule['parsed']);
        if ($match['supported']) return $match['matches'];
        $subject = self::plainSubject((string) $rule['selector']);
        return null === $subject || CssSelectorMatcher::matches($block['element'], $subject)['matches'];
    }

    /**
     * Byte ranges of a document that runtime bindings anchor on by exact markup.
     *
     * @param list<string> $anchors
     * @return list<array{0:int,1:int}>
     */
    private static function protectedRanges(string $markup, array $anchors): array
    {
        $ranges = array();
        foreach ($anchors as $anchor) {
            if ('' === $anchor) continue;
            for ($offset = strpos($markup, $anchor); false !== $offset; $offset = strpos($markup, $anchor, $offset + 1)) $ranges[] = array($offset, $offset + strlen($anchor));
        }
        return $ranges;
    }
}
