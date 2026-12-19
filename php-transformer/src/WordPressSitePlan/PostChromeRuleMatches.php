<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/** Combines equivalent template carriers without making another route's CSS match. */
final class PostChromeRuleMatches
{
    private const MARKER = '/^be-m-[a-f0-9]{10}(?:[a-f0-9]{6}){0,9}$/D';
    private const CLASS_PREDICATES = '*';
    // Saved HTML uses double quotes; skip values belonging to other attributes.
    private const HTML_CLASS = '/(\sclass=")([\w\s-]*)(")|"[^"]*"(*SKIP)(*F)|\'[^\']*\'(*SKIP)(*F)/';

    public static function identity(string $markup): string
    {
        return str_contains($markup, 'be-m-') ? self::carriers($markup)[0] : $markup;
    }

    /**
     * @param array<string,string> $templates Exact template markup by owning source path.
     * @param array<string,array<string,true>> $delivered Compiled classes that CSS can use by source path.
     */
    public static function union(array $templates, array $delivered): ?string
    {
        if (count(array_unique($templates)) < 2) return null;
        $identity = null;
        $sets = $union = array();
        foreach ($templates as $source => $markup) {
            if (!isset($delivered[$source]) || isset($delivered[$source][self::CLASS_PREDICATES])) return null;
            [$neutral, $sets[$source]] = self::carriers($markup);
            $identity ??= $neutral;
            if ($identity !== $neutral) return null;
            foreach ($sets[$source] as $i => $markers) $union[$i] = ($union[$i] ?? array()) + $markers;
        }
        foreach ($sets as $source => $carriers) {
            foreach ($carriers as $i => $markers) {
                // A shared asset can carry a selector that did not match this
                // carrier on this route; stylesheet presence alone isn't proof.
                if (array_intersect_key(array_diff_key($union[$i], $markers), $delivered[$source] ?? array())) return null;
            }
        }
        if (null === $identity) return null;
        $i = 0;
        return self::rewriteClasses($identity, static function (string $value) use ($union, &$i): string {
            $markers = array_keys($union[$i++] ?? array());
            return array() === $markers ? $value : implode(' ', array_filter(array_merge(array($value), $markers), 'strlen'));
        });
    }

    /** @return array{string,list<array<string,true>>} */
    private static function carriers(string $markup): array
    {
        $sets = array();
        $neutral = self::rewriteClasses($markup, static function (string $value) use (&$sets): string {
            $markers = $classes = array();
            foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
                if (preg_match(self::MARKER, $class)) $markers[$class] = true;
                else $classes[] = $class;
            }
            $sets[] = $markers;
            return array() === $markers ? $value : implode(' ', $classes);
        });
        return array($neutral, $sets);
    }

    /** @param callable(string):string $rewrite */
    private static function rewriteClasses(string $markup, callable $rewrite): string
    {
        // Visit comments first and then saved HTML, in source order within
        // each representation. Neither pass scans ordinary post text.
        $markup = BlockCommentClasses::rewrite($markup, $rewrite, keepEmpty: true);
        $edits = array();
        foreach (HtmlTagScanner::scan($markup, '*') as $tag) {
            if (!str_contains($tag['tag'], ' class="')) continue;
            $changed = preg_replace_callback(self::HTML_CLASS, static fn(array $m): string => $m[1] . $rewrite($m[2]) . $m[3], $tag['tag']);
            if (null !== $changed && $changed !== $tag['tag']) $edits[] = array($changed, $tag['offset'], strlen($tag['tag']));
        }
        foreach (array_reverse($edits) as [$changed, $offset, $length]) $markup = substr_replace($markup, $changed, $offset, $length);
        return $markup;
    }

    /**
     * @param list<array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @return array<string,array<string,true>>
     */
    public static function delivered(array $assets, array $pages): array
    {
        $byTarget = $shared = array();
        foreach ($assets as $asset) {
            $css = $asset['content'] ?? null;
            if ('css' !== ($asset['kind'] ?? null) || !is_string($css)) continue;
            preg_match_all('/\bbe-m-[a-f0-9]+\b/i', $css, $matches);
            $markers = array_fill_keys(array_map('strtolower', $matches[0]), true);
            // A generic class attribute predicate can observe even an inert hook.
            if (UnreferencedEngineClasses::predicates($css)) $markers[self::CLASS_PREDICATES] = true;
            if (array() === $markers) continue;
            $byTarget[$asset['target_path']] = $markers;
            // Imported resources and editor/frame fallbacks may be delivered
            // indirectly. Only exclude direct, route-owned author occurrences.
            if (empty($asset['stylesheet_instances']) || !empty($asset['frame_fallback']) || in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true)) $shared += $markers;
            foreach ($asset['references'] ?? array() as $reference) {
                if ('css-import' === ($reference['context'] ?? null)) $shared += $markers;
            }
        }
        if (array() === $byTarget) return array();
        $plan = array('assets' => $assets, 'pages' => $pages);
        $delivered = array();
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null) || !isset($page['source_path'])) continue;
            $source = $page['source_path'];
            $delivered[$source] = $shared;
            foreach (ThemeBootstrap::documentStylesheets($plan, $source) as $sheet) $delivered[$source] += $byTarget[$sheet['target_path']] ?? array();
        }
        return $delivered;
    }
}
