<?php
declare(strict_types=1);

// A dropdown whose panel is a positioned box around the painted list keeps
// that colour, and a panel stretched across the bar keeps its place (#10473).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$cases = array(
    'painted inner list' => array('.panel{left:0;right:0}.list{background:#c40}', 'left:0!important;border-width:0!important;'),
    'row of entries' => array('.panel{left:0;right:0}.list{background:#c40;display:flex}', 'left:0!important;flex-direction:row!important;border-width:0!important;'),
    'panel under its own item' => array('.dropdown{position:relative}.panel{left:0;right:0}.list{background:#c40}', null),
    'panel with its own width' => array('.panel{left:0;width:300px}.list{background:#c40}', null),
);
foreach ($cases as $name => [$css, $place]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.bar{background:#247;position:relative}.bar ul{list-style:none;margin:0;padding:0}.bar .nav{display:flex}.panel{display:none;position:absolute;top:100%}' . $css . '.dropdown:hover .panel{display:block}</style></head><body><header><nav class="bar"><ul class="nav"><li><a href="/">One</a></li><li class="dropdown"><a href="/five">Five</a><div class="panel"><ul class="list"><li><a href="/six">Six</a></li><li><a href="/eight">Eight</a></li></ul></div></li></ul></nav></header></body></html>')->toArray();
    $styles = implode("\n", array_column($result['assets'], 'content'));
    if (1 !== preg_match('/submenu-background-[a-f0-9]+>\.wp-block-navigation__submenu-container\{background-color:#c40\}/', $styles)) { ++$failures; fwrite(STDERR, "FAIL: $name: the panel keeps its list's colour\n"); }
    $found = 1 === preg_match('/panel-place-[a-f0-9]+>\.wp-block-navigation__submenu-container\{top:100%!important;(?:right:0!important;)?([^}]*)min-width/', $styles, $match) ? $match[1] : null;
    if ($found !== $place) { ++$failures; fwrite(STDERR, "FAIL: $name: panel place " . json_encode($found) . "\n"); }
}
if ($failures) exit(1);
echo "Navigation dropdown panel inner list passed\n";
