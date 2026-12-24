<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An empty box that paints one cover image and otherwise only carries
// class-owned box rules (size, ratio padding, centring, rounding) is the image.
// It lowers to one core/image whose figure keeps the source classes, rather
// than a group wrapping a synthetic figure: the group adds a block level, and
// its clipping radius never reached the absolutely positioned image.
// The frame pads its portrait, so it is a box of its own and keeps its group
// (an unpadded frame folds into the figure: background-figure-frame-fold.php).
$source = '<!doctype html><html><head><style>'
    . '.people{display:flex;flex-wrap:wrap;margin:0;padding:0;list-style:none}'
    . '.person{width:33%;text-align:center}'
    . '.frame{width:200px;max-width:100%;margin-bottom:20px;padding:4px}'
    . '.center{margin-left:auto;margin-right:auto}'
    . '.portrait{width:100%;max-width:100%;padding-bottom:100%;background-size:cover;background-position:center;border-radius:50%}'
    . '</style></head><body><ul class="people">'
    . '<li class="person"><div class="frame center"><div class="portrait center" style="background-image:url(a.png)"></div></div><p>Name one</p></li>'
    . '<li class="person"><div class="frame center"><div class="portrait center" style="background-image:url(b.png)"></div></div><p>Name two</p></li>'
    . '</ul></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

$fail = static function (string $message) use ($markup): never {
    throw new RuntimeException($message . "\n" . $markup);
};
if (2 !== preg_match_all('/<!-- wp:image \{[^}]*"className":"portrait center [^"]*blocks-engine-background-image-figure-host blocks-engine-background-image-figure-host-cover\b/', $markup)) {
    $fail('Each portrait must be one core/image whose figure keeps the source classes.');
}
if (str_contains($markup, 'blocks-engine-background-image-host') || str_contains($markup, 'class="wp-block-group portrait')) {
    $fail('The portrait must not remain a group around a synthetic image figure.');
}
if (!preg_match('/<div class="wp-block-group frame center">(?:\s|<!--[^>]*-->)*<figure class="wp-block-image portrait center[^"]*"><img src="a\.png" alt="" style="object-fit:cover"\/><\/figure>/', $markup)) {
    $fail('The frame must hold the image figure directly.');
}
foreach (array(
    '.portrait{width:100%;max-width:100%;padding-bottom:100%;',
    'border-radius:50%',
    ':where(.blocks-engine-background-image-figure-host){position:relative}',
    ':root .blocks-engine-background-image-figure-host>img,:root .blocks-engine-background-image-figure-host>a{position:absolute;inset:0;display:block;width:100%;height:100%;max-width:none;margin:0;border-radius:inherit}',
    ':root .blocks-engine-background-image-figure-host-cover img{object-fit:cover}',
) as $rule) {
    if (!str_contains($css, $rule)) {
        $fail('Missing figure host rule: ' . $rule);
    }
}
if (!preg_match('/:root \.(be-inline-geometry-[a-f0-9]+)\{background-image:none !important\}/', $css, $carrier)
    || 2 !== preg_match_all('/<figure class="wp-block-image portrait center [^"]*\b' . $carrier[1] . '\b/', $markup)) {
    $fail('The figure must suppress the source background layer it materializes.');
}
echo "Background image figure host fold contract passed.\n";
