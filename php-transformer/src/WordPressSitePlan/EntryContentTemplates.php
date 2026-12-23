<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/** Shares single layouts already split at a proven microformat article boundary. */
final class EntryContentTemplates
{
    public const META = '_blocks_engine_single_chrome';

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,true> $extracted
     * @return array<string,true> Overrides ready to share.
     */
    public static function project(array &$pages, array &$templates, array $extracted): array
    {
        if (array() === $extracted) return array();
        $bySlug = array_flip(array_column($templates, 'slug'));
        $groups = array();
        foreach ($pages as $i => $page) {
            $slug = $page['route_template'] ?? '';
            if (!isset($extracted[$slug], $bySlug[$slug]) || isset($page['metadata']['post_meta'][self::META])) continue;
            $j = $bySlug[$slug];
            $candidate = self::layout($templates[$j]['canonical_block_markup'], $page);
            if (null === $candidate) continue;
            $identity = WordPressSitePlan::contentHash(ChromeIdentity::markup($candidate['markup']));
            $groups[$identity][$i] = $candidate + array('template' => $j);
        }
        $projected = array();
        $groups = array_filter($groups, static fn(array $group): bool => count($group) > 1);
        self::shareWithNewPosts($pages, $templates, $groups);
        foreach ($groups as $group) {
            $markup = reset($group)['markup'];
            foreach ($group as $i => $candidate) {
                $j = $candidate['template'];
                $projected[$templates[$j]['slug']] = true;
                $templates[$j]['canonical_block_markup'] = $markup;
                $templates[$j]['content_hash'] = WordPressSitePlan::contentHash($markup);
                if (null !== $candidate['title']) $pages[$i]['title'] = $candidate['title'];
                if (array() !== $candidate['fragments']) $pages[$i]['metadata']['post_meta'][self::META] = (string) json_encode($candidate['fragments'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        return $projected;
    }

    /**
     * The design most posts share also serves posts written later. When every
     * captured post left `single` for its own layout, that template renders
     * only new posts, so it takes the design and the group folds into it.
     * Slots without a captured fragment render nothing on a new post.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,array<int,array{markup:string,template:int}>> $groups
     */
    private static function shareWithNewPosts(array $pages, array &$templates, array $groups): void
    {
        $single = array_search('single', array_column($templates, 'slug'), true);
        if (false === $single || isset($templates[$single]['source_path'])) return;
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null) && 'single' === TemplateSlugs::forPage($page)) return;
        // Keep every shell part the generic template already renders.
        $parts = self::partSlugs($templates[$single]['canonical_block_markup']);
        $groups = array_filter($groups, static fn(array $group): bool => array() === array_diff($parts, self::partSlugs(reset($group)['markup'])));
        if (array() === $groups) return;
        usort($groups, static fn(array $a, array $b): int => count($b) <=> count($a));
        $design = reset($groups[0]);
        $own = array_intersect_key($templates[$single], array_flip(array('slug', 'target_path', 'reconciliation_identity')));
        $templates[$single] = array('canonical_block_markup' => $design['markup'], 'content_hash' => WordPressSitePlan::contentHash($design['markup'])) + $own + $templates[$design['template']];
    }

    /** @return list<string> */
    private static function partSlugs(string $markup): array
    {
        preg_match_all('/<!-- wp:template-part \{[^>]*?"slug":"([^"]+)"/', $markup, $matches);
        return $matches[1];
    }

    /** @param array<string,mixed> $page @return array{markup:string,title:?string,fragments:array<string,string>}|null */
    private static function layout(string $markup, array $page): ?array
    {
        if (1 !== substr_count($markup, '<!-- wp:post-content /-->')) return null;
        $index = new BlockMarkupIndex($markup);
        $contentOffset = strpos($markup, '<!-- wp:post-content /-->');
        $post = null;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] >= $contentOffset || $range['offset'] + $range['length'] <= $contentOffset) continue;
            $attrs = PostBlocks::sourceAttributes(substr($markup, $range['offset'], $range['length']));
            if (in_array('hentry', preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), true)) $post = $range;
        }
        if (null === $post) return null;
        $edits = array();
        $fragments = array();
        $end = 0;
        $title = null;
        $fields = array();
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $end) continue;
            $slice = substr($markup, $range['offset'], $range['length']);
            $attrs = PostBlocks::sourceAttributes($slice);
            $classes = preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array();
            $anchor = (string) ($attrs['anchor'] ?? '');
            $field = null;
            $replacement = null;
            if ($range['offset'] < $contentOffset && 'heading' === PostBlocks::sourceBlockName($slice)) {
                $field = $range['offset'] > $post['offset'] && in_array('entry-title', $classes, true) ? 'title' : (in_array('date-header', $classes, true) ? 'date' : null);
                if (null === $field) continue;
                if (isset($fields[$field])) return null;
                $fields[$field] = true;
                $text = ListingExcerptProjection::text($slice);
                $published = $page['publication_local_time'] ?? $page['publication_timestamp'] ?? null;
                $format = PublicationDate::visibleFormat($text);
                if ('date' === $field && null !== $format && is_string($published) && ($date = date_create_immutable($published)) && $date->format($format) === $text) {
                    $replacement = PostBlocks::date($slice);
                    // May is spelled identically in both month formats.
                    if ('05' === $date->format('m')) $replacement = str_replace('"format":"l, M j, Y"', '"format":"l, F j, Y"', $replacement);
                } elseif ('title' === $field && !str_contains($slice, '<a ') && '' !== $text && ($text === ($page['title'] ?? '') || (!isset($page['metadata']['declared_content']['title']) && str_ends_with((string) ($page['title'] ?? ''), ': ' . $text)))) {
                    $replacement = PostBlocks::title($slice);
                    $title = $text;
                }
            } elseif ($range['offset'] > $post['offset'] && $range['offset'] < $contentOffset && 1 === preg_match('/\A[0-9]+\z/', $anchor) && '' === trim(strip_tags($slice)) && array() === $index->children($range)) {
                $field = 'bookmark';
            } elseif ($range['offset'] > $contentOffset) {
                foreach (array('post-footer', 'comments', 'blog-pager', 'feed-links') as $role) {
                    if (in_array($role, $classes, true)) $field = $role;
                }
                if (in_array('BlogArchive', $classes, true)) {
                    $replacement = self::archive($slice, $fragments);
                }
            }
            if (null === $replacement && null !== $field) {
                if (isset($fragments[$field]) || !self::staticFragment($slice)) return null;
                $fragments[$field] = $slice;
                $replacement = self::slot('group', array(), $field, '<div class="wp-block-group"></div><!-- /wp:group -->');
            }
            if (null === $replacement) continue;
            $end = $range['offset'] + $range['length'];
            $edits[] = $range + array('markup' => $replacement);
        }
        // An entry names its title. A date heading is optional: a blog can
        // hide it, and layouts with and without one never compare equal.
        if (!isset($fields['title'])) return null;
        foreach (array_reverse($edits) as $edit) $markup = substr_replace($markup, $edit['markup'], $edit['offset'], $edit['length']);
        return array('markup' => $markup, 'title' => $title, 'fragments' => $fragments);
    }

    /** The runtime replays saved HTML, so never move blocks that need rendering. */
    private static function staticFragment(string $markup): bool
    {
        preg_match_all('/<!--\s*wp:([^\s>]+)/', $markup, $blocks);
        return array() === array_diff($blocks[1], array('group', 'paragraph', 'heading', 'image', 'list', 'list-item', 'html', 'spacer', 'separator'));
    }

    /** @param array<string,mixed> $attrs */
    private static function slot(string $block, array $attrs, string $field, string $rest): string
    {
        $attrs['metadata']['blocksEngineSingleChrome'] = $field;
        return '<!-- wp:' . $block . ' ' . BlockAttributes::encode($attrs) . ' -->' . $rest;
    }

    /**
     * Share the archive tree, retaining the captured open state and post links
     * as small overrides. A year row can contain other archive rows, so only
     * its toggle is a slot, never the whole branch.
     * @param array<string,string> $fragments
     */
    private static function archive(string $markup, array &$fragments): string
    {
        $index = new BlockMarkupIndex($markup);
        $edits = array();
        $ordinal = 0;
        foreach ($index->ranges() as $range) {
            $slice = substr($markup, $range['offset'], $range['length']);
            $attrs = PostBlocks::sourceAttributes($slice);
            if ('group' !== PostBlocks::sourceBlockName($slice) || !preg_match('/\barchivedate\b/', (string) ($attrs['className'] ?? ''))) continue;
            $field = 'archive-' . ++$ordinal;
            $expanded = in_array('expanded', explode(' ', $attrs['className']), true);
            $opening = strpos($slice, '-->');
            if (false === $opening) continue;
            $attrs['className'] = preg_replace('/\bexpanded\b/', 'collapsed', $attrs['className']);
            $edits[$range['offset']] = array($opening + 3, self::slot('group', $attrs, $field, ''));
            $html = strpos($slice, '>', $opening + 3);
            if (false === $html) continue;
            $tag = substr($slice, $opening + 3, $html - $opening - 2);
            $edits[$range['offset'] + $opening + 3] = array(strlen($tag), preg_replace('/\bexpanded\b/', 'collapsed', $tag) ?? $tag);
            if ($expanded) $fragments[$field] = '';
            foreach ($index->children($range) as $child) {
                $part = substr($markup, $child['offset'], $child['length']);
                $classes = explode(' ', (string) (PostBlocks::sourceAttributes($part)['className'] ?? ''));
                if (in_array('toggle', $classes, true)) {
                    $edits[$child['offset']] = array($child['length'], str_replace(array(' toggle-open', '▼'), array('', '►'), $part));
                } elseif (in_array('posts', $classes, true) && 'list' === PostBlocks::sourceBlockName($part)) {
                    $fragments[$field] = $part;
                    $edits[$child['offset']] = array($child['length'], '');
                }
            }
        }
        krsort($edits);
        foreach ($edits as $offset => [$length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
        return $markup;
    }

    /** Render captured per-entry furniture only on its owning single route. */
    public static function bootstrap(): string
    {
        return <<<'PHP'
$blocks_engine_single_chrome = static function ( string $content, array $block ): string {
    $field = $block['attrs']['metadata']['blocksEngineSingleChrome'] ?? null;
    if ( ! is_string( $field ) || ! is_singular( 'post' ) ) return $content;
    $fragments = json_decode( (string) get_post_meta( get_queried_object_id(), '_blocks_engine_single_chrome', true ), true );
    $fragment = $fragments[$field] ?? null;
    // An archive row renders its own content; any other slot is empty without a fragment.
    $archive = str_starts_with( $field, 'archive-' );
    if ( ! is_string( $fragment ) ) return $archive ? $content : '';
    // The saved fragments are static capture HTML, never executable blocks.
    $fragment = wp_kses_post( preg_replace( '/<!--.*?-->/s', '', $fragment ) ?? '' );
    if ( ! $archive ) return $fragment;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'LI' ) ) return $content;
    $tag->remove_class( 'collapsed' );
    $tag->add_class( 'expanded' );
    if ( $tag->next_tag( array( 'class_name' => 'zippy' ) ) ) $tag->add_class( 'toggle-open' );
    $content = $tag->get_updated_html();
    $content = preg_replace( '/►/u', '▼', $content, 1 ) ?? $content;
    $end = strrpos( $content, '</li>' );
    return false === $end ? $content : substr_replace( $content, $fragment, $end, 0 );
};
add_filter( 'render_block_core/group', $blocks_engine_single_chrome, 10, 2 );
PHP;
    }
}
