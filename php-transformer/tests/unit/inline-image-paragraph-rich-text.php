<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

/**
 * A paragraph that mixes an inline image with text stays a native, editable
 * core/paragraph. Gutenberg carries the `<img>` as its `core/image` RichText
 * object, so the paragraph keeps the image's src, alt and size beside its text
 * and links. Before, the `<img>` tripped the RichText fallback gate and the
 * whole paragraph silently became a core/html island.
 *
 * The narrow scope is part of the contract: an image inside a custom host or a
 * pending lazy-source image keeps the core/html fallback, a `<picture>` keeps
 * its media row, and an image-only paragraph keeps its core/image route.
 */

$findBlock = static function (array $blocks, string $name) use (&$findBlock): ?array {
    foreach ( $blocks as $block ) {
        if ( $name === ($block['blockName'] ?? '') ) {
            return $block;
        }
        $nested = $findBlock($block['innerBlocks'] ?? array(), $name);
        if ( null !== $nested ) {
            return $nested;
        }
    }
    return null;
};
$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray();

$failures = array();
$image    = '<img class="wp-image-12 alignnone" src="/media/logo.png" alt="Example logo" width="91" height="47">';

// 1. An image before, between, or beside linked text stays inside one editable paragraph.
foreach ( array(
    'leading image'     => array( '<p>' . $image . ' Learn more.</p>', '#^' . preg_quote($image, '#') . ' Learn more\.$#' ),
    'image within text' => array( '<p>Learn ' . $image . ' more.</p>', '#^Learn ' . preg_quote($image, '#') . ' more\.$#' ),
    'promo banner'      => array( '<div class="banner"><div class="banner-text"><span>' . $image . ' Learn how X is <a href="https://example.com/rx">transforming</a> the region.</span></div></div>', '#^<span>' . preg_quote($image, '#') . '\s+Learn how X is <a href="https://example\.com/rx">transforming</a> the region\.</span>$#' ),
) as $name => [ $source, $pattern ] ) {
    $result    = $transform($source);
    $markup    = (string) ($result['serialized_blocks'] ?? '');
    $paragraph = $findBlock($result['blocks'] ?? array(), 'core/paragraph');
    if ( null === $paragraph
        || str_contains($markup, '<!-- wp:html')
        || 1 !== preg_match($pattern, trim((string) ($paragraph['attrs']['content'] ?? '')))
        || 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '') ) {
        $failures[] = $name . ' stays an editable core/paragraph carrying the inline image: ' . $markup;
    }
}

// 2. Images RichText cannot carry as-is keep their existing routes.
foreach ( array(
    'image in a custom host stays core/html'      => array( '<p>Before <media-frame><img src="/media/a.png" width="30" height="30" alt="A"></media-frame> after</p>', 'core/html' ),
    'picture beside text keeps its media row'     => array( '<p><picture><source srcset="/media/a.webp"><img src="/media/a.png" alt="A"></picture> Caption</p>', 'core/group' ),
    'unresolved placeholder beside text stays core/html' => array( '<p><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" data-src="javascript:alert(1)" alt="A"> Caption</p>', 'core/html' ),
    'image-only paragraph stays core/image'       => array( '<p><img src="/media/a.png" alt="A" width="91" height="47"></p>', 'core/image' ),
) as $name => [ $source, $expected ] ) {
    $result = $transform($source);
    if ( $expected !== ($result['blocks'][0]['blockName'] ?? null) ) {
        $failures[] = $name . ': ' . (string) ($result['serialized_blocks'] ?? '');
    }
}

