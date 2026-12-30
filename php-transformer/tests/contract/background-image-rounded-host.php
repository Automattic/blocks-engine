<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A rounded box paints its background photo round (#8861). The box lowers to
// a core/image whose figure is the box (#8876), and the frame around it folds
// into that figure too: the box's radius is restated on the figure, and the
// image inherits it, so the photo stays clipped round.
$source = '<style>.avatar-frame{width:200px;max-width:100%}.avatar{width:100%;padding-bottom:100%;background-size:cover;background-position:center}.round{border-radius:50%}</style><main><ul class="people"><li class="person"><div class="avatar-frame"><div class="avatar round" style="background-image:url(face.jpg)"></div></div><p>Name</p></li></ul></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();
$markup = (string) ($result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
if (!preg_match('/<figure class="wp-block-image avatar-frame [^"]*\bblocks-engine-background-image-figure-host\b[^"]*\b(be-inline-geometry-[a-f0-9]+)\b[^"]*"><img\b/', $markup) || !preg_match('/\.be-inline-geometry-[a-f0-9]+\{aspect-ratio:100 \/ 100;border-radius:50%\}/', $css)) {
    throw new RuntimeException('The rounded box must be the image figure, carrying its radius.');
}
$rule = ':root .blocks-engine-background-image-figure-host>img,:root .blocks-engine-background-image-figure-host>a{position:absolute;inset:0;display:block;width:100%;height:100%;max-width:none;margin:0;border-radius:inherit}';
if (!str_contains($css, $rule)) {
    throw new RuntimeException('The image must take its figure\'s radius: ' . $rule);
}
if (in_array('--browser', $argv, true)) {
    echo json_encode(array('source' => $source, 'native' => '<style>' . $css . '</style>' . $markup));
} else {
    echo "Rounded background image host contract passed.\n";
}
