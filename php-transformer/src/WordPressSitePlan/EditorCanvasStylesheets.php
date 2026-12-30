<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * Selector arms that require `.editor-styles-wrapper` (outside any functional
 * pseudo-class) style only the block editor canvas: no rendered front-end
 * page carries that class. Projection writes those editor mirrors into the
 * same stylesheet the front end loads, so every visitor downloads them.
 *
 * Those arms move out of a stylesheet delivered to both contexts into an
 * editor-only extract enqueued directly after it. The extract holds only the
 * moved arms, never a copy of the sheet. In the editor the moved arms now
 * follow the rest of their sheet, so a rule that stays after such an arm and
 * declares a property it declares, with the same importance at an equal
 * specificity, would lose a tie it won. Unless it declares the same value, the
 * extract states that declaration again after the arm, and those of every
 * later rule it could tie with: no tie changes winner. Where a rival cannot be
 * weighed, or the rivals outweigh what visitors save, the arm stays. Relative
 * `url()`s resolve against the source sheet's origin.
 *
 * Named cascade layers do not pin an arm: the extract restates each moved
 * arm inside its layers, which its source sheet has already declared in
 * that order, so the arm keeps its layer and only moves to the end of it.
 * The tie check above already weighs every rule that stays after the arm.
 * An anonymous layer (`@layer {`) cannot be reopened, so its sheet stays
 * whole.
 *
 * Sheets whose delivery is shared with other rows (parts, replays), that
 * another sheet `@import`s, that `@import`s, scopes rules or opens an
 * anonymous layer stay whole.
 *
 * Source rules for `.entry-content` need the opposite: where a layout frame
 * drops the Post Content element from the front end, the editor loads a
 * guarded copy (withContentCopies()).
 */
final class EditorCanvasStylesheets
{
    public const EDITOR_SUFFIX = '.editor-canvas.css';
    /** On an editor-only copy: the target path of the sheet it stands in for. */
    public const COPY_OF = 'editor_copy_of';
    private const COPY_SUFFIX = '.editor-content.css';
    /** Below this, an extract saves visitors less than an editor request costs. */
    private const MIN_EXTRACT_BYTES = 200;
    private const EDITOR_ARM = '/(?<!\\\\)\.editor-styles-wrapper(?![\w\\\\-])/';
    /** The same with the classes the editor's own elements inside the canvas carry. */
    private const EDITOR_ELEMENT_ARM = '/(?<!\\\\)\.(?:editor-styles-wrapper|is-root-container|block-list-appender|block-editor-[\w-]+)(?![\w\\\\-])/';
    /** How many bytes of rivals the extract may state again per byte an arm takes off the sheet. */
    private const MAX_RESTATED_RATIO = 4;
    /** Shorthand families whose members may override one another. */
    private const FAMILY = array('top' => 'inset', 'right' => 'inset', 'bottom' => 'inset', 'left' => 'inset', 'white' => 'text', 'line' => 'font', 'row' => 'gap', 'column' => 'gap', 'columns' => 'gap', 'align' => 'place', 'justify' => 'place', 'width' => 'size', 'height' => 'size', 'min' => 'size', 'max' => 'size', 'block' => 'size', 'inline' => 'size');