// 3. Inline marks and image-only runs use the same native image primitives.
foreach ( array(
    'bare styled image' => array( '<p><img src="/a.png" style="width:154px;height:155px"></p>', 'core/image' ),
    'bare image beside text' => array( '<p><img src="/e.png" width="16" height="16" alt="x"> Text</p>', 'core/paragraph' ),
    'styled span beside text' => array( '<p><span style="font-size:14px"><img src="/e.png" width="16" height="16" alt="x"> Text</span></p>', 'core/paragraph' ),
    'styled image-only span' => array( '<p><span style="font-size:14px"><img src="/a.png" style="width:154px;height:155px"></span></p>', 'core/image' ),
    'image-only span' => array( '<p><span><img src="/a.png" style="width:154px;height:155px"></span></p>', 'core/image' ),
    'underlined image beside text' => array( '<p><u><img src="/e.png" width="16" height="16" alt="x"> Text</u></p>', 'core/paragraph' ),
    'multiple images with nbsp' => array( '<p><img src="/a.png" style="width:154px;height:155px">&nbsp;<img src="/b.png" width="16" height="16"></p>', 'core/paragraph' ),
    'multiple images with whitespace' => array( '<p><img src="/a.png">' . " \n " . '<img src="/b.png"></p>', 'core/paragraph' ),
    'nested image-only marks' => array( '<p><u><strong><img src="/a.png" style="width:154px;height:155px"></strong></u></p>', 'core/image' ),
    'marked multiple images' => array( '<p><u><img src="/a.png">&nbsp;<img src="/b.png"></u></p>', 'core/paragraph' ),
    'repeated image source' => array( '<p><img src="/a.png">&nbsp;<img src="/a.png"></p>', 'core/paragraph' ),
) as $name => [ $source, $expected ] ) {
    $result = $transform($source);
    $markup = (string) ($result['serialized_blocks'] ?? '');
    if ( null !== $findBlock($result['blocks'] ?? array(), 'core/html')
        || null === $findBlock($result['blocks'] ?? array(), $expected)
        || 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '') ) {
        $failures[] = $name . ' uses native image primitives: ' . $markup;
    }
    preg_match_all('/<img\\b[^>]*\\bsrc="([^"]+)"/', $source, $sources);
    foreach ( array_count_values($sources[1]) as $src => $count ) {
        if ( $count !== substr_count($markup, 'src="' . $src . '"') ) {
            $failures[] = $name . ' preserves image source ' . $src . ': ' . $markup;
        }
    }
    if ( 'underlined image beside text' === $name
        && ! str_contains($markup, '<u><img src="/e.png" width="16" height="16" alt="x"> Text</u>') ) {
        $failures[] = $name . ' preserves the mark and inline image attributes: ' . $markup;
    }
    if ( 'core/image' === $expected ) {
        $block = $findBlock($result['blocks'] ?? array(), 'core/image');
        if ( '154px' !== ($block['attrs']['width'] ?? null) || '155px' !== ($block['attrs']['height'] ?? null) ) {
            $failures[] = $name . ' preserves image geometry: ' . $markup;
        }
    }
}

// 4. An event handler never reaches the paragraph's RichText.
$handler = (string) ($transform('<p><img src="/media/a.png" alt="A" onload="track()"> Caption</p>')['serialized_blocks'] ?? '');
if ( str_contains(strtolower($handler), 'onload') || str_contains($handler, 'track()') ) {
    $failures[] = 'an image event handler is dropped: ' . $handler;
}

