<?php
declare(strict_types=1);

// Listing fallback templates (index, archive, search, and the date archives
// they serve) bind the shared header whose source paths cover the listing
// source documents when an area has several inline shared shell parts. With
// one candidate or no listing coverage, the fallback keeps its prior behavior.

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
    'canonical_block_markup' => '<!-- wp:paragraph --><p>Post</p><!-- /wp:paragraph -->',
), $postSources);
$entities = array(
    array('kind' => 'date', 'slug' => '2026-11', 'archive' => array('source_path' => '2026/11/index.html')),
    array('kind' => 'date', 'slug' => '2026-12', 'archive' => array('source_path' => '2026/12/index.html')),
    array('kind' => 'taxonomy_term', 'taxonomy' => 'post_tag', 'slug' => 'news', 'archive' => array('source_path' => 'label/news/index.html')),
);
$links = new RouteLinks('', '', array(), array(), null, array(), array());
$build = static fn(array $parts, array $entities): array => ThemeTemplates::build($links, $pages, $parts, array(), array(), null, null, $entities);
// The markup each listing lifecycle renders through the template hierarchy.
$render = static fn(array $parts, array $entities): array => ThemeTemplates::rendered(array('templates' => $build($parts, $entities), 'template_parts' => $parts));

$parts = array(
    $part('header-single', 'header', array('posts/one/index.html')),
    $part('header-post', 'header', $postSources),
    $part('header', 'header', $listingSources),
    $part('footer', 'footer', array_merge($listingSources, $postSources)),
);
$emitted = array_column($build($parts, $entities), null, 'slug');
// Static date presentations are not emitted as date.html; date queries fall
// back to archive/index, which must carry the listing header.
Assert::assertArrayNotHasKey('date', $emitted);
Assert::assertSame(array('header', 'footer'), $emitted['index']['shell_frame'] ?? null, 'index records both fallback bindings');
$templates = $render($parts, $entities);
foreach (array('index', 'archive', 'date', 'search') as $slug) {
    $markup = $templates[$slug];
    Assert::assertStringContainsString('"slug":"header","area":"header"', $markup, "$slug binds the listing header");
    Assert::assertStringNotContainsString('"slug":"header-post"', $markup, "$slug does not bind the post header");
    Assert::assertStringNotContainsString('"slug":"header-single"', $markup, "$slug does not bind the single-route header");
    Assert::assertStringContainsString('"slug":"footer","area":"footer"', $markup, "$slug still binds the footer");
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
