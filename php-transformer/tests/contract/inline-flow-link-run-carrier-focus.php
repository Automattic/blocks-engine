<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A breadcrumb-style run of links and text in a block-flow container becomes
// one synthetic paragraph inside the container's group. A boxless
// (display:contents) carrier cannot take focus, so clicking its text selects
// the parent group in the editor and typed text never reaches the post. In
// plain inline flow the links own no layout slot, so the carrier keeps a
// focusable inline box; links that are flex or grid items, or that change
// their own display, keep the transparent carrier.
$crumbs = '<nav class="crumbs"><a href="/">Home</a> / <a href="/news/">News</a></nav><h1>Story</h1><p>Body text.</p>';
$cases = array(
    'block flow' => array('', true),
    'block flow with typography' => array('.crumbs{font-size:13px;color:#555;margin-bottom:30px}', true),
    'flex container' => array('.crumbs{display:flex;gap:8px}', false),
    'grid at one viewport' => array('@media (max-width:600px){.crumbs{display:grid}}', false),
    'block links' => array('.crumbs a{display:block}', false),
    'floated links' => array('.crumbs a{float:left}', false),
);
foreach ($cases as $name => [$css, $expected]) {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $crumbs . '</main></body></html>';
    $blocks = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    if (1 !== preg_match('/<p class="([^"]*)"><a href="\/">Home<\/a>\s*\/\s*<a href="\/news\/">News<\/a><\/p>/', $blocks, $match)) {
        throw new RuntimeException($name . ': the link run is not carried by one paragraph: ' . $blocks);
    }
    $classes = preg_split('/\s+/', $match[1]);
    if (!in_array('blocks-engine-synthetic-paragraph', $classes, true)) {
        throw new RuntimeException($name . ': the link run carrier is not a synthetic paragraph: ' . $match[1]);
    }
    if ($expected !== in_array('blocks-engine-inline-anchor-carrier', $classes, true)) {
        throw new RuntimeException($name . ': ' . ($expected ? 'the carrier lost its focusable inline box' : 'layout-owning links lost their transparent carrier') . ' (' . $match[1] . ')');
    }
}
echo 'Inline-flow link run carrier focus passed: ' . count($cases) . " cases\n";
