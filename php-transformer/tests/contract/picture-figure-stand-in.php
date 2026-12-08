<?php
declare(strict_types=1);

require dirname(__DIR__) . '/unit/image-selection-renderer-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// core/image saves no <picture>, so its <figure> is the box that stands in for
// a bare source picture. That figure carries the picture's classes, so the
// author rules projected from them match saved markup: a full-bleed hero
// picture stays absolutely positioned behind the hero's content (#8022).
$pixel = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="1672" height="941"><rect width="1672" height="941" fill="#36c"/></svg>');
$source = '<!doctype html><html><head><style>body{margin:0}h1{margin:0}'
    . '.hero{position:relative;isolation:isolate;min-height:500px;padding:116px 0 99px;display:grid}'
    . '.scene,.scene img{width:100%;height:100%;position:absolute;inset:0}'
    . '.scene{z-index:-2}'
    . '.scene img{object-fit:cover}'
    . '</style></head><body><section class="hero">'
    . '<picture class="scene"><source media="(max-width: 650px)" srcset="' . $pixel . '"><img src="' . $pixel . '" width="1672" height="941" alt=""></picture>'
    . '<div><h1>Your business</h1></div></section></body></html>';

$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
$css = array();
$editorCss = array();
foreach ( $result['assets'] ?? array() as $asset ) {
    if ( is_array($asset) && 'css' === ($asset['kind'] ?? null) ) {
        if ( 'editor' === ($asset['stylesheet_target'] ?? null) ) {
            $editorCss[] = (string) ($asset['content'] ?? '');
        } else {
            $css[] = (string) ($asset['content'] ?? '');
        }
    }
}
$css = implode("\n", $css);
$editorCss = implode("\n", $editorCss);

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$assert(1 === preg_match('~<!-- wp:image (\{.*?\}) -->(.*?)<!-- /wp:image -->~s', $markup, $block), 'The picture lowers to core/image: ' . $markup);
$attrs = json_decode($block[1] ?? '{}', true);
$assert(1 === preg_match('/<figure class="wp-block-image[^"]*\bscene\b/', $markup), 'The figure standing in for the picture carries its class: ' . $markup);
$selection = $attrs['metadata']['blocksEngineImageSelection'] ?? array();
$assert(array() === ($selection['picture'] ?? null) && 1 === count($selection['sources'] ?? array()), 'The restored picture keeps its sources but not the identity its figure carries: ' . json_encode($selection));

// The front end restores the picture's source selection inside the figure.
$rendered = (string) preg_replace('~^<body>|</body>$~', '', trim((string) ($GLOBALS['imageSelectionRenderer'])($block[2] ?? '', array( 'attrs' => $attrs ))));
$assert(str_contains($rendered, '<picture><source'), 'The renderer restores the picture selection: ' . $rendered);
$frontEnd = str_replace($block[2] ?? '', $rendered, $markup);

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ( '' !== $chrome ) {
    $directory = sys_get_temp_dir() . '/picture-figure-stand-in-' . bin2hex(random_bytes(6));
    mkdir($directory, 0777, true);
    $written = array();
    $probe = '<script>addEventListener("load",()=>{const r=e=>{const b=e.getBoundingClientRect();return [b.left,b.top,b.width,b.height].map(Math.round)};const h=document.querySelector("h1"),i=document.querySelector("img");'
        . 'document.body.dataset.boxes=JSON.stringify({hero:r(document.querySelector("section")),img:r(i),h1:r(h),front:document.elementFromPoint(r(h)[0]+5,r(h)[1]+5)===h})});</script>';
    // A subset of core's block library rules the image block relies on.
    $core = '.wp-block-image{margin:0 0 1em}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
    $page = static fn (string $styles, string $body): string => '<!doctype html><html><head><style>body{margin:0}h1{margin:0}' . $core . $styles . '</style></head><body>' . $body . '</body></html>';
    $render = static function (string $name, string $html) use ($chrome, $directory, $probe, &$written): array {
        $file = $written[] = $directory . '/' . $name . '.html';
        file_put_contents($file, str_replace('</body>', $probe . '</body>', $html));
        $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=1440,1000 --virtual-time-budget=1000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        preg_match('/data-boxes="([^"]+)"/', (string) $output, $match);
        $boxes = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        return is_array($boxes) ? $boxes : array();
    };
    try {
        $expected = $render('source', $source);
        $assert(array() !== $expected && $expected['img'] === $expected['hero'], 'The source picture covers the hero: ' . json_encode($expected));
        foreach ( array(
            'saved markup' => $page($css, $markup),
            'front end' => $page($css, $frontEnd),
            'editor' => $page($css . $editorCss, '<div class="editor-styles-wrapper">' . $markup . '</div>'),
        ) as $context => $html ) {
            $boxes = $render(str_replace(' ', '-', $context), $html);
            $assert($boxes === $expected, $context . ': the image covers the hero behind its content like the source: ' . json_encode(array( 'source' => $expected, 'output' => $boxes )));
        }
    } finally {
        foreach ( $written as $path ) {
            @unlink($path);
        }
        @rmdir($directory);
    }
}

if ( $failures > 0 ) exit(1);
fwrite(STDOUT, "Picture figure stand-in passed.\n");
