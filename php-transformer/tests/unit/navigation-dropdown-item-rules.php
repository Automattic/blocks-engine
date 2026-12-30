<?php
declare(strict_types=1);

// A rule that names the source's dropdown on its way to an entry
// (`.sub li{...}`) reaches the entries of WordPress's dropdown, which has none
// of the source's classes.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$sub = '<ul class="sub"><li><a href="/six">Six</a></li><li><a href="/eight">Eight</a></li></ul>';
$mega = str_replace('class="sub"', 'class="mega"', $sub);
$list = ':where\(\.wp-block-navigation__submenu-container\)(?::not\([^)]*\))*';
$item = '\.wp-block-navigation-item';
$cases = array(
    'descendant' => array('.sub li{border-bottom:1px solid #fff}', $sub, "/$list $item:not/"),
    'child' => array('.sub>li{border-bottom:1px solid #fff}', $sub, "/$list>$item:not/"),
    'panel around the list' => array('.panel>ul>li{border-bottom:1px solid #fff}', '<div class="panel">' . str_replace(' class="sub"', '', $sub) . '</div>', "/$list>$item:not/"),
    'state of the owner' => array('.dropdown:hover .sub li{border-bottom:1px solid #fff}', $sub, "/\.dropdown:hover $list $item:not/"),
    'second kind of dropdown' => array('.sub li{border-bottom:1px solid #fff}', $sub . '</li><li class="dropdown"><a href="/seven">Seven</a>' . $mega, "/\.sub $item:not/"),
);
$failures = 0;
foreach ($cases as $name => [$css, $panel, $expected]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.nav{display:flex;list-style:none}.dropdown{position:relative}.dropdown>:not(a){display:none;position:absolute}.dropdown:hover>:not(a){display:block}' . $css . '</style></head><body><header><nav><ul class="nav"><li><a href="/">One</a></li><li class="dropdown"><a href="/five">Five</a>' . $panel . '</li></ul></nav></header></body></html>')->toArray();
    $rules = preg_grep('/border-bottom:1px solid/', explode("\n", implode("\n", array_column($result['assets'], 'content')))) ?: array();
    if (1 !== preg_match($expected, implode("\n", $rules))) { ++$failures; fwrite(STDERR, "FAIL: $name: " . implode("\n", $rules) . "\n"); }
}
if ($failures) exit(1);
echo "Navigation dropdown item rules passed\n";
