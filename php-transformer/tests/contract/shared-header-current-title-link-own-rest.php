<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// A header whose site-title link rests in its own typography, unlike the menu
// items beside it. The title names the home route, so it is URL-current
// there; the selected menu item carries a per-route selection attribute, so
// the source headers differ and the shell must be proven equal after
// compilation. The title's pseudo-element generates no box: it paints no
// current underline. Resting the title on its own route must keep its own
// look rather than its peers', so both routes share one header.
$page = static function (string $title, bool $home): string {
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div class="app"><div class="frame">'
        . '<header id="site-header" class="masthead"><nav class="menu"><a class="title" href="/">Acme Studio</a><ul class="items">'
        . '<li><a class="item" href="/"' . ($home ? ' aria-selected="true"' : '') . '>Home</a></li>'
        . '<li><a class="item" href="/services/"' . ($home ? '' : ' aria-selected="true"') . '>Services</a></li>'
        . '</ul></nav></header>'
        . '<div class="sections"><section class="hero"><h1>' . $title . '</h1><p>' . $title . ' body text.</p></section></div>'
        . '<footer class="foot"><p>Copyright 2026 Acme Studio. All rights reserved.</p></footer>'
        . '</div></div></body></html>';
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => $page('Welcome home', true),
    'website/services/index.html' => $page('Our services', false),
    'website/style.css' => '.masthead{display:flex;padding:16px;background:#fff}.menu{display:flex;gap:24px;align-items:center}'
        . '.items{display:flex;gap:16px;list-style:none;margin:0;padding:0}'
        . '.title{font-weight:300;letter-spacing:1px;line-height:1.3;text-decoration:none;color:#222}.title:before{display:none;content:""}'
        . '.item{color:#333;text-decoration:none}.foot{padding:16px}',
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Routes differing only in their current link share one header part, got ' . count($headers));
$header = $headers[0];
$assert('header' === $header['slug'] && str_contains($header['canonical_block_markup'], 'site-header'), 'The shared header part carries the source header.');
$assert('inline_shared_shell' === ($header['placement']['kind'] ?? null) && 'canonical' === ($header['provenance']['reason'] ?? null), 'The header is the canonical shared shell: ' . json_encode(array($header['placement']['kind'] ?? null, $header['provenance']['reason'] ?? null)));

foreach ($plan['templates'] as $template) {
    $assert(1 === preg_match('/<!-- wp:template-part \{[^}]*"slug":"header"/', $template['canonical_block_markup']), "{$template['slug']} renders the shared header.");
}
foreach ($plan['pages'] as $routePage) {
    $assert(!str_contains($routePage['canonical_block_markup'], 'site-header'), "{$routePage['source_path']} keeps no inline header copy.");
}

// No route's current state is baked into the shared header: the title rests.
$shell = $header['canonical_block_markup'] . implode('', array_column($plan['menus'], 'block_markup'));
foreach (array('blocks-engine-current-navigation-item', 'blocks-engine-current-navigation-underline', '"textDecoration":"underline"') as $current) {
    $assert(!str_contains($shell, $current), "The shared header carries no current-route state ({$current}).");
}
echo "ok\n";
