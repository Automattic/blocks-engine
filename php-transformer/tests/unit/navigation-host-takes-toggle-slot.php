<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// An unwired glyph toggle is superseded by native navigation. The host,
// not Core's child opener, must occupy its grid cell and margin box.
$html = <<<'HTML'
<style>body{margin:0}.bar{display:grid;grid-template:151px / 320px}.brand{grid-area:1/1/2/2;align-self:start;margin:50px 0 0 20px}
.bar button{display:none;border:0;background:none;font-size:27px;width:50px;height:50px}
.bar nav{display:flex;gap:22px}
@media(max-width:1000px){.bar button{display:block;grid-area:1/1/2/2;justify-self:start;align-self:start;margin:61px 0 0 257px;position:relative}.bar nav{display:none}.bar nav.open{display:flex}}</style>
<header><div class="bar"><a class="brand" href="#home">Brand</a><button>☰</button><nav><a href="#home">Home</a><a href="#about">About</a><a href="#work">Work</a></nav></div></header><main><section id="home"><h1>Hello</h1></section></main>
HTML;
$result = (new HtmlTransformer())->transform($html, array())->toArray();
$css = '';
foreach ($result['assets'] ?? array() as $asset) {
    if ('css' === ($asset['kind'] ?? '')) {
        $css .= ($asset['content'] ?? '') . "\n";
    }
}
$failures = array();
$markup = (string) ($result['serialized_blocks'] ?? '');
if (!str_contains($markup, '"overlayMenu":"mobile"')
    || !preg_match('/blocks-engine-native-navigation-toggle-[a-f0-9]+/', $markup, $marker)) {
    $failures[] = 'The glyph toggle must be replaced by native mobile navigation.';
}
$host = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation.' . ($marker[0] ?? 'missing');
$hostBody = '';
if (preg_match('/@media\s*\(max-width:1000px\)\s*\{\s*' . preg_quote($host, '/') . '\{([^{}]*)\}/', $css, $match)) {
    $hostBody = $match[1];
} else {
    $failures[] = 'The native host rule must be inside the source max-width:1000px collapse query.';
}
foreach (array('grid-area' => '1/1/2/2', 'justify-self' => 'start', 'align-self' => 'start', 'margin' => '61px 0 0 257px') as $property => $value) {
    if (!str_contains($hostBody, $property . ':' . $value . '!important')) {
        $failures[] = "The native host must carry $property:$value at the collapsed viewport.";
    }
}
preg_match_all('/[^{}]*\.wp-block-navigation__responsive-container-open\s*\{([^{}]*)\}/', $css, $openRules);
if (array() === $openRules[1]) {
    $failures[] = 'The native open button must have generated presentation rules.';
}
foreach ($openRules[1] as $body) {
    if (preg_match('/(?:^|;)\s*(?:grid-area|justify-self|align-self)\s*:|(?:^|;)\s*margin(?:-[a-z]+)?\s*:[^;]*61px/', $body)) {
        $failures[] = 'The source grid slot and margins must not be applied to Core\'s open button.';
    }
}
// A toggle floated to the right of its header row (Bootstrap's
// `.navbar-toggle{float:right}`) keeps that edge: the host takes the float.
$floatedHtml = <<<'HTML'
<style>body{margin:0}.container{padding:0 15px}.logo{float:left;width:75%}.col{float:right;width:100%;position:relative}
.toggle{position:relative;float:right;padding:9px 10px;background:transparent;border:1px solid #ccc}
.bar{display:block;width:22px;height:2px;background:#333;margin:4px 0}.collapse{display:none}
@media (min-width:768px){.toggle{display:none}.collapse{display:block}}</style>
<header><div class="container"><div class="logo"><a href="/"><img src="logo.png" alt="Example Shop" width="200" height="80"></a></div>
<div class="col"><nav class="navbar"><div class="navbar-header"><button type="button" class="toggle" data-toggle="collapse" data-target=".menu"><span class="bar"></span><span class="bar"></span><span class="bar"></span></button></div>
<div class="menu collapse"><ul class="nav"><li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/contact/">Contact</a></li></ul></div></nav></div></div></header><main><h1>Welcome</h1></main>
HTML;
$floated = (new HtmlTransformer())->transform($floatedHtml, array())->toArray();
$floatedCss = '';
foreach ($floated['assets'] ?? array() as $asset) {
    if ('css' === ($asset['kind'] ?? '')) {
        $floatedCss .= ($asset['content'] ?? '') . "\n";
    }
}
if (!preg_match('/blocks-engine-native-navigation-toggle-[a-f0-9]+/', (string) ($floated['serialized_blocks'] ?? ''), $floatedMarker)) {
    $failures[] = 'The floated toggle must be replaced by native navigation.';
}
$floatedHost = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation.' . ($floatedMarker[0] ?? 'missing');
if (!preg_match('/@media\s*\(max-width:767px\)\s*\{\s*' . preg_quote($floatedHost, '/') . '\{[^{}]*float:right!important/', $floatedCss)) {
    $failures[] = 'The native host must carry the toggle\'s float:right at the collapsed viewport.';
}
if (preg_match('/\.wp-block-navigation__responsive-container-open\s*\{[^{}]*float\s*:/', $floatedCss)) {
    $failures[] = 'The toggle\'s float must not be applied to Core\'s open button.';
}
foreach ($failures as $failure) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
if (array() !== $failures) {
    exit(1);
}
echo "navigation host takes toggle slot passed\n";
