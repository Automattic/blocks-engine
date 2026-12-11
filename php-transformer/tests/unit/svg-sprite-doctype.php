<?php

declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><title>Sprite</title></head><body><main><h1>Post</h1><p>Body text.</p>'
    . '<div class="post-footer"><span class="byline post-comment-link container"><a class="comment-link" href="/post.html#comments">'
    . '<svg class="svg-icon-24 touch-icon"><use xlink:href="/icons/sprite.svg#ic_comment" xmlns:xlink="http://www.w3.org/1999/xlink"></use></svg>'
    . '<span class="num_comments">Post a Comment</span></a></span></div></main></body></html>';
$geometry = 'M21.99 4c0-1.1-.89-2-1.99-2H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h14l4 4-.01-18z';
$sprite = '<svg xmlns="http://www.w3.org/2000/svg"><symbol viewBox="0 0 24 24" id="ic_comment"><path d="' . $geometry . '"/></symbol></svg>';
foreach ( array(
    'SVG 1.1 public identifier' => array('<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">', true),
    'internal entity subset' => array('<!DOCTYPE svg [<!ENTITY label "Artwork">]>', false),
) as $case => [$doctype, $accepted] ) {
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        'index.html' => $html,
        'icons/sprite.svg' => '<?xml version="1.0" encoding="utf-8"?>' . $doctype . $sprite,
    )))->toArray();
    $blocks = $result['serialized_blocks'];
    // The compiler may materialize the icon as a self-contained SVG image.
    $inlined = str_contains($blocks, $geometry);
    foreach ( $result['assets'] as $asset ) {
        if ( 'inline-svg' === ($asset['source'] ?? '') && str_contains($blocks, $asset['path']) ) {
            $inlined = $inlined || (str_contains($asset['content'], '<symbol ') && str_contains($asset['content'], $geometry));
        }
    }
    if ( $accepted && (str_contains($blocks, '<!-- wp:html') || ! $inlined) ) {
        throw new RuntimeException($case . ': expected inlined symbol artwork without Custom HTML.');
    }
    if ( ! $accepted && ($inlined || ! in_array('unsafe_svg_asset', array_column($result['diagnostics'], 'code'), true)) ) {
        throw new RuntimeException($case . ': expected the sprite to be diagnosed and not inlined.');
    }
}

echo "SVG sprite DOCTYPE policy passed.\n";
