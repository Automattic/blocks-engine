<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A builder menu writes each item's box inline and sets the label's type on an
// element inside the link, in rules scoped with `:where()`.
$html = '<style>'
    . ':where([data-device="desktop"]) .menu-item .menu-label{font:32px/1.4 Georgia,serif;color:#0e5cc0;display:inline-block}'
    . '.menu-list{list-style:none}.menu-item{display:inline-block}.menu-item ul{display:none}'
    . '</style><body data-device="desktop"><header><nav aria-label="Site"><ul class="menu-list">'
    . '<li class="menu-item" style="position:relative;height:30px"><a href="/"><div><p class="menu-label" style="line-height:30px">Home</p></div></a></li>'
    . '<li class="menu-item" style="position:relative;height:30px"><a href="/courses"><div><p class="menu-label" style="line-height:30px">Courses</p></div></a><ul><li class="menu-item"><a href="/a">Career</a></li><li class="menu-item"><a href="/b">Personal</a></li></ul></li>'
    . '</ul></nav></header></body>';
$result = (new HtmlTransformer())->transform($html, array())->toArray();
$css = implode("\n", array_column($result['assets'], 'content'));

$failures = array();
if (1 !== preg_match('/<!-- wp:navigation-submenu (\{.*?\}) -->/', $result['serialized_blocks'], $submenu)) {
    $failures[] = 'the item with a list imports as a submenu';
}
$classes = json_decode($submenu[1] ?? '{}', true)['className'] ?? '';
if (str_contains($classes, 'be-inline-geometry-')) {
    $failures[] = 'the item\'s inline box stays off the class Core repeats on the dropdown list: ' . $classes;
}
if (1 !== preg_match('/blocks-engine-navigation-item-[\w-]+/', $classes, $marker)
    || !str_contains($css, '.wp-block-navigation-item.' . $marker[0] . '{position:relative!important;height:30px!important}')) {
    $failures[] = 'the item keeps its inline box: ' . $classes;
}
if (1 === preg_match('/\.wp-block-navigation\.blocks-engine-navigation-instance-[\w-]+ \.wp-block-navigation-item__content\{[^}]*font\b/', $css, $rule)) {
    $failures[] = 'the label\'s type stays on the label, not on the link around it: ' . $rule[0];
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "navigation submenu item inline box: ok\n";
