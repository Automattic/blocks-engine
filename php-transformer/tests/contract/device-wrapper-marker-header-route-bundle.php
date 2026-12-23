<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// A route serves one document per device. A rule for every div makes the
// compiler mark each device wrapper, and the wrapper's layout shell repeats
// that marker as its block class without the wrapper's own scope and body
// classes. The mirrored marker is no authored style the header would lose, so
// both device headers still move to the route's own part, as its footers do.
$css = '*{box-sizing:border-box}div{min-width:0}body{margin:0;font-family:sans-serif}.site-header{padding:16px;border-bottom:1px solid #ddd}.site-header.compact{padding:8px}.site-footer{border-top:1px solid #ddd;padding:16px}';
$nav = '<nav aria-label="Main"><a href="/">Home</a> <a href="/work/">Work</a> <a href="/about/">About</a> <a href="/contact/">Contact</a></nav>';
$header = static fn(string $suffix, bool $mobile = false): string => '<header id="SITE_HEADER' . $suffix . '" class="site-header' . ($mobile ? ' compact' : '') . '">' . $nav . '</header>';
$footer = static fn(string $suffix, bool $mobile = false): string => '<footer id="SITE_FOOTER' . $suffix . '" class="site-footer"><p>© Example Studio</p>' . ($mobile ? '<p>Mobile edition</p>' : '') . '</footer>';
$head = static fn(string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css">'
    . '<style data-blocks-engine-capture-device-visibility="">[data-blocks-engine-capture-device-document]{display:none!important}html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-document="mobile"]{display:contents!important}</style></head>';
$content = static fn(string $title, string $suffix = ''): string => '<main id="main' . $suffix . '"><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></main>';
$single = static fn(string $title): string => $head($title) . '<body>' . $header('') . $content($title) . $footer('') . '</body></html>';
$devices = static fn(string $title): string => $head($title) . '<body>'
    . '<div class="data-blocks-engine-capture-desktop-document body" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $header('') . $content($title) . $footer('') . '</div>'
    . '<div class="data-blocks-engine-capture-mobile-document body" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $header('--m', true) . $content($title, '--m') . $footer('--m', true) . '</div>'
    . '</body></html>';
$files = array('website/site.css' => $css, 'website/index.html' => $single('Home'));
foreach (array('about', 'contact', 'work') as $slug) $files["website/$slug/index.html"] = $single(ucfirst($slug));
$files['website/work/objects/index.html'] = $devices('Objects');

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$pages = array_column($plan['pages'], null, 'source_path');
if (getenv('SHOW')) echo substr($pages['website/work/objects/index.html']['canonical_block_markup'], 0, 700), PHP_EOL;
$assert(!str_contains((string) $pages['website/work/objects/index.html']['canonical_block_markup'], '"tagName":"header"'), 'The device-document route leaves both device headers to its template.');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], null, 'slug');
preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', (string) ($templates['page-objects'] ?? ''), $bound);
$headers = array_values(array_filter($bound[1], static fn(string $slug): bool => 'header' === ($parts[$slug]['area'] ?? null)));
$assert(1 === count($headers), 'The device-document route template binds one header part: ' . json_encode($bound[1]));
$part = $parts[$headers[0]];
$assert('header' !== $part['slug'] && 'route_device_bundle' === ($part['provenance']['reason'] ?? null), 'Its header part is the route device bundle: ' . json_encode($part['provenance'] ?? null));
$assert(2 === substr_count((string) $part['canonical_block_markup'], '"tagName":"header"'), 'The bundle part holds the desktop and the mobile header.');
foreach (array('index.html', 'about/index.html', 'work/index.html') as $path) {
    $assert(!str_contains((string) $pages["website/{$path}"]['canonical_block_markup'], '"tagName":"header"'), "{$path} still uses the shared header part.");
}

echo "device-wrapper-marker-header-route-bundle: ok\n";
