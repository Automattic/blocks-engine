<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// `img + img` and `img + p` must follow the figure the first image became, and
// must not start to match a figure the source already had.
$css = '.truck img+img{position:absolute;inset:0}.truck img~p{margin-top:40px}';
$image = '<img src="one.png" width="60" height="20" alt="One">';
$result = (new HtmlTransformer())->transform(
    "<style>{$css}</style><main><h1>Truck</h1><div class=\"truck\">{$image}{$image}</div><div class=\"truck\"><figure>{$image}</figure><p>Own figure</p></div><div class=\"truck\">{$image}<p>Under</p></div></main>"
)->toArray();
$styles = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));

$figure = ':is(img,:where(.blocks-engine-synthetic-image-figure))';
$failures = array();
if ( 1 !== preg_match('/\.truck ' . preg_quote($figure, '/') . '\+[^{,]*\.wp-block-image\)?\{position:absolute;inset:0\}/', $styles) ) {
    $failures[] = 'A photo laid over another keeps its rule';
}
if ( 1 !== preg_match('/\.truck ' . preg_quote($figure, '/') . '~[^{,]+\{margin-top:40px\}/', $styles) ) {
    $failures[] = 'Text after a photo keeps its rule';
}
preg_match_all('/<figure class="([^"]*)"/', (string) $result['serialized_blocks'], $figures);
$generated = array_map(static fn (string $classes): bool => str_contains($classes, 'blocks-engine-synthetic-image-figure'), $figures[1]);
if ( array( true, true, false, true ) !== $generated ) {
    $failures[] = 'Only a generated figure carries the class: ' . json_encode($figures[1]);
}
// A percentage follows its rule to the figure once, whatever names the photo.
foreach ( array( '.solo img', '.solo p+img', '.solo img:last-child' ) as $selector ) {
    $solo = (new HtmlTransformer())->transform("<style>.solo{position:relative}{$selector}{position:absolute;inset:0;width:50%}</style><main><div class=\"solo\"><p>Text</p>{$image}</div></main>")->toArray();
    if ( ! str_contains((string) $solo['serialized_blocks'], '"width":"100%"') ) {
        $failures[] = "The photo fills the figure {$selector} sized";
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n" . $styles . "\n");
    exit(1);
}
echo "Sibling image selectors passed\n";
