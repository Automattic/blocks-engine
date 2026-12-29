<?php
declare(strict_types=1);

// WordPress's open dropdown takes the source panel's own box, read as the
// source shows it open, instead of Core's 200px frame at the item's left edge.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$list = '<ul class="sub"><li><a href="/six">Six</a></li><li><a href="/eight">Eight</a></li></ul>';
$wrapped = '<div class="sub"><ul><li><a href="/six">Six</a></li><li><a href="/eight">Eight</a></li></ul></div>';
$cases = array(
    'width and frame' => array('.sub{width:260px;padding:10px;border:2px solid #0a0;left:0}', $list, 'top:100%;right:auto;bottom:auto;left:0;margin:0;padding:10px;border:2px solid #0a0;width:260px;box-sizing:content-box;min-width:0!important;'),
    'right side' => array('.sub{right:0;margin-top:12px}', $list, 'top:100%;right:0;bottom:auto;left:auto;margin:0;margin-top:12px;padding:0;border:0;min-width:0!important;'),
    'spacing around the sized list' => array('.sub{left:0;padding:15px;box-shadow:0 2px 8px #000}.sub ul{width:250px}', $wrapped, 'left:0;margin:0;padding:15px;border:0;width:250px;box-sizing:content-box;min-width:0!important;box-shadow:0 2px 8px #000'),
    'slides in on hover' => array('.sub{left:0;transform:translateY(20px)}.dropdown:hover .sub{top:90%;transform:none}', $list, 'top:90%;right:auto;bottom:auto;left:0;margin:0;padding:0;border:0;min-width:0!important;transform:none'),
    'in flow' => array('.sub{position:static!important;width:260px}', $list, null),
);
$failures = 0;
foreach ($cases as $name => [$css, $panel, $expected]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>ul{list-style:none;margin:0;padding:0}.nav{display:flex}.dropdown{position:relative}.sub{display:none;position:absolute;top:100%}.dropdown:hover .sub{display:block}' . $css . '</style></head><body><header><nav><ul class="nav"><li><a href="/">One</a></li><li class="dropdown"><a href="/five">Five</a>' . $panel . '</li></ul></nav></header></body></html>')->toArray();
    $box = preg_match('/panel-box-[a-f0-9]+:is\([^{]*__submenu-container\{([^}]*)\}/', implode("\n", array_column($result['assets'], 'content')), $match) ? $match[1] : null;
    if (null === $expected ? null !== $box : ! str_contains((string) $box, $expected)) { ++$failures; fwrite(STDERR, "FAIL: $name: " . json_encode($box) . "\n"); }
}

// Core pads the label of an entry that has its own dropdown; the source's padding stays.
$nested = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.nav a{padding:6px 20px}.dropdown,.dropdown li{position:relative}.sub{display:none;position:absolute;left:0}li:hover>.sub{display:block}</style></head><body><header><nav><ul class="nav"><li><a href="/">One</a></li><li class="dropdown"><a href="/five">Five</a><ul class="sub"><li><a href="/six">Six</a><ul class="sub"><li><a href="/inner">Inner</a></li></ul></li></ul></li></ul></nav></header></body></html>')->toArray();
if (1 !== preg_match('/submenu-container>\.wp-block-navigation-item\.[\w-]+>\.wp-block-navigation-item__content\{padding:6px 20px\}/', implode("\n", array_column($nested['assets'], 'content')))) { ++$failures; fwrite(STDERR, "FAIL: a nested parent keeps its padding\n"); }

if ($failures) exit(1);
echo "Navigation dropdown panel box passed\n";
