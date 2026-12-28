<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use InvalidArgumentException;

/** Keep linked metadata and plain card labels on their own post through native block bindings. */
final class ListingFieldProjection
{
    /** @param array<string,mixed> $metadata */
    public static function assertMetadata(array $metadata): void
    {
        if (array_key_exists('excerpt', $metadata) && !is_string($metadata['excerpt'])) throw new InvalidArgumentException('Source-backed excerpts must be strings.');
        if (array_key_exists('featured_image', $metadata)) {
            $image = $metadata['featured_image'];
            $valid = is_array($image) && is_string($image['alt'] ?? null) && (array_key_exists('source_url', $image)
                ? PostBlocks::isRemoteImageUrl($image['source_url']) && !array_key_exists('asset_token', $image) && !array_key_exists('target_path', $image)
                : is_string($image['asset_token'] ?? null) && '' !== $image['asset_token'] && (!array_key_exists('target_path', $image) || (is_string($image['target_path']) && '' !== $image['target_path'])));
            if (!$valid) throw new InvalidArgumentException('A featured image handoff names its alt text and either a plan asset token, with its theme target path once resolved, or only an absolute http(s) source URL.');
        }
        if (!array_key_exists('post_meta', $metadata)) return;
        if (!is_array($metadata['post_meta'])) throw new InvalidArgumentException('Source-backed post metadata must be a string map.');
        foreach ($metadata['post_meta'] as $key => $value) if (!is_string($key) || '' === $key || !is_string($value)) throw new InvalidArgumentException('Source-backed post metadata must be a string map.');
    }

    /**
     * Name each featured-image handoff by its declared theme write, so the
     * consumer attaches the same file the plan materializes. A remote image
     * has no theme write and keeps its source URL.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array{token:string,source_path:string,target_path:string}> $tokens
     * @return array<int,array<string,mixed>>
     */
    public static function resolveFeaturedImageTargets(array $pages, array $tokens): array
    {
        $targets = array_column($tokens, 'target_path', 'token');
        foreach ($pages as &$page) {
            $image = $page['metadata']['featured_image'] ?? null;
            if (!is_array($image) || isset($image['source_url'])) continue;
            $target = $targets[$image['asset_token'] ?? ''] ?? null;
            if (is_string($target)) $page['metadata']['featured_image']['target_path'] = $target;
            else unset($page['metadata']['featured_image']);
        }
        unset($page);
        return $pages;
    }

    public static function isLinkedMetadata(string $markup): bool
    {
        if (str_contains($markup, WordPressSitePlan::TOKEN_PREFIX) || preg_match('/<(?:img|svg|video|audio|iframe|input|button|select|textarea)\b/i', $markup)) return false;
        $document = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return false;
        $links = 0;
        foreach ($paragraph->childNodes as $child) {
            if ($child instanceof \DOMElement && 'a' === strtolower($child->tagName)) { ++$links; continue; }
            if (!preg_match('/^[\s·|,\/;•—–]*$/u', $child->textContent ?? '')) return false;
        }
        return $links > 0;
    }

    /**
     * A card paragraph made of separate inline parts that each repeat a whole
     * line of the post (its date, reading time or byline), joined only by
     * separators. Its whole text never equals a single post line, so an
     * excerpt or body paragraph does not qualify.
     *
     * @param array<string,true> $postTexts Visible texts of the post's leaf blocks.
     */
    public static function isPostMetadataLine(string $markup, array $postTexts): bool
    {
        if (str_contains($markup, WordPressSitePlan::TOKEN_PREFIX) || preg_match('/<(?:a|img|svg|video|audio|iframe|input|button|select|textarea)\b/i', $markup)) return false;
        $document = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return false;
        $parts = 0;
        foreach ($paragraph->childNodes as $child) {
            $text = ListingExcerptProjection::text((string) $child->textContent);
            if (!$child instanceof \DOMElement) {
                if (!preg_match('/^[\s·|,\/;•—–]*$/u', $text)) return false;
                continue;
            }
            if ('' === $text || preg_match('/^[·|,\/;•—–]+$/u', $text)) continue;
            if (!isset($postTexts[$text])) return false;
            ++$parts;
        }
        return $parts > 1 && !isset($postTexts[ListingExcerptProjection::text($markup)]);
    }

    /** @param list<string> $paragraphs */
    public static function content(array $paragraphs): string
    {
        $content = '';
        // Slice the authored inner markup rather than reserializing it: libxml
        // percent-encodes URL attributes on some versions, which would corrupt
        // reference tokens such as image sources.
        foreach ($paragraphs as $markup) {
            if (preg_match('/<p\b[^>]*>(.*)<\/p>/s', $markup, $match)) $content .= $match[1];
        }
        return $content;
    }

    /** @param array<string,mixed> $attrs */
    public static function paragraph(string $source, array $attrs, string $key, string $content): string
    {
        $document = HtmlSerialization::parseDocument('<body>' . $source . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return $source;
        $marker = 'blocks-engine-listing-bound-meta';
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . $marker);
        $paragraph->setAttribute('class', trim($paragraph->getAttribute('class') . ' ' . $marker));
        $opening = strstr($document->saveHTML($paragraph), '>', true) . '>';
        $attrs['metadata']['bindings']['content'] = array('source' => 'core/post-meta', 'args' => array('key' => $key));
        return '<!-- wp:paragraph ' . BlockAttributes::encode($attrs) . ' -->' . $opening . $content . '</p><!-- /wp:paragraph -->';
    }