    /**
     * @param list<array<string,mixed>> $assets
     * @param string|null $markup All markup the theme and its content hold. A source can print the editor's own element classes too (content pasted from an editor); only when none does are they the editor's. Null leaves their arms alone.
     * @return list<array<string,mixed>>
     */
    public static function split(array $assets, ?string $markup = null): array
    {
        $pattern = null === $markup || 1 === preg_match('/(?<![\w-])(?:is-root-container|block-list-appender|block-editor-[\w-]+)/', $markup) ? self::EDITOR_ARM : self::EDITOR_ELEMENT_ARM;
        $targets = $sources = $partTargets = array();
        foreach ($assets as $asset) {
            $targets[strtolower((string) ($asset['target_path'] ?? ''))] = true;
            $sources[(string) ($asset['source_path'] ?? '')] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
        }
        $split = array();
        foreach ($assets as $asset) {
            $target = (string) ($asset['target_path'] ?? '');
            $delivery = (string) ($asset['stylesheet_target'] ?? 'both');
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference']) || 'editor' === $delivery
                || isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($partTargets[$target]) || self::imported($asset)
                || 1 !== preg_match($pattern, $asset['content']) || 1 === preg_match('/@(?:import|scope)\b|@layer(?:\s|\/\*.*?\*\/)*\{/is', $asset['content'])) {
                $split[] = $asset;
                continue;
            }
            $editorTarget = (string) preg_replace('/\.css$/i', '', $target) . self::EDITOR_SUFFIX;
            $editorSource = (string) preg_replace('/\.css$/i', '', (string) ($asset['source_path'] ?? '')) . self::EDITOR_SUFFIX;
            $parts = self::separate($asset['content'], 'frontend' === $delivery, $pattern);
            if (null === $parts || isset($targets[strtolower($editorTarget)]) || isset($sources[$editorSource])) { $split[] = $asset; continue; }
            [$frontend, $editorOnly, $moved] = $parts;
            // A handful of bytes is not worth another editor request.
            if ('frontend' !== $delivery && $moved < self::MIN_EXTRACT_BYTES) { $split[] = $asset; continue; }
            $split[] = CompiledAssets::withRewrittenTextContent($asset, $frontend);
            if ('frontend' === $delivery) continue;
            $targets[strtolower($editorTarget)] = $sources[$editorSource] = true;
            $editor = CompiledAssets::withRewrittenTextContent($asset, $editorOnly);
            $editor['path'] = $editorTarget;
            $editor['target_path'] = $editorTarget;
            $editor['stylesheet_target'] = 'editor';
            $editor['token'] = 'asset-' . substr(hash('sha256', $editorTarget), 0, 16);
            // Plan tokens resolve one source identity each; URLs inside the
            // extract still resolve against the source sheet's origin.
            $editor['source_path'] = $editorSource;
            $editor['reference_origin'] = $asset['reference_origin'] ?? $asset['source_path'];
            $editor['reconciliation_identity'] = WordPressSitePlan::identity('asset', $editorSource, $editorTarget);
            // A view that borrows the sheet as its frame fallback, such as a
            // page not saved yet, borrows the extract with it.
            unset($editor['frame_fallback_handle']);
            $split[] = $editor;
        }
        return self::withExtractPositions($split);
    }

    /**
     * Each extract replays directly after its source sheet in every document
     * that links the sheet: it takes the next position and later positions
     * shift by one, so every position still holds one resource per context.
     *
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    private static function withExtractPositions(array $assets): array
    {
        $slots = array();
        foreach ($assets as $index => $asset) {
            $extract = str_ends_with((string) ($asset['source_path'] ?? ''), self::EDITOR_SUFFIX) && 'editor' === ($asset['stylesheet_target'] ?? null);
            foreach ($asset['stylesheet_instances'] ?? array() as $position => $instance) {
                if (is_array($instance) && is_int($instance['order'] ?? null)) $slots[(string) $instance['source_path']][] = array($instance['order'], $extract ? 1 : 0, $index, $position);
            }
        }
        foreach ($slots as $entries) {
            if (!in_array(1, array_column($entries, 1), true)) continue;
            usort($entries, static fn(array $left, array $right): int => $left[0] <=> $right[0] ?: $left[1] <=> $right[1]);
            foreach ($entries as $order => [, , $index, $position]) $assets[$index]['stylesheet_instances'][$position]['order'] = $order;
        }
        return $assets;
    }

    /**
     * The sheet without its movable editor-only arms, and those arms (with
     * the declarations they must not overtake) as an editor stylesheet; null
     * when nothing moves. A front-end-only sheet drops every editor-only arm.
     *
     * @return array{0: string, 1: string, 2: int}|null The third is the bytes of the arms alone.
     */
    public static function separate(string $css, bool $frontendOnly = false, string $pattern = self::EDITOR_ARM): ?array
    {
        $transformer = new CssStylesheetTransformer();
        $rules = array();
        $transformer->visitStyleRules($css, static function (string $selector, string $body, array $parents) use (&$rules): void {
            $rules[] = array('selector' => $selector, 'body' => $body, 'parents' => $parents);
        });
        // Decide from the end: a rule that stays shadows the properties it
        // declares for every editor-only arm before it.
        $staying = $moves = $restated = $stays = array();
        for ($index = count($rules) - 1; 0 <= $index; --$index) {
            $rule = $rules[$index];
            $nested = str_contains($rule['body'], '{');
            $declarations = self::declarations($rule['body'], $transformer);
            // A staying list is weighed arm by arm too: the list as a whole
            // has no specificity, and an unreadable weight ties with every arm.
            // Nested rules (`&:hover{…}`) weigh more than their parent's arms,
            // so a body with them ties at every weight, but only through the
            // properties it declares.
            $list = $nested ? null : CssStylesheetTransformer::splitSelectorList($rule['selector']);
            $arms = 1 !== preg_match($pattern, $rule['selector']) ? null : $list;
            $editorArms = array();
            foreach ($arms ?? array() as $position => $arm) {
                if ('' === trim(AbsentCarrierSelectors::withoutArmsRequiring(trim($arm) . '{}', $pattern))) $editorArms[$position] = true;
            }
            $weights = array();
            foreach ($list ?? array($rule['selector']) as $position => $arm) $weights[$position] = $nested ? '?' : self::weight($arm);
            $rivals = array() === $editorArms || null === $declarations ? null : ($frontendOnly ? array() : self::rivals($declarations, array_intersect_key($weights, $editorArms), $staying));
            // What stating the rivals again adds to what is stated already.
            $added = array_sum(array_map(static fn(array $tie): int => $staying[$tie[0]][$tie[1]][$tie[2]]['bytes'] - $staying[$tie[0]][$tie[1]][$tie[2]]['restated'], $rivals ?? array()));
            if (0 < $added && $added > self::MAX_RESTATED_RATIO * strlen(implode(',', array_intersect_key($arms, $editorArms)) . $rule['body'])) $rivals = null;
            if (null !== $rivals) {
                $moves[$index] = array('arms' => $arms, 'editor' => $editorArms);
                foreach ($rivals as [$family, $level, $weight]) {
                    $restated[$family][$level][$weight] = $index;
                    $staying[$family][$level][$weight]['restated'] = $staying[$family][$level][$weight]['bytes'];
                }
            }
            $remaining = null !== $rivals ? array_diff_key($weights, $editorArms) : $weights;
            foreach ($declarations ?? array('*' => array(array(), array())) as $family => $levels) {
                foreach ($levels as $level => $stated) {
                    $value = implode(';', $stated);
                    foreach ($remaining as $position => $weight) {
                        $tie = $staying[$family][$level][$weight] ?? array('value' => $value, 'bytes' => 0, 'restated' => 0);
                        // The one value every staying rule states here, or false.
                        if ($value !== $tie['value']) $tie['value'] = false;
                        $tie['bytes'] += strlen(($list[$position] ?? $rule['selector']) . $value) + 2;
                        $staying[$family][$level][$weight] = $tie;
                    }
                }
            }
            if (array() !== $remaining && !$nested) $stays[$index] = array('arms' => $list ?? array($rule['selector']), 'weights' => $remaining, 'declarations' => $declarations ?? array());
        }
        if (array() === $moves) return null;
        $index = -1;
        $frontend = $transformer->transformStyleRules($css, static function (string $prelude, string $body) use (&$index, $moves): string {
            ++$index;
            if (!isset($moves[$index])) return $prelude . '{' . $body . '}';
            $kept = array();
            foreach ($moves[$index]['arms'] as $position => $arm) {
                if (!isset($moves[$index]['editor'][$position])) $kept[] = $arm;
            }
            if (array() === $kept) return '';
            if (!str_starts_with(ltrim($kept[0]), '/*') && preg_match('#^(?:\s*/\*.*?\*/)+\s*#s', $prelude, $leading)) $kept[0] = $leading[0] . ltrim($kept[0]);
            return implode(',', $kept) . '{' . $body . '}';
        });
        if ($index !== count($rules) - 1) return null;
        do {
            $frontend = (string) preg_replace('/@(?:-webkit-)?(?:media|supports|container|document)\b[^{};]*\{\s*\}/i', '', $frontend, -1, $count);
        } while (0 < $count);
        $editor = '';
        $moved = 0;
        $state = static function (int $index, array $arms, string $body) use ($rules, &$editor): int {
            $text = implode(',', array_map(static fn(string $arm): string => trim(CssSyntaxScanner::withoutComments($arm)), $arms)) . '{' . $body . '}';
            foreach (array_reverse($rules[$index]['parents']) as $parent) $text = $parent . '{' . $text . '}';
            $editor .= $text;
            return strlen($text);
        };
        foreach ($rules as $index => $rule) {
            if (isset($moves[$index])) $moved += $state($index, array_intersect_key($moves[$index]['arms'], $moves[$index]['editor']), $rule['body']);
            // Arms that tie through the same declarations are one rule.
            $again = array();
            foreach (array() === $restated ? array() : ($stays[$index]['weights'] ?? array()) as $position => $weight) {
                $body = array();
                foreach (array_intersect_key($stays[$index]['declarations'], $restated) as $family => $levels) {
                    foreach ($levels as $level => $stated) if ($index > ($restated[$family][$level][$weight] ?? $index)) array_push($body, ...$stated);
                }
                if (array() !== $body) $again[implode(';', $body)][] = $stays[$index]['arms'][$position];
            }
            foreach ($again as $body => $arms) $state($index, $arms, $body);
        }
        return array($frontend, $editor, $moved);
    }

    /**
     * The declarations of a block, including those of its nested rules, by
     * property family and importance, or null when it cannot be read
     * declaration by declaration.
     *
     * @return array<string,array<int,list<string>>>|null
     */
    private static function declarations(string $body, CssStylesheetTransformer $transformer): ?array
    {
        $declarations = array();
        if (str_contains($body, '{')) {
            foreach ($transformer->splitStyleRuleBody($body) as $part) {
                // A run that still holds a block is one the tree could not split.
                if (isset($part['declarations']) && str_contains($part['declarations'], '{')) return null;
                $read = self::declarations($part['body'] ?? $part['declarations'], $transformer);
                if (null === $read) return null;
                foreach ($read as $family => $levels) foreach ($levels as $level => $stated) $declarations[$family][$level] = array_merge($declarations[$family][$level] ?? array(), $stated);
            }
            return $declarations;
        }
        foreach (CssValueSplitter::splitTopLevel(CssSyntaxScanner::withoutComments($body), array(';')) as $declaration) {
            if ('' === trim($declaration)) continue;
            if (1 !== preg_match('/^\s*(-{0,2}[A-Za-z_][\w-]*)\s*:(.*)$/s', $declaration, $match)) return null;
            $property = strtolower($match[1]);
            if (str_starts_with($property, '--')) $family = $property;
            else {
                $property = CssPropertyName::unprefixed($property);
                $family = explode('-', $property)[0];
                $family = 'all' === $family ? '*' : (self::FAMILY[$family] ?? $family);
            }
            $declarations[$family][1 === preg_match('/!\s*important\s*$/i', $match[2]) ? 1 : 0][] = trim($declaration);
        }
        return $declarations;
    }

    /**
     * The property family, importance and specificity at which moving arms of
     * these weights past the staying rules would change a tie: a staying rule
     * declares the same family with the same importance at an equal
     * specificity, and another value. Null when a rule that could tie has no
     * readable specificity, or resets every property.
     *
     * @param array<string,array<int,list<string>>> $declarations
     * @param array<int,string> $moved
     * @param array<string,array<int,array<string,array{value:string|false,bytes:int,restated:int}>>> $staying
     * @return array<string,array{0:string,1:int,2:string}>|null
     */
    private static function rivals(array $declarations, array $moved, array $staying): ?array
    {
        $ties = array();
        foreach ($declarations as $family => $levels) {
            $family = (string) $family;
            foreach ($levels as $level => $stated) {
                $unbounded = $staying['*'][$level] ?? array();
                foreach ('*' === $family ? $staying : array() as $rivals) $unbounded += $rivals[$level] ?? array();
                $rivals = $staying[$family][$level] ?? array();
                foreach ($moved as $weight) {
                    if (isset($unbounded[$weight]) || isset($unbounded['?']) || isset($rivals['?']) || ('?' === $weight && array() !== $unbounded + $rivals)) return null;
                    if (isset($rivals[$weight]) && implode(';', $stated) !== $rivals[$weight]['value']) $ties[$family . ' ' . $level . ' ' . $weight] = array($family, $level, $weight);
                }
            }
        }
        return $ties;
    }

    /**
     * An arm's specificity as `ids,classes,types`, or `?` when unreadable.
     * A `::before`/`::after` arm styles its generated box, never the element
     * itself, so its weight names that box: it ties only with arms of the
     * same box, and an element arm never ties with it.
     */
    private static function weight(string $arm): string
    {
        $arm = trim(CssSyntaxScanner::withoutComments($arm));
        $host = CssSelectorMatcher::pseudoElementHost($arm);
        if (null !== $host) {
            $counts = CssSelectorMatcher::specificityCounts($host['parsed']);
            ++$counts['types'];
            return implode(',', $counts) . '::' . strtolower(ltrim($host['suffix'], ':'));
        }
        $parsed = CssSelectorMatcher::parse($arm);
        if (!($parsed['supported'] ?? false)) return '?';
        return implode(',', CssSelectorMatcher::specificityCounts($parsed));
    }

    /** @param array<string,mixed> $asset */
    private static function imported(array $asset): bool
    {
        foreach (is_array($asset['references'] ?? null) ? $asset['references'] : array() as $reference) {
            if (is_array($reference) && 'css-import' === ($reference['context'] ?? null)) return true;
        }
        return false;
    }

    /**
     * WordPress puts `entry-content` on the Post Content element. A framed
     * slot renders without that element on the front end and keeps it in the
     * editor, where source rules for the class would reach the whole page. The
     * editor therefore loads each such sheet as a copy whose `entry-content`
     * predicates skip the framed slot. Elements the source gave the class, and
     * slots that keep their element on the front end, still match.
     *
     * Copies are made from final written bytes, so front-end sheets are not
     * touched. The bootstrap enqueues a copy wherever the editor would load
     * its original; a sheet importing a copied one is copied to import it.
     *
     * @param list<array<string,mixed>> $assets
     * @param list<array<string,mixed>> $writes Theme asset writes of $assets.
     * @param array<int,array<string,mixed>> $templates
     * @return array{assets:list<array<string,mixed>>,writes:list<array<string,mixed>>,copies:list<array<string,mixed>>}
     */
    public static function withContentCopies(array $assets, array $writes, array $templates): array
    {
        $unchanged = array('assets' => $assets, 'writes' => $writes, 'copies' => array());
        if (!ThemeTemplates::frameContent($templates)) return $unchanged;
        $writeIndex = $sheets = $guarded = array();
        foreach ($writes as $index => $write) if ('utf8' === ($write['payload']['encoding'] ?? null)) $writeIndex[$write['target_path']] = $index;
        foreach ($assets as $index => $asset) {
            $write = $writeIndex[$asset['target_path'] ?? ''] ?? null;
            if ('css' !== ($asset['kind'] ?? null) || 'frontend' === ($asset['stylesheet_target'] ?? 'both') || null === $write) continue;
            $sheets[$index] = $writes[$write]['payload']['data'];
            $css = self::withoutFramedContent($sheets[$index]);
            if ($css !== $sheets[$index]) $guarded[$index] = $css;
        }
        if (array() === $guarded) return $unchanged;
        $reference = static fn(string $token): string => WordPressSitePlan::TOKEN_PREFIX . $token . '}}';
        $taken = array_fill_keys(array_map('strtolower', array_merge(array_column($assets, 'target_path'), array_column($assets, 'source_path'))), true);
        $copies = $imports = array();
        for ($queue = array_keys($guarded); array() !== $queue;) {
            $index = array_shift($queue);
            $asset = $assets[$index];
            // An editor-only sheet is guarded in place.
            if ('editor' === ($asset['stylesheet_target'] ?? 'both')) continue;
            $target = $asset['target_path'];
            $source = $asset['source_path'];
            do {
                $target = preg_replace('/\.css$/i', '', $target) . self::COPY_SUFFIX;
                $source = preg_replace('/\.css$/i', '', $source) . self::COPY_SUFFIX;
            } while (isset($taken[strtolower($target)]) || isset($taken[strtolower($source)]));
            $taken[strtolower($target)] = $taken[strtolower($source)] = true;
            // The original owns every occurrence, scope and reference.
            $copy = array_diff_key($asset, array_flip(array('stylesheet_instances', 'stylesheet_parts', 'stylesheet_replays', 'stylesheet_parent', 'stylesheet_activation', 'frame_fallback', 'frame_fallback_handle', 'except_scopes', 'references', 'reference_origin', RouteStylesheetDeliveries::FIELD, RouteStylesheetDeliveries::UNOWNED_VIEW_CLASSES)));
            $copies[$index] = array_replace($copy, array('source_path' => $source, 'target_path' => $target, 'token' => 'asset-' . substr(hash('sha256', $target), 0, 16), 'reconciliation_identity' => WordPressSitePlan::identity('asset', $source, $target), 'stylesheet_target' => 'editor', self::COPY_OF => $asset['target_path']));
            if (isset($copy['path'])) $copies[$index]['path'] = $target;
            $imports[$reference($asset['token'])] = $reference($copies[$index]['token']);
            foreach ($sheets as $importer => $css) {
                if (isset($guarded[$importer]) || false === stripos($css, '@import') || !str_contains($css, $reference($asset['token']))) continue;
                $guarded[$importer] = $css;
                $queue[] = $importer;
            }
        }
        foreach ($guarded as $index => $css) {
            $css = strtr($css, $imports);
            $asset = CompiledAssets::withRewrittenTextContent($copies[$index] ?? $assets[$index], $css);
            $write = PlanWrites::inline('theme_asset', $asset['target_path'], $css, $asset['source_path'], 'utf8');
            if (isset($copies[$index])) {
                $copies[$index] = $assets[] = $asset;
                $writes[] = $write;
            } else {
                $assets[$index] = $asset;
                $writes[$writeIndex[$asset['target_path']]] = $write;
            }
        }
        return array('assets' => $assets, 'writes' => $writes, 'copies' => array_values($copies));
    }

    /**
     * Editor copies by the target path of the sheet each stands in for.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,array<string,mixed>>
     */
    public static function copies(array $assets): array
    {
        return array_column(array_filter($assets, static fn(array $asset): bool => isset($asset[self::COPY_OF])), null, self::COPY_OF);
    }

    private static function withoutFramedContent(string $css): string
    {
        return PostContentClass::guarded($css, '.' . WordPressSitePlan::FRAME_CONTENT_CLASS);
    }
}
