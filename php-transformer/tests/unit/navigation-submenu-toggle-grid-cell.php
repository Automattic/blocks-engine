<?php
declare(strict_types=1);

// A submenu arrow in a cell of its item's grid row stays in that cell, in the
// source's drawing and size, instead of dropping below the label.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\StyleResolverFixture;

$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};
$css = static function (string $rules): string {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>nav{--cols:50px 1fr 50px}.menu,.sub{list-style:none;margin:0;padding:0}.item{display:block;font-size:10px}.row{display:grid;height:56px}.parent>.row{grid-template-columns:var(--cols);grid-template-areas:"arrow label ."}.name{grid-area:label}.toggle{grid-area:arrow;display:flex;flex-direction:column;justify-content:center;align-items:flex-end;padding:0;border:0}.arrow{width:1em;min-width:12px;margin:0 20px}.arrow svg{fill:#123}.sub{display:none}' . $rules . '</style></head><body><header><nav><ul class="menu"><li class="item"><div class="row"><a class="name" href="/one">One</a></div></li>'
        . '<li class="item parent"><div class="row"><a class="name" href="/two">Two</a><button class="toggle" aria-expanded="false" aria-label="Two"><div class="arrow"><svg viewBox="0 0 10 5"><path d="M0 0L5 5L10 0Z"/></svg></div></button></div><ul class="sub"><li class="item"><div class="row"><a class="name" href="/three">Three</a></div></li></ul></li></ul></nav></header></body></html>')->toArray();
    return implode("\n", array_column($result['assets'], 'content'));
};
$rule = static fn (string $styles, string $target): string => 1 === preg_match('/submenu-icon-[a-f0-9]+:not\(\.is-menu-open \*\)' . preg_quote($target, '/') . '\{([^}]*)\}/', $styles, $match) ? $match[1] : '';

$styles = $css('');
$check(str_contains($rule($styles, ''), 'display:grid!important;grid-template-columns:50px 1fr 50px;grid-template-areas:"arrow label ."'), "the item takes the row's tracks: " . $rule($styles, ''));
$check(str_contains($rule($styles, '>:first-child'), 'grid-area:1/1/2/-1'), 'the row spans them');
$check(str_contains($rule($styles, '>.wp-block-navigation__submenu-icon'), 'grid-area:arrow;') && str_contains($rule($styles, '>.wp-block-navigation__submenu-icon'), 'align-items:flex-end;'), "core's toggle takes the source toggle's cell");
$glyph = $rule($styles, '>.wp-block-navigation__submenu-icon>svg');
$check(str_contains($glyph, 'width:12px;height:6px;margin:0 20px 0 20px;'), 'the arrow has the size its box gives it: ' . substr($glyph, 0, 120));
$check(str_contains($glyph, 'background-color:#123;') && str_contains($glyph, 'mask:url("data:image/svg+xml,'), "the arrow is the source's drawing in its colour");
$check(str_contains($rule($styles, '>.wp-block-navigation__submenu-container'), 'grid-area:2/1/3/-1'), 'the submenu opens on the line below');
$check('' === $rule($css('.row{padding:4px}'), ''), 'a row with padding of its own is left alone');

// Classifying a menu reads its items without the collaborators that convert them.
$source = new DOMDocument();
$source->loadHTML('<!doctype html><html><head></head><body><nav><ul><li><div style="display:grid;grid-template-columns:50px 1fr 50px"><a href="/two">Two</a><button style="grid-column:1"><div style="width:12px"><svg viewBox="0 0 10 5"><path d="M0 0L5 5L10 0Z"/></svg></div></button></div><ul><li><a href="/two/a">A</a></li></ul></li></ul></nav></body></html>');
$fixture = new StyleResolverFixture($source->documentElement);
$item = $source->getElementsByTagName('li')->item(0);
$probe = new NavigationPatternContext($fixture->styleResolver, $fixture->session);
$check('' === $probe->submenuIconGeometryMarker($item, $item->getElementsByTagName('a')->item(0), $item->getElementsByTagName('ul')->item(0)), 'a probe leaves the arrow alone');

if ($failures) exit(1);
echo "Navigation submenu toggle grid cell passed\n";