    public static function optional(string $markup, string $key): string
    {
        return preg_replace_callback('/^<!-- wp:([^ ]+) (\{.*?\}) (\/?)-->/s', static function (array $match) use ($key): string {
            $attrs = BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . $match[2]);
            $attrs['metadata']['blocksEngineOptionalListingField'] = $key;
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' ' . $match[3] . '-->';
        }, $markup) ?? $markup;
    }

    /** One of several markups a card slot can hold: rendered only for a post whose field has this value. */
    public static function variant(string $markup, string $key, string $value): string
    {
        return preg_replace_callback('/^<!-- wp:([^ ]+) (\{.*?\} )?(\/?)-->/s', static function (array $match) use ($key, $value): string {
            $attrs = '' === $match[2] ? array() : BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . rtrim($match[2]));
            $attrs['metadata']['blocksEngineListingVariant'] = array('key' => $key, 'value' => $value);
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' ' . $match[3] . '-->';
        }, $markup) ?? $markup;
    }

    public static function variantBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $html, array $block, WP_Block $instance ): string {
    $variant = $block['attrs']['metadata']['blocksEngineListingVariant'] ?? null;
    if ( ! is_array( $variant ) || ! is_string( $variant['key'] ?? null ) ) return $html;
    // core/group does not request postId; the post template sets the global post.
    $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
    $value = get_post_meta( $post_id, $variant['key'], true );
    if ( '' === $value ) {
        // A post written after the import shows what its author's other posts show.
        $others = get_posts( array( 'post_type' => (string) get_post_type( $post_id ), 'author' => (int) get_post_field( 'post_author', $post_id ), 'meta_key' => $variant['key'], 'numberposts' => 1, 'fields' => 'ids' ) );
        $value = $others ? get_post_meta( $others[0], $variant['key'], true ) : '';
    }
    return ( $variant['value'] ?? null ) === $value ? $html : '';
}, 10, 3 );
PHP;
    }

    /** The first and the last card of a page drop the classes their place in the list does not take. */
    public static function edgeCardBootstrap(): string
    {
        return <<<'PHP'
add_action( 'the_post', static function ( $post, $query = null ): void {
    if ( $query instanceof WP_Query ) $GLOBALS['blocks_engine_card_edges'] = array( 'first' => 0 === $query->current_post, 'last' => $query->current_post + 1 === $query->post_count );
}, 10, 2 );
add_filter( 'render_block', static function ( string $html, array $block ): string {
    $classes = $block['attrs']['metadata']['blocksEngineEdgeCardClasses'] ?? null;
    if ( ! is_array( $classes ) ) return $html;
    $card = new WP_HTML_Tag_Processor( $html );
    if ( ! $card->next_tag() ) return $html;
    foreach ( $classes as $class => $edge ) if ( ! empty( $GLOBALS['blocks_engine_card_edges'][ $edge ] ) ) $card->remove_class( (string) $class );
    return $card->get_updated_html();
}, 10, 2 );
PHP;
    }

    /** A date without a year names it for a post of an earlier year. */
    public static function earlierYearBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block_data', static function ( array $block ): array {
    $year = $block['attrs']['metadata']['blocksEngineEarlierYear'] ?? null;
    if ( is_string( $year ) && get_the_date( 'Y' ) !== wp_date( 'Y' ) ) $block['attrs']['format'] .= $year;
    return $block;
} );
PHP;
    }

    /** A featured image without a stated height shows the box ratio its post's own card had. */
    public static function imageRatioBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block_data', static function ( array $block ): array {
    $key = $block['attrs']['metadata']['blocksEngineListingImageRatio'] ?? null;
    $ratio = is_string( $key ) ? get_post_meta( (int) get_the_ID(), $key, true ) : '';
    if ( is_string( $ratio ) && '' !== $ratio ) $block['attrs']['aspectRatio'] = $ratio;
    return $block;
} );
PHP;
    }

    public static function optionalBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $html, array $block, WP_Block $instance ): string {
    $key = $block['attrs']['metadata']['blocksEngineOptionalListingField'] ?? null;
    if ( ! is_string( $key ) ) return $html;
    // core/group does not request postId; the post template sets the global post.
    return '0' === get_post_meta( (int) ( $instance->context['postId'] ?? get_the_ID() ), $key, true ) ? '' : $html;
}, 10, 3 );
PHP;
    }

    /**
     * Registers the fields core/post-meta bindings read. Protected keys
     * (`_wp_page_template` template assignments) are persisted with the page
     * but never bound: registering one for REST without an auth callback makes
     * WordPress refuse every editor save whose meta includes it.
     *
     * @param list<array<string,mixed>> $pages
     */
    public static function bootstrap(array $pages): string
    {
        $keys = array();
        foreach ($pages as $page) {
            self::assertMetadata($page['metadata']);
            foreach (array_keys($page['metadata']['post_meta'] ?? array()) as $key) if (!str_starts_with($key, '_')) $keys[$page['post_type']][$key] = true;
        }
        $lines = array();
        foreach ($keys as $type => $fields) foreach (array_keys($fields) as $key) {
            $lines[] = "add_action( 'init', static function (): void { register_post_meta( " . var_export($type, true) . ', ' . var_export($key, true) . ", array( 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'sanitize_callback' => 'wp_kses_post' ) ); } );";
        }
        return implode("\n", $lines);
    }
}
