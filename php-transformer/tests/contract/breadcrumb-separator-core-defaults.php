<?php
declare(strict_types=1);

/**
 * Core styles its breadcrumb separator with `margin:0 .5em;opacity:.7`. A
 * separator the source draws has the source's own values instead, and 0 / 1
 * when its `li::after` states none.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificity;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException($message);
};
$trail = '<nav aria-label="Breadcrumb"><ol class="crumbs"><li><a href="/">Home</a></li><li><a href="/goods/">Goods</a></li><li><a href="/goods/lamps/">Lamps</a></li></ol></nav>';
/** @return array{string, string} The page's markup and the plan's stylesheets. */
$compile = static function (string $css, string $body): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Home</h1></main>',
        'site.css' => $css,
        'goods/lamps/index.html' => '<html><head><link rel="stylesheet" href="/site.css"></head><body><main>' . $body . '<h1>Lamps</h1></main></body></html>',
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $sheets = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with((string) $write['target_path'], '.css')) $sheets .= (string) ($write['payload']['data'] ?? '') . "\n";
    }
    return array(array_column($plan['pages'], null, 'source_path')['goods/lamps/index.html']['canonical_block_markup'], $sheets);
};
$marker = 'blocks-engine-breadcrumb-after-separator';
$selector = '.wp-block-breadcrumbs:where(.' . $marker . ') li:not(:last-child)::after';
$reset = $selector . '{margin:0;opacity:1}';
$core = CssSpecificity::of('.wp-block-breadcrumbs li:not(:last-child)::after');
$assert($core === CssSpecificity::of($selector), "The reset has Core's own weight, so the later stylesheet wins.");

// Source separator rule => the declarations its projection keeps.
foreach (array(
    '.crumbs li::after{content:"»";padding:0 5.4px}' => 'padding:0 5.4px',
    'li::after{content:"»";margin:0 4px;opacity:.5}' => 'margin:0 4px',
    '.crumbs li:not(:last-child)::after{content:"»";margin:0 4px;opacity:.5}' => 'margin:0 4px',
    ':where(.crumbs li)::after{content:"»";margin:0 4px;opacity:.5}' => 'margin:0 4px',
) as $css => $declaration) {
    [$markup, $sheets] = $compile($css, $trail);
    $assert(str_contains($markup, $marker) && str_contains($markup, '"separator":"»"'), "{$css}: the trail keeps its separator character: {$markup}");
    $assert(str_contains($sheets, $reset), "{$css}: Core's margin and opacity are cancelled.");
    $assert(1 === preg_match('/(\.wp-block-breadcrumbs li:first-child[^{},]*::after)[^{}]*\{[^}]*' . preg_quote($declaration, '/') . '/', $sheets, $authored, PREG_OFFSET_CAPTURE), "{$css}: the source's rule addresses Core's separator.");
    $assert(($core <=> CssSpecificity::of($authored[1][0])) <= 0 && strpos($sheets, $reset) < $authored[1][1], "{$css}: the source's rule beats the reset.");
}

// Layered author rules lose to any unlayered one, so the reset yields to them.
[, $sheets] = $compile('@layer base{.crumbs li::after{content:"»";margin:0 4px;opacity:.5}}', $trail);
$assert(str_contains($sheets, '@layer blocks-engine-reset{' . $reset . "}\n" . $selector . '{margin:revert-layer;opacity:revert-layer}'), 'A layered separator rule keeps its margin and opacity.');

// Core draws a `::before` separator on the previous item's `::after`, out of
// reach of the source's rule, so its values are carried.
[, $sheets] = $compile('.crumbs li+li::before{content:"»";margin:0 4px;opacity:.5}', $trail);
$assert(1 === preg_match('/li:not\(:last-child\)::after\{margin-left:4px;margin-right:4px;opacity:\.5\}/', $sheets), 'A ::before separator keeps its margin and opacity.');
[, $sheets] = $compile('*::before{margin:0}.crumbs li+li{padding-left:8px}.crumbs li+li::before{content:"»";padding-right:8px}', $trail);
$assert(1 === preg_match('/li:not\(:last-child\)::after\{opacity:1\}/', $sheets), "A ::before separator spaced by its item keeps Core's gap without its fade.");

// No separator of the source's own, or no trail at all: nothing to cancel.
foreach (array('no separator' => $trail, 'no trail' => '<ul class="crumbs"><li>One</li><li>Two</li></ul>') as $case => $body) {
    [$markup, $sheets] = $compile('no trail' === $case ? 'li::after{content:"»"}' : 'li{color:red}', $body);
    $assert(! str_contains($markup . $sheets, $marker) && ! str_contains($sheets, 'li:not(:last-child)::after'), "{$case}: no separator CSS is added.");
}

echo "breadcrumb-separator-core-defaults: ok\n";
