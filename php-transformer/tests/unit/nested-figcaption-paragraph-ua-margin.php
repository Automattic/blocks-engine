<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// <figcaption> has no user-agent block margins. A caption nested in a wrapper
// inside its figure becomes a core/paragraph, which must not gain the <p> 1em
// margin on a side the author left unset.
$html = '<style>.cap{color:#333}</style><figure><div class="media"><button type="button">Zoom</button><img src="a.png" alt="A tower"></div>'
    . '<div class="text"><figcaption class="cap" style="padding-top:16px;margin-top:5px"><span>A tower</span></figcaption></div></figure>';
$result = (new HtmlTransformer())->transform($html, array())->toArray();
$markup = (string) $result['serialized_blocks'];
$css = stripslashes((string) json_encode($result['assets'] ?? array()));

if ( 1 !== preg_match('/<p class="cap blocks-engine-lowered-paragraph" style="([^"]*)"/', $markup, $caption) ) {
    throw new RuntimeException('The nested caption paragraph is marked as lowered from a margin-free source box.');
}
if ( ! str_contains($caption[1], 'margin-top:5px') || ! str_contains($caption[1], 'padding-top:16px') ) {
    throw new RuntimeException('The caption keeps its authored spacing.');
}
if ( ! str_contains($css, ':root :where(p.blocks-engine-lowered-paragraph){margin-block-start:0;margin-block-end:0}') ) {
    throw new RuntimeException('The lowered-paragraph reset ships with the nested caption.');
}
if ( 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? null) ) {
    throw new RuntimeException('The nested caption stays editor-valid.');
}
echo "Nested captions drop the paragraph UA margin.\n";
