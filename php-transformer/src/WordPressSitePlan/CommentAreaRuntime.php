<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * One comments area for a post whose device copies each hold its place.
 *
 * Core's comment form and comments print fixed ids, which reply links, labels
 * and a submitted comment's address name. So only the first copy renders the
 * area; the others render its empty place, and the area moves to the place
 * the visitor's device shows.
 */
final class CommentAreaRuntime
{
    public static function bootstrap(): string
    {
        return strtr(<<<'PHP'
$blocks_engine_comment_areas = array();
add_filter( 'pre_render_block', static function ( $html, array $block ) use ( &$blocks_engine_comment_areas ) {
    if ( null !== $html || 'core/comments' !== ( $block['blockName'] ?? null ) || ! isset( $block['attrs']['metadata']['__AREA__'] ) ) return $html;
    $post_id = (int) get_the_ID();
    if ( ! isset( $blocks_engine_comment_areas[ $post_id ] ) ) return $html;
    return '' === $blocks_engine_comment_areas[ $post_id ] ? '' : '<div class="wp-block-comments" data-blocks-engine-comment-area="' . $post_id . '"></div>';
}, 10, 2 );
add_filter( 'render_block_core/comments', static function ( string $html, array $block ) use ( &$blocks_engine_comment_areas ): string {
    if ( ! isset( $block['attrs']['metadata']['__AREA__'] ) ) return $html;
    $post_id = (int) get_the_ID();
    $blocks_engine_comment_areas[ $post_id ] = trim( $html );
    $tag = new WP_HTML_Tag_Processor( $html );
    if ( ! $tag->next_tag() ) return $html;
    $tag->set_attribute( 'data-blocks-engine-comment-area', (string) $post_id );
    wp_register_script( 'blocks-engine-comment-area', false, array(), null, true );
    wp_enqueue_script( 'blocks-engine-comment-area' );
    if ( ! wp_scripts()->get_data( 'blocks-engine-comment-area', 'after' ) ) wp_add_inline_script( 'blocks-engine-comment-area', __SCRIPT__ );
    return $tag->get_updated_html();
}, 10, 2 );
PHP, array('__AREA__' => RenderMetadataVocabulary::COMMENT_AREA, '__SCRIPT__' => var_export(self::script(), true)));
    }

    public static function script(): string
    {
        return <<<'JS'
( function() {
    var name = 'data-blocks-engine-comment-area';
    function place() {
        var places = Array.from( document.querySelectorAll( '[' + name + ']' ) );
        places.forEach( function( area ) {
            if ( ! area.firstElementChild || area.getClientRects().length ) return;
            var shown = places.find( function( other ) {
                return other !== area && other.getAttribute( name ) === area.getAttribute( name ) && other.getClientRects().length;
            } );
            if ( ! shown ) return;
            while ( area.firstChild ) shown.appendChild( area.firstChild );
            var target = location.hash.length > 1 && document.getElementById( location.hash.slice( 1 ) );
            if ( target && shown.contains( target ) ) target.scrollIntoView();
        } );
    }
    place();
    window.addEventListener( 'load', place );
    window.addEventListener( 'resize', place );
}() );
JS;
    }
}
