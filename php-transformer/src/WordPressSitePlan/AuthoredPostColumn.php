<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * The text column of posts authored after the import.
 *
 * Captured post bodies bring their own column, beside full-width sections, so
 * the shared single template cannot constrain its content slot. A post written
 * in WordPress is bare blocks and would span the viewport. The slot records
 * the captured column in its metadata, and the theme applies it as the slot's
 * layout only while such a post renders: both keep one template.
 */
final class AuthoredPostColumn
{
    public const MARKER = 'blocksEngineAuthoredLayout';

    /** The bare slot, and the one whose element a layout frame leaves out. */
    private const SLOTS = array(
        '<!-- wp:post-content /-->' => array(),
        '<!-- wp:post-content {"className":"' . WordPressSitePlan::FRAME_CONTENT_CLASS . '"} /-->' => array('className' => WordPressSitePlan::FRAME_CONTENT_CLASS),
    );

    /**
     * @param array<int,array<string,mixed>> $templates
     * @param array{prose_width:float|int,prose_padding:?list<float|int>}|null $column
     * @return array<int,array<string,mixed>>
     */
    public static function project(array $templates, ?array $column): array
    {
        if (null === $column) return $templates;
        foreach ($templates as &$template) {
            if ('single' !== $template['slug']) continue;
            $markup = $template['canonical_block_markup'];
            // A slot inside a captured box is already in the column that box
            // sets: the bodies left it there when the template took it over.
            if (1 !== preg_match_all('/<!-- wp:post-content\s[^\n]*?\/-->/', $markup, $slots, PREG_OFFSET_CAPTURE)) continue;
            [$source, $offset] = $slots[0][0];
            if (!isset(self::SLOTS[$source]) || self::isNested($markup, $offset)) continue;
            $layout = array('layout' => array('type' => 'constrained', 'contentSize' => self::px($column['prose_width'])));
            $padding = $column['prose_padding'] ?? array(0, 0);
            if ($padding[0] > 0 || $padding[1] > 0) $layout['style'] = array('spacing' => array('padding' => array('left' => self::px($padding[0]), 'right' => self::px($padding[1]))));
            $slot = '<!-- wp:post-content ' . BlockAttributes::encode(self::SLOTS[$source] + array('metadata' => array(self::MARKER => $layout))) . ' /-->';
            $template['canonical_block_markup'] = substr_replace($markup, $slot, $offset, strlen($source));
            $template['content_hash'] = WordPressSitePlan::contentHash($template['canonical_block_markup']);
        }
        unset($template);
        return $templates;
    }

    /**
     * Theme source applying the recorded layout to posts the import did not
     * create, by captured identity or, where it was not kept, captured route.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    public static function bootstrap(array $pages): string
    {
        $captured = array();
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null) && isset($page['route']['path'])) $captured[trim((string) $page['route']['path'], '/')] = true;
        return strtr(<<<'PHP'
add_filter( 'render_block_data', static function ( array $block ): array {
    $layout = 'core/post-content' === ( $block['blockName'] ?? null ) ? ( $block['attrs']['metadata']['__MARKER__'] ?? null ) : null;
    if ( ! is_array( $layout ) || ! is_singular( 'post' ) ) return $block;
    $id = get_queried_object_id();
    if ( '' !== (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) || isset( __CAPTURED__[ trim( (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ), '/' ) ] ) ) return $block;
    // The layout needs the slot's own element, which a layout frame leaves out.
    unset( $block['attrs']['className'] );
    $block['attrs'] = array_merge( $block['attrs'], $layout );
    return $block;
} );
PHP, array('__MARKER__' => self::MARKER, '__CAPTURED__' => BootstrapData::literal($captured)));
    }

    private static function isNested(string $markup, int $offset): bool
    {
        foreach ((new BlockMarkupIndex($markup))->ranges() as $range) {
            if ($range['offset'] < $offset && $range['offset'] + $range['length'] > $offset) return true;
        }
        return false;
    }

    private static function px(float|int $value): string
    {
        return round((float) $value, 3) . 'px';
    }
}
