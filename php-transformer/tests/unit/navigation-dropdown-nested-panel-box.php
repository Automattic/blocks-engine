<?php
declare(strict_types=1);

// A dropdown panel drawn by boxes nested around its list keeps their colour and
// padding, and the list's columns, on core's one submenu list.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};
$link = static fn (string $label): string => '<li><div class="line"><a class="entry" href="/' . strtolower($label) . '">' . $label . '</a></div></li>';
$css = static function (string $rules) use ($link): string {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.bar{position:relative}.bar ul{list-style:none;margin:0;padding:0}.menu{display:flex}.line{display:flex}.panel{display:none;position:absolute;left:0;right:0}.sheet{padding:10px 12px;background:#ffc}.fit{display:flex;width:100%}' . $rules . '.parent:hover .panel{display:block}</style></head><body><header><nav class="bar"><ul class="menu">'
        . $link('One') . '<li class="parent"><div class="line"><a class="entry" href="/two">Two</a></div><div class="panel"><div class="sheet"><div class="fit"><ul class="list">' . $link('Three') . $link('Four') . $link('Five') . '</ul></div></div></div></li></ul></nav></header></body></html>')->toArray();
    return implode("\n", array_column($result['assets'], 'content'));
};
$place = static fn (string $styles): string => 1 === preg_match('/([^{},]*panel-place-[a-f0-9]+>\.wp-block-navigation__submenu-container)\{([^}]*)\}/', $styles, $match) ? $match[0] : '';
$box = static fn (string $styles): string => 1 === preg_match('/panel-box-[a-f0-9]+:is\([^{]*__submenu-container\{([^}]*)\}/', $styles, $match) ? $match[1] : '';

$columns = $css('.list{--n:3;width:100%;column-count:var(--n);column-gap:calc(2px * 4)}');
$check(1 === preg_match('/submenu-background-[a-f0-9]+>\.wp-block-navigation__submenu-container\{background-color:#ffc\}/', $columns), 'the panel has the colour of the box that paints it');
$check(str_contains($box($columns), 'padding:10px 12px;'), "the entries keep the painted box's padding: " . $box($columns));
$check(str_contains($box($columns), 'display:block!important;column-count:3;column-gap:calc(2px * 4);'), 'the list keeps its columns: ' . $box($columns));
$check(str_contains($place($columns), '.wp-block-navigation-item.wp-block-navigation-item.'), 'the place outranks the reset for submenus that leave a clipping landmark');
$check(str_contains($box($css('.bar .fit{padding:0 3px 4px}')), 'padding:10px 15px 14px 15px;'), 'the padding of nested boxes adds up: ' . $box($css('.bar .fit{padding:0 3px 4px}')));
$check(str_contains($box($css('.bar .list{width:200px;padding:5px}')), 'padding:10px 12px;'), 'not into a list with a width of its own');
$check(!str_contains($box($css('')), 'column-'), 'a list without columns gets none');

if ($failures) exit(1);
echo "Navigation dropdown nested panel box passed\n";
