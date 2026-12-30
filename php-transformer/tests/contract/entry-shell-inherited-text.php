<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A one-page app-shell site: a wrapper inside the scrolling main sets the
// text font and line height for the header and the page sections alike.
// The header becomes an entry-shell template part, outside that wrapper.
$css = 'html,body{height:100%;overflow:hidden;margin:0}.scroller{overflow-y:auto}:root{--font-a:Georgia,serif}'
    . '.sections,.sections>*:not(.editor-only)>*:not(.editor-only){font-family:var(--font-a);line-height:28px}'
    . '.menu a{padding:0 12px}.site-footer{padding:24px}'
    . '@media (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:768px){.data-blocks-engine-capture-mobile-document{display:none}}';
$content = '<div id="app"><main class="scroller" style="height:calc(100vh - 0px)"><div id="sections" class="sections">'
    . '<div id="top" class="top-wrap"><div style="height:72px"></div><header id="Top" class="site-header"><a href="/index.html">Brand A</a><nav><ul class="menu"><li><a href="#one">One</a></li><li><a href="#two">Two</a></li></ul></nav></header></div>'
    . '<div id="one" class="section-wrap"><section><h1>Lorem</h1><p>Lorem ipsum body.</p></section></div>'
    . '<div id="two" class="section-wrap"><section><p>Dolor sit amet.</p></section></div>'
    . '<div class="section-wrap"><footer class="site-footer"><p>Footer text</p></footer></div>'
    . '</div></main></div>';
$body = '';
foreach (array('desktop', 'middle', 'mobile') as $device) $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">' . $content . '</div>';
$files = array('index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Home</title><style>' . $css . '</style></head><body>' . $body . '</body></html>');
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$parts = array_column($plan['template_parts'], null, 'area');
$assert('entry_shell' === ($parts['header']['placement']['kind'] ?? null), 'The header becomes an entry-shell part.');
$assert(!str_contains($plan['pages'][0]['canonical_block_markup'], 'Brand A'), 'Page content keeps no header copy.');

// The wrapper's text font and line height reach the header part's wrapper,
// so the menu links inherit them as they did inside the source wrapper.
$css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null))));
$assert(1 === preg_match('/:is\(\.sections,:where\(:has\(> (?::is\()?#Top[,)][^{]*\)\)\{([^}]*)\}/', $css, $inherited), 'The wrapper text styles are copied onto the header part wrapper: ' . substr($css, 0, 400));
$assert(str_contains($inherited[1], 'font-family:') && str_contains($inherited[1], 'var(--font-a)') && str_contains($inherited[1], 'line-height:28px'), 'Font family and line height follow the header: ' . $inherited[1]);
$assert(1 === preg_match('/:has\(> (?::is\()?[^{}]*#Top--data-blocks-engine-capture-mobile[,)]/', $inherited[0]), 'The mobile copy of the header inherits them too.');
$assert(!str_contains($inherited[1], 'padding'), 'Only inherited text properties are copied.');
fwrite(STDOUT, "entry-shell-inherited-text contract passed\n");
