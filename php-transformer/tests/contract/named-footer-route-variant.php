<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// Some routes author another, smaller footer as a class-named div that ends
// the page, inside the same wrapper as their header. It shares the site
// footer's links and copyright, so it is those routes' footer: it moves whole
// to a route part their template binds, rather than only its one shared
// paragraph moving and the rest staying in every page's content.
$icon = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"><path d="M2 2h20v20H2z"/></svg>';
$css = '.navbar{padding:16px}.navbar.alt{padding:4px;background:#eee}.site-footer{padding:40px;background:#111}.small.footer{padding:8px}.divider{height:1px;background:#ddd}';
$nav = '<nav aria-label="Main"><a href="/">Home</a> <a href="/work/">Work</a> <a href="/about/">About</a></nav>';
$legal = '<p class="legal"><a href="/privacy/">Privacy Policy</a> © Example Studio</p>';
$social = '<a class="social" href="https://social.example/studio"><img src="/icon.svg" alt="Follow the studio" width="24" height="24"></a>';
$document = static fn(string $title, string $body): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
$page = static fn(string $title): string => $document($title, '<div class="site"><header class="navbar">' . $nav . '</header><main><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></main><footer class="site-footer"><p>Real estate and tech</p>' . $legal . $social . '</footer></div>');
$small = '<div class="small footer"><div class="row">' . $legal . '<div class="menu">' . $social . '</div></div></div>';
$project = static fn(string $title, string $after = ''): string => $document($title, '<div class="page-wrapper"><header class="navbar alt"><div class="bar"><p class="brand">Studio projects</p>' . $nav . '</div></header><div class="cta-wrap"><div class="rc"><div class="divider"></div></div>' . $small . $after . '</div></div>');
$files = array('website/site.css' => $css, 'website/icon.svg' => $icon, 'website/index.html' => $page('Home'));
foreach (array('about', 'privacy', 'work') as $slug) $files["website/$slug/index.html"] = $page(ucfirst($slug));
// Posts render the site chrome too, so it is the site's most used one.
foreach (array('alpha', 'beta', 'gamma', 'delta', 'epsilon') as $day => $slug) {
    $schema = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . ucfirst($slug) . '","datePublished":"2024-01-1' . $day . '"}</script></head>';
    $files["website/news/$slug/index.html"] = str_replace('</head>', $schema, $page(ucfirst($slug)));
}
$projects = array('one', 'two', 'three', 'four', 'five', 'six');
foreach ($projects as $slug) $files["website/projects/$slug/index.html"] = $project('Project ' . $slug);
// The same block above further page content is not that page's footer.
$files['website/projects/open/index.html'] = $project('Project open', '<section class="more"><h2>More work</h2><p>Copy after the block.</p></section>');

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$pages = array_column($plan['pages'], null, 'source_path');
$parts = array_column($plan['template_parts'], null, 'slug');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$footers = array_values(array_filter($parts, static fn(array $part): bool => 'footer' === $part['area'] && 'route_variant' === ($part['provenance']['reason'] ?? null)));
$assert(1 === count($footers), 'The project routes share one footer part: ' . json_encode(array_column($footers, 'slug')));
$assert(str_contains($footers[0]['canonical_block_markup'], 'small footer') && str_contains($footers[0]['canonical_block_markup'], 'Follow the studio'), 'The part is the whole footer: ' . $footers[0]['canonical_block_markup']);
foreach ($projects as $slug) {
    $markup = $pages["website/projects/$slug/index.html"]['canonical_block_markup'];
    $assert(!str_contains($markup, 'Privacy Policy') && !str_contains($markup, 'Follow the studio'), "Project $slug keeps no copy of the footer: $markup");
}
$assert(str_contains($pages['website/projects/open/index.html']['canonical_block_markup'], 'Follow the studio'), 'A named footer followed by page content stays in that page.');

// The project routes bind their header and footer through their template, and
// outnumber the site's pages; a page made later still gets the site chrome.
$bound = static function (string $slug) use ($templates): array { preg_match_all('/<!--\s*wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $templates[$slug] ?? '', $found); return $found[1]; };
$project = (string) ($pages['website/projects/one/index.html']['route_template'] ?? 'page');
$assert(in_array($footers[0]['slug'], $bound($project), true) && 2 === count($bound($project)), 'The project template binds its own header and footer: ' . ($templates[$project] ?? ''));
$assert(array('header', 'footer') === $bound('page'), 'The generic page template renders the site header and footer: ' . $templates['page']);

echo "named-footer-route-variant: ok\n";
