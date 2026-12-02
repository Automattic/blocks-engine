<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// App-shell pages: the document is clipped and scrolls inside a main that
// holds the header and footer. Each device copy has its own main.
$css = 'html,body{height:100%;overflow:hidden;margin:0}.scroller{overflow-y:auto}.site-footer{padding:24px}'
    . '@media (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:768px){.data-blocks-engine-capture-mobile-document{display:none}}';
$files = array();
foreach (array('index.html' => 'Home', 'about.html' => 'About') as $path => $title) {
    $content = '<div id="app"><main class="scroller" style="height:calc(100vh - 0px)"><div class="sections">'
        . '<div class="section-wrap"><header class="site-header"><a href="/index.html">Site name</a><nav><ul><li><a href="/index.html">Home</a></li><li><a href="/about.html">About</a></li></ul></nav></header></div>'
        . '<div class="section-wrap"><section class="hero"><h1>' . $title . '</h1><p>' . $title . ' page body.</p></section></div>'
        . '<div class="section-wrap"><footer class="site-footer"><p>Footer text</p></footer></div>'
        . '</div></main></div>';
    $body = '';
    foreach (array('desktop', 'middle', 'mobile') as $device) $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">' . $content . '</div>';
    $files[$path] = '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
}
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$parts = array_column($plan['template_parts'], null, 'area');
$assert(isset($parts['header'], $parts['footer']), 'Header and footer inside every device main become parts.');
foreach (array('header' => 'Site name', 'footer' => 'Footer text') as $area => $text) {
    $assert(3 === substr_count($parts[$area]['canonical_block_markup'], $text), $area . ' part keeps all three device copies.');
}
foreach ($plan['templates'] as $template) {
    foreach (array('header', 'footer') as $area) $assert(str_contains($template['canonical_block_markup'], '"slug":"' . $area . '"'), $template['slug'] . ' references ' . $area);
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Site name') && !str_contains($page['canonical_block_markup'], 'Footer text'), 'Page content keeps no shell copies.');
    $assert(str_contains($page['canonical_block_markup'], 'page body.'), 'Route content remains page-owned.');
}

// The main left in post-content holds only content: it must not scroll
// between the parts while the clipped document hides the footer.
$context = implode('', array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-context'))));
$assert(str_contains($context, '.wp-site-blocks .wp-block-post-content .scroller'), 'The detached scroll container is opened.');
$assert(str_contains($context, '{height:auto!important;overflow-y:visible!important}'), 'Its height and scrolling reset beat the inline geometry class.');
$assert(1 === preg_match('/:root:has\([^{]*\.scroller\)\s*body\{height:auto;overflow-y:visible\}/', $context), 'The document stops clipping.');
$assert(!str_contains($context, 'wp-block-post-content #app'), 'Ancestors without scrolling or a viewport height are left alone.');
fwrite(STDOUT, "app-shell-scroll-main-device-chrome contract passed\n");
