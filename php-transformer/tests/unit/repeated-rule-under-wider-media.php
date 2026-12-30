<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A source that writes its breakpoints from one mixin restates each rule
// under every wider width. The narrowest `min-width` already applies it, so
// the repeats ship no value: only bytes, once per carrier projection reaches.
$band = '.lead{letter-spacing:.05em}.note{letter-spacing:.07em}';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><p class="lead note">Hello</p><p class="note">World</p><p class="aside wide">Aside</p></main></body></html>',
    'site.css' => "@media (min-width:577px){{$band}}\n@media (min-width:768px){{$band}}\n@media (min-width:992px){{$band}}\n"
        // Another rule of the same weight decides the value in between.
        . "@media (min-width:577px){.aside{word-spacing:3px}}\n@media (min-width:700px){.wide{word-spacing:5px}}\n@media (min-width:992px){.aside{word-spacing:3px}}\n"
        // The later range is wider: it applies somewhere new, and everywhere the earlier one did.
        . "@media (min-width:992px){.aside{text-indent:9px}}\n@media (min-width:577px){.aside{text-indent:9px}}\n",
)))->toArray();
$css = implode("\n", array_column(array_filter($result['source_reports']['wordpress_site_plan']['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) $asset['content'], 'letter-spacing')), 'content'));
foreach (array(
    'letter-spacing:.05em' => 1,
    'letter-spacing:.07em' => 1,
    'word-spacing:3px' => 2,
    '(min-width:577px){.aside{text-indent:9px' => 1,
    'text-indent:9px' => 1,
) as $declaration => $times) {
    if ($times !== substr_count($css, $declaration)) throw new RuntimeException("{$declaration} must ship {$times} time(s):\n{$css}");
}
echo "A rule repeated under a narrower media range ships once unless its place decides a value\n";
