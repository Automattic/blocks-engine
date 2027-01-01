<?php
declare(strict_types=1);

// The theme puts a <picture> between an image and its figure when devices load
// files of their own. What the figure leaves to its image still has to arrive.
//
// `--fixture` prints each case as the theme renders it, {case: {plain: html,
// offered: html}}, for replayed-picture-image-presentation-browser.mjs, which
// compares the two images.

require __DIR__ . '/image-selection-renderer-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$file = static fn (string $top, string $bottom): string => 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="300" height="600"><rect width="300" height="300" fill="' . $top . '"/><rect y="300" width="300" height="300" fill="' . $bottom . '"/></svg>');
$cake = $file('red', 'blue');
$crop = 'object-fit:cover;object-position:0% 0%';
$cases = array(
    // A custom host's position travels on the figure.
    'host with a focus' => array( '<style>.hero{width:600px;height:300px}photo-box{display:block;width:100%;height:100%}</style>', '<div class="hero"><photo-box data-image-info="{}">', 'style="width:100%;height:100%;' . $crop . '"', '</photo-box></div>' ),
    'linked host with a focus' => array( '<style>.hero{width:600px;height:300px}photo-box{display:block;width:100%;height:100%}</style>', '<div class="hero"><a href="/cake"><photo-box data-image-info="{}">', 'style="width:600px;height:300px;' . $crop . '"', '</photo-box></a></div>' ),
    // A class rule moves to the figure, and the image inherits it.
    'class rule' => array( '<style>.photo{width:300px;height:100px;object-fit:cover;object-position:10% 20%;border-radius:12px}</style>', '<div>', 'class="photo"', '</div>' ),
    'linked class rule' => array( '<style>.photo{width:300px;height:100px;object-fit:cover;object-position:10% 20%;border-radius:12px}</style>', '<div><a href="/cake">', 'class="photo"', '</a></div>' ),
    'size per width' => array( '<style>.photo{width:300px;height:100px;object-fit:cover}@media(min-width:600px){.photo{width:240px;height:180px;object-position:0 100%}}</style>', '<div>', 'class="photo"', '</div>' ),
    // A figure without a box leaves placement and paint to its image.
    'boxless figure, paint' => array( '<style>.icon{width:60px;height:60px;opacity:.4;filter:blur(1px);clip-path:circle(40%)}</style>', '<div><span>', 'class="icon"', '</span></div>' ),
    'boxless figure, placed' => array( '<style>.stack{position:relative;width:200px;height:200px}.icon{position:absolute;top:20px;left:30px;width:60px;height:60px;z-index:2}</style>', '<div class="stack"><span>', 'class="icon"', '</span></div>' ),
    'on the text line' => array( '<style>.icon{width:20px;height:20px;vertical-align:middle}</style>', '<p>', 'class="icon"', '</p>' ),
    'in a shrink-to-fit frame' => array( '<style>.row{text-align:center}.frame{display:inline-block;vertical-align:top;border:3px solid}.frame img{width:100%}</style>', '<div class="row"><div class="frame">', '', '</div></div>' ),
    'no styles' => array( '', '<div>', '', '</div>' ),
    'background image' => array( '<style>.card{width:400px;height:200px}</style>', '<div class="card">', 'style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:0% 100%"', '<h2>Cake</h2></div>' ),
);

$rendered = array();
foreach ( $cases as $name => [$style, $before, $attributes, $after] ) {
    $image = '<img alt="Cake" src="' . $cake . '" ' . $attributes . '>';
    $offered = '<picture data-blocks-engine-capture-device-sources="" style="display:contents"><source media="(max-width:320px)" srcset="' . $file('lime', 'black') . '">' . $image . '</picture>';
    foreach ( array( 'plain' => $image, 'offered' => $offered ) as $variant => $markup ) {
        $result = (new HtmlTransformer())->transform('<!doctype html><html><head><title>Bakery</title>' . $style . '</head><body><main><h1>Bakery</h1>' . $before . $markup . $after . '</main></body></html>')->toArray();
        $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
        $blocks = preg_replace_callback(
            '~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s',
            static fn (array $block): string => preg_replace('~</?body>~', '', ($GLOBALS['imageSelectionRenderer'])($block[2], array( 'attrs' => json_decode($block[1], true) ))),
            $result['serialized_blocks']
        );
        $rendered[$name][$variant] = '<!doctype html><style>.wp-block-image{margin:0 0 1em}.wp-block-image>a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}' . $css . '</style>' . $blocks;
    }
}
if ( '--fixture' === ($argv[1] ?? '') ) {
    echo json_encode($rendered, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return;
}
foreach ( $rendered as $name => $variants ) {
    if ( ! str_contains($variants['offered'], '<picture style="display:contents">') ) throw new RuntimeException($name . ': the theme did not put the picture back.');
    if ( 1 !== preg_match('~:where\(\.blocks-engine-image picture\[[^]]*\]\)\{[^}]*object-position:inherit~', $variants['offered']) ) throw new RuntimeException($name . ': the picture does not hand the figure\'s crop to its image.');
    if ( str_contains($variants['plain'], 'picture') ) throw new RuntimeException($name . ': a plain image gets rules for a picture.');
}
// An authored picture keeps the image's look on the image, so its page pays for no such rule.
$authored = (new HtmlTransformer())->transform('<!doctype html><html><head><title>Bakery</title><style>.photo{object-fit:cover}</style></head><body><main><picture><source media="(max-width:320px)" srcset="/cake-phone.png"><img class="photo" alt="Cake" src="/cake.png"></picture></main></body></html>')->toArray();
if ( ! str_contains($authored['serialized_blocks'], '"sources":[{') || str_contains((string) json_encode($authored['assets']), 'picture[style') ) throw new RuntimeException('An authored picture gets the rules of an added one.');
echo "Replayed picture: the figure's presentation reaches the image in it.\n";
