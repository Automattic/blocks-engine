<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * Moves chrome the front page repeats from the article templates out of the
 * page's content and into a `front-page` template.
 *
 * A blog's sidebar shows beside every post and beside the front page's own
 * column. The article templates hold theirs, yet the front page keeps a copy
 * in its content, so no template part can own the sidebar and an owner edits
 * it once per copy. With the front page's frame in a template, that chrome
 * is shared like any other the templates repeat.
 */
final class FrontPageChrome
{
    private const PLAIN_SLOT = '<!-- wp:post-content /-->';
    /** Renders no element of its own, so it adds no box deeper in the layout. */
    private const SLOT = '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->';

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $parts
     * @param array<string,true> $articleTemplates Slugs of the templates holding article chrome; gains the front page's.
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @return array{declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function extract(array &$pages, array &$templates, array &$parts, array &$articleTemplates, array $declarations, array $records): array
    {
        $bindings = array('declarations' => $declarations, 'records' => $records);
        $entries = array_filter($pages, static fn(array $page): bool => !empty($page['entrypoint']) && empty($page['synthetic']) && 'page' === ($page['post_type'] ?? null) && !isset($page['route_template']));
        $bySlug = array_flip(array_column($templates, 'slug'));
        $base = isset($bySlug['front-page']) ? 'front-page' : 'page';
        if (1 !== count($entries) || !isset($bySlug[$base]) || isset($templates[$bySlug[$base]]['source_path'])) return $bindings;
        $frame = str_replace(self::PLAIN_SLOT, self::SLOT, $templates[$bySlug[$base]]['canonical_block_markup']);
        if (1 !== substr_count($frame, self::SLOT)) return $bindings;
        $entry = array_key_first($entries);
        $page = $pages[$entry];
        $markup = $page['canonical_block_markup'];
        $slot = self::ownContent($markup, self::articleBoxes($templates, $articleTemplates));
        if (null === $slot) return $bindings;
        [$start, $end] = $slot;
        $bound = PostChrome::postBoundBlockRanges($declarations, $records, $page);
        // A block a runtime entity binds stays in the page that declares it.
        foreach ($bound as $range) if ($range['offset'] < $start || $range['offset'] + $range['length'] > $end) return $bindings;
        $content = substr($markup, $start, $end - $start);
        if (array() !== $bound) {
            $source = $page['source_path'];
            $projection = BindingAnchors::reproject($declarations, $records, array($source => $markup), array($source => $content), static fn(string $path, int $offset): array => array($path, $offset - $start), resetProjectedAnchor: true);
            if (null === $projection) return $bindings;
            $bindings = $projection;
            $pages[$entry]['_projected_source_block_markup'] = $content;
        }
        $pages[$entry]['canonical_block_markup'] = $content;
        $pages[$entry]['content_hash'] = WordPressSitePlan::contentHash($content);
        $target = 'templates/front-page.html';
        $template = $templates[$bySlug[$base]];
        $template['canonical_block_markup'] = str_replace(self::SLOT, substr($markup, 0, $start) . self::SLOT . substr($markup, $end), $frame);
        $templates[$bySlug['front-page'] ?? count($templates)] = array(
            'slug' => 'front-page',
            'target_path' => $target,
            'reconciliation_identity' => WordPressSitePlan::identity('template', 'wordpress-site-plan/' . $target, $target),
            'content_hash' => WordPressSitePlan::contentHash($template['canonical_block_markup']),
        ) + $template;
        foreach ($parts as &$part) $part = TemplateSlugs::withDerivedTemplate($part, $base, 'front-page');
        unset($part);
        $articleTemplates['front-page'] = true;
        return $bindings;
    }

    /**
     * Every box the article templates render, with the number of templates
     * rendering it.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,true> $articleTemplates
     * @return array<string,int>
     */
    private static function articleBoxes(array $templates, array $articleTemplates): array
    {
        $boxes = array();
        foreach ($templates as $template) {
            if (!isset($articleTemplates[$template['slug']])) continue;
            $markup = $template['canonical_block_markup'];
            $own = array();
            foreach ((new BlockMarkupIndex($markup))->ranges() as $range) $own[substr($markup, $range['offset'], $range['length'])] = true;
            foreach (array_keys($own) as $box) $boxes[$box] = ($boxes[$box] ?? 0) + 1;
        }
        return $boxes;
    }

    /**
     * The run of blocks that is the page's own, once the chrome it repeats
     * is set aside. The chrome sits beside that run in one layout box, and
     * every other block around the run is one the article templates render
     * too, so no content of the page leaves it. Null without such a layout.
     *
     * @param array<string,int> $boxes
     * @return array{int,int}|null Start and end offsets.
     */
    private static function ownContent(string $markup, array $boxes): ?array
    {
        $index = new BlockMarkupIndex($markup);
        $box = static fn(array $range): string => substr($markup, $range['offset'], $range['length']);
        // Chrome an owner edits, stored by more than one template.
        $shared = static fn(array $range): bool => 1 < ($boxes[$box($range)] ?? 0) && ThemeTemplates::worthSharing($box($range)) && !ShellCandidateDiscovery::hasEmptyContent($box($range)) && !ShellCandidateDiscovery::containsMainLandmark($box($range)) && 1 === substr_count($markup, $box($range));
        $level = $index->topLevel();
        while (array() !== $level) {
            $own = array_values(array_filter($level, static fn(array $range): bool => !isset($boxes[$box($range)])));
            if (array() === $own) return null;
            if (array() !== array_filter($level, $shared)) {
                $start = $own[0]['offset'];
                $last = $own[count($own) - 1];
                $end = $last['offset'] + $last['length'];
                // Chrome between two of the page's blocks holds its place there.
                foreach ($level as $range) if ($shared($range) && $range['offset'] > $start && $range['offset'] < $end) return null;
                return array($start, $end);
            }
            // The page's layout continues in its one box of its own.
            if (1 !== count($own)) return null;
            $level = $index->children($own[0]);
        }
        return null;
    }
}
