<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/** Carries a lowered RichText link into the post template without changing its CSS ownership. */
final class ListingReadMoreProjection
{
    public const CARRIER = 'blocksEngineReadMoreCarrier';

    /**
     * @param array<string,string> $paragraph
     * @param array<string,string> $anchor
     * @param array<string,mixed> $source
     */
    public static function block(string $content, array $paragraph, array $anchor, array $source): string
    {
        $decode = static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $attrs = array('content' => $content);
        $className = trim($decode($anchor['class'] ?? ''));
        if ('' !== $className) $attrs['className'] = $className;
        // The saved paragraph can carry preset paint and be part of a generated
        // selector's child chain. Keep that ownership separate from the link.
        $attrs['metadata'][self::CARRIER] = array_map($decode, array_intersect_key($paragraph, array('class' => true, 'style' => true)));
        if (isset($source['metadata']['blockVisibility'])) $attrs['metadata']['blockVisibility'] = $source['metadata']['blockVisibility'];
        if (isset($anchor['style'])) $attrs['metadata']['blocksEngineReadMoreLinkStyle'] = $decode($anchor['style']);
        return '<!-- wp:read-more ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    public static function bootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block_core/read-more', static function ( string $html, array $block ): string {
    $metadata = $block['attrs']['metadata'] ?? array();
    $carrier = $metadata['blocksEngineReadMoreCarrier'] ?? null;
    if ( '' === $html || ! is_array( $carrier ) ) return $html;
    $link_style = $metadata['blocksEngineReadMoreLinkStyle'] ?? null;
    if ( is_string( $link_style ) && '' !== ( $link_style = safecss_filter_attr( $link_style ) ) ) {
        $tag = new WP_HTML_Tag_Processor( $html );
        if ( $tag->next_tag( 'A' ) ) {
            $existing = $tag->get_attribute( 'style' );
            $tag->set_attribute( 'style', ( is_string( $existing ) ? $existing . ';' : '' ) . $link_style );
            $html = $tag->get_updated_html();
        }
    }
    $opening = '<p';
    foreach ( array( 'class', 'style' ) as $name ) {
        if ( ! is_string( $carrier[$name] ?? null ) ) continue;
        $value = 'style' === $name ? safecss_filter_attr( $carrier[$name] ) : $carrier[$name];
        $opening .= ' ' . $name . '="' . esc_attr( $value ) . '"';
    }
    return $opening . '>' . $html . '</p>';
}, 10, 2 );
PHP;
    }
}
