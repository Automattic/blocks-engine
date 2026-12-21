<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A rounded box paints its background photo round. The materialized
// background is an absolute child, which the host's radius does not clip, so
// the paint must take the host's radius and clip its image to it (#8861).
$source = '<style>.avatar-frame{width:200px;max-width:100%}.avatar{width:100%;padding-bottom:100%;background-size:cover;background-position:center}.round{border-radius:50%}</style><main><ul class="people"><li class="person"><div class="avatar-frame"><div class="avatar round" style="background-image:url(face.jpg)"></div></div><p>Name</p></li></ul></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();
$markup = (string) ($result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
if (!preg_match('/<div\b[^>]*class="[^"]*\bround\b[^"]*blocks-engine-background-image-host[^"]*"[^>]*>(?:\s|<!--.*?-->)*<figure\b[^>]*class="[^"]*blocks-engine-background-image\b/', $markup)) {
    throw new RuntimeException('The rounded host must own its synthetic background paint.');
}
$rule = ':root .blocks-engine-background-image-host>.blocks-engine-background-image{position:absolute;inset:0;margin:0;border-radius:inherit;overflow:hidden}';
if (!str_contains($css, $rule)) {
    throw new RuntimeException('The background paint must take its host\'s radius and clip to it: ' . $rule);
}
if (!str_contains($css, '.round{border-radius:50%}')) {
    throw new RuntimeException('The host keeps its authored radius.');
}
if (in_array('--browser', $argv, true)) {
    echo json_encode(array('source' => $source, 'native' => '<style>' . $css . '</style>' . $markup));
} else {
    echo "Rounded background image host contract passed.\n";
}