// 5. Artifact compilation preserves real raster data images, not lazy placeholders.
$dataSrc = 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';
$dataImage = '<img alt="" src="' . $dataSrc . '" style="width:50px;height:15px;">';
$rows = array(
    'inline raster data image' => array('<p>Before ' . $dataImage . ' after</p>', true),
    'nested styled marks' => array('<p>Before <span style="color:red"><span style="font-weight:bold">' . $dataImage . '</span></span> after</p>', true),
    'unsafe data image' => array('<p>Before <img alt="" src="data:text/html;base64,PHNjcmlwdD4=" style="width:50px;height:15px;"> after</p>', false),
    'empty source' => array('<p>Before <img alt="" src=""> after</p>', false),
);
foreach ( array('data-src', 'data-lazy-src', 'data-original', 'data-image-src', 'data-srcset', 'data-lazy-srcset') as $lazySource ) {
    $rows['pending ' . $lazySource] = array('<p>Before ' . str_replace('<img ', '<img ' . $lazySource . '="" ', $dataImage) . ' after</p>', false);
}
foreach ( $rows as $name => [$source, $native] ) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => $source),
    ))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $paragraph = $findBlock($result['blocks'] ?? array(), 'core/paragraph');
    if ( $native ) {
        $content = (string) ($paragraph['attrs']['content'] ?? '');
        if ( null === $paragraph
            || str_contains($markup, '<!-- wp:html')
            || ! str_contains($content, 'src="' . $dataSrc . '"')
            || ! str_contains($markup, 'src="' . $dataSrc . '"')
            || 'pass' !== ((new BlockValidityValidator())->validateBlocks($result['blocks'] ?? array())['status'] ?? '') ) {
            $failures[] = $name . ' preserves a valid RichText image object and serialized src: ' . $markup;
        }
        if ( 'nested styled marks' === $name
            && ( ! str_contains($content, 'color:red') || ! str_contains($content, 'font-weight:bold') ) ) {
            $failures[] = $name . ' preserves the inline marks: ' . $markup;
        }
    } elseif ( null === $findBlock($result['blocks'] ?? array(), 'core/html') || null !== $paragraph ) {
        $failures[] = $name . ' keeps the existing HTML fallback: ' . $markup;
    }
}

// 6. A mark that lays out its own box around a paragraph's image (here a
// floated, half-width frame) is a styled container, not passive formatting.
// Unwrapping the paragraph straight to the image dropped the frame, so the
// image lost its float and width and the text no longer wrapped beside it.
$floated = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><meta charset="utf-8"><title>Floated frame</title></head><body><article class="post">'
    . '<p><span class="frame"><span style="display: block !important;"><img src="/media/photo.png" class="photo" alt=""></span></span></p>'
    . '<div><h2>Heading beside the picture</h2></div>'
    . '<p>Copy that wraps beside the floated picture.</p>'
    . '</article></body></html>',
    array( 'static_css' => '.post { width: 600px; }'
        . ' .frame { display: block; max-width: 100%; margin-bottom: 24px; text-align: center; }'
        . ' .photo { width: 100%; max-width: 100%; }'
        . ' @media (min-width: 1024px) { .frame { float: left; margin-right: 24px; max-width: 50%; } }' )
)->toArray();
$floatedMarkup = (string) ($floated['serialized_blocks'] ?? '');
$findFrame = static function (array $blocks) use (&$findFrame): ?array {
    foreach ( $blocks as $block ) {
        if ( 'core/group' === ($block['blockName'] ?? '') && in_array('frame', explode(' ', (string) ($block['attrs']['className'] ?? '')), true) ) {
            return $block;
        }
        $nested = $findFrame($block['innerBlocks'] ?? array());
        if ( null !== $nested ) {
            return $nested;
        }
    }
    return null;
};
$frame = $findFrame($floated['blocks'] ?? array());
if ( null === $frame || null === $findBlock($frame['innerBlocks'] ?? array(), 'core/image') ) {
    $failures[] = 'a floated frame around a paragraph image stays a box holding the core/image: ' . $floatedMarkup;
}
$floatedCss = '';
foreach ( $floated['assets'] ?? array() as $asset ) {
    if ( 'css' === ($asset['kind'] ?? '') && is_string($asset['content'] ?? null) ) {
        $floatedCss .= $asset['content'];
    }
}
if ( 1 !== preg_match('/@media \(min-width: 1024px\)\s*\{\.frame\b[^{]*\{[^}]*float:left/', $floatedCss) ) {
    $failures[] = 'the frame float rule targets the frame class: ' . $floatedCss;
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}

echo "Inline image paragraph rich text passed.\n";
