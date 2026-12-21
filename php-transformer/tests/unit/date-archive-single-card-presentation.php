<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use PHPUnit\Framework\Assert;

$post = 'field-report.html';
$month = '2026/11/index.html';
$date = '<time datetime="2026-11-24T12:00:00Z">November 24, 2026</time>';
$files = array(
    $post => '<meta property="article:published_time" content="2026-11-24T12:00:00Z"><meta name="description" content="Default post description"><main><article><h1>Field report</h1>' . $date . '<p>The full report from the coast.</p></article><a href="/2026/11/">November archive</a></main>',
    // Only the Read more link points to the post; there is no linked title
    // for the listing projector to bind to a native post-title block.
    $month => '<main><h1>Dispatches from the coast</h1><article><h2>Field report</h2>' . $date . '<p>A distinctive archive-only snippet.</p><p><a href="/' . $post . '">Read more</a></p></article></main><footer><p>End of the November dispatches</p></footer>',
);
$compiler = new ArtifactCompiler();
$input = array('entrypoint' => $post, 'files' => $files);
$shared = $compiler->prepareShared($input);
$receipts = $compiler->compilePreparedPages($shared, $compiler->preparePages($input, $shared));
$plan = $compiler->compose($shared, $receipts)->toWordPressSitePlanView()['wordpress_site_plan'];

Assert::assertCount(1, $plan['date_archives']);
$archive = $plan['date_archives'][0]['archive'];
Assert::assertSame(array('year' => 2026, 'monthnum' => 11), $archive['query']);
$templates = array_column($plan['templates'], null, 'source_path');
Assert::assertArrayHasKey($month, $templates, 'The captured month has its own template even when its card cannot become a live loop.');
$template = $templates[$month];
Assert::assertSame('date-2026-11', $template['slug']);
Assert::assertSame($archive['presentation_markup'], $template['canonical_block_markup']);
foreach (array('Dispatches from the coast', 'A distinctive archive-only snippet.', 'Read more', 'End of the November dispatches') as $text) {
    Assert::assertStringContainsString($text, $template['canonical_block_markup']);
}
Assert::assertStringNotContainsString('wp:query-title', $template['canonical_block_markup']);
Assert::assertStringNotContainsString('wp:post-excerpt', $template['canonical_block_markup']);

// Core still owns the date query. The generated hierarchy hook only picks
// the presentation for the queried month, including on paged requests.
function add_filter($hook, $callback, ...$args): void { $GLOBALS['dateArchiveFilters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function remove_filter(...$args): void {}
function get_query_var($name): int { return $GLOBALS['dateArchiveQuery'][$name] ?? 0; }
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
eval(preg_replace('/^<\?php\s*/', '', $bootstrap));
Assert::assertCount(1, $GLOBALS['dateArchiveFilters']['date_template_hierarchy']);
$hierarchy = $GLOBALS['dateArchiveFilters']['date_template_hierarchy'][0];
$GLOBALS['wp'] = (object) array('request' => '2026/11/page/2');
$GLOBALS['dateArchiveQuery'] = $archive['query'] + array('paged' => 2);
Assert::assertSame(array('date-2026-11.php', 'date.php'), $hierarchy(array('date.php')));
$GLOBALS['dateArchiveQuery']['monthnum'] = 12;
Assert::assertSame(array('date.php'), $hierarchy(array('date.php')));
