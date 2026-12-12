<?php
declare(strict_types=1);

// Listing fallback templates (index, archive, search, and the date archives
// they serve) bind the shared header whose source paths cover the listing
// source documents even when single/page templates have their own bound
// headers. The date captures arrive in the merged archive entities.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use PHPUnit\Framework\Assert;

$part = static fn(string $slug, string $area, array $sources): array => array(
    'slug' => $slug,
    'area' => $area,
    'tag_name' => $area,
    'canonical_block_markup' => '<!-- wp:paragraph --><p>' . $slug . '</p><!-- /wp:paragraph -->',
    'placement' => array('kind' => 'inline_shared_shell', 'source_paths' => $sources),
);
$listingSources = array('2026/11/index.html', '2026/12/index.html', 'label/news/index.html');
$postSources = array('posts/one/index.html', 'posts/two/index.html');
$pages = array_map(static fn(string $source): array => array(
    'source_path' => $source,
    'slug' => basename(dirname($source)),
    'post_type' => 'post',
    'route_template' => 'single-post-' . basename(dirname($source)),
    'canonical_block_markup' => '<!-- wp:paragraph --><p>Post</p><!-- /wp:paragraph -->',
), $postSources);
$pages[] = array(
    'source_path' => 'about/index.html',
    'slug' => 'about',
    'post_type' => 'page',
    'route_template' => 'page-about',
    'canonical_block_markup' => '<!-- wp:paragraph --><p>About</p><!-- /wp:paragraph -->',
);
// SitePlanRun passes date, taxonomy and author archives together to build().
$entities = array(
    array('kind' => 'date', 'archive' => array('source_path' => '2026/11/index.html', 'source_route' => '/2026/11', 'query' => array('year' => 2026, 'monthnum' => 11))),
    array('kind' => 'date', 'archive' => array('source_path' => '2026/12/index.html', 'source_route' => '/2026/12', 'query' => array('year' => 2026, 'monthnum' => 12))),
    array('kind' => 'taxonomy_term', 'taxonomy' => 'post_tag', 'slug' => 'news', 'archive' => array('source_path' => 'label/news/index.html')),
);
$links = new RouteLinks('', '', array(), array(), null, array(), array());
$build = static fn(array $parts, array $entities): array => ThemeTemplates::build($links, $pages, $parts, array(), array(), null, null, $entities);
// The markup each listing lifecycle renders through the template hierarchy.
$render = static fn(array $parts, array $entities): array => ThemeTemplates::rendered(array('templates' => $build($parts, $entities), 'template_parts' => $parts));

$parts = array(
    $part('header-front', 'header', array('index.html')),
    $part('header-label', 'header', array('label/news/index.html')),
    $part('header', 'header', $listingSources),
    $part('footer', 'footer', array_merge($listingSources, $postSources)),
);
$boundHeader = static function (string $slug, string $template, array $sources) use ($part): array {
    $header = $part($slug, 'header', $sources);
    $header['placement']['kind'] = 'shared_shell';
    $header['placement']['template_slugs'] = array($template);
    return $header;
};
$routeHeaders = array('single-post-one' => 'header-one', 'single-post-two' => 'header-two', 'page-about' => 'header-about');
foreach ($pages as $page) $parts[] = $boundHeader($routeHeaders[$page['route_template']], $page['route_template'], array($page['source_path']));
$emitted = array_column($build($parts, $entities), null, 'slug');
// Static date presentations are not emitted as date.html; date queries fall
// back to archive/index, which must carry the listing header.
Assert::assertArrayNotHasKey('date', $emitted);
Assert::assertArrayNotHasKey('archive', $emitted);
Assert::assertSame('templates/index.html', $emitted['index']['target_path']);
$templates = $render($parts, $entities);
foreach (array('index', 'archive', 'date', 'search') as $slug) {
    $markup = $templates[$slug];
    Assert::assertStringContainsString('"slug":"header","area":"header"', $markup, "$slug binds the listing header");
    Assert::assertSame(1, substr_count($markup, '"area":"header"'), "$slug binds only one header");
    Assert::assertStringContainsString('"slug":"footer","area":"footer"', $markup, "$slug still binds the footer");
}
Assert::assertSame(array('header', 'footer'), $emitted['index']['shell_frame'] ?? null, 'index records both fallback bindings');

foreach ($routeHeaders as $template => $header) {
    $markup = $emitted[$template]['canonical_block_markup'];
    Assert::assertStringContainsString('"slug":"' . $header . '","area":"header"', $markup, "$template keeps its own header");
    Assert::assertSame(1, substr_count($markup, '"area":"header"'), "$template binds only one header");
}

// An explicit listing binding suppresses the inline fallback for its area,
// without suppressing the other area's fallback.
$templates = $render(array_merge($parts, array($boundHeader('header-index', 'index', array('index.html')))), $entities);
Assert::assertStringContainsString('"slug":"header-index","area":"header"', $templates['index']);
foreach (array('index', 'archive', 'search') as $slug) {
    Assert::assertStringNotContainsString('"slug":"header","area":"header"', $templates[$slug]);
    Assert::assertStringContainsString('"slug":"footer","area":"footer"', $templates[$slug]);
}

// A tie in listing coverage keeps today's behavior: no header binds.
$tied = $parts;
$tied[1] = $part('header-post', 'header', array_merge($postSources, $listingSources));
$templates = $render($tied, $entities);
Assert::assertStringNotContainsString('"area":"header"', $templates['index']);
Assert::assertStringContainsString('"slug":"footer"', $templates['index']);

// Without any listing coverage, no header binds either.
$templates = $render($parts, array());
Assert::assertStringNotContainsString('"area":"header"', $templates['date']);

// A lone candidate binds regardless of coverage, as before.
$templates = $render(array($part('header-post', 'header', $postSources), $parts[3]), $entities);
Assert::assertStringContainsString('"slug":"header-post","area":"header"', $templates['index']);
