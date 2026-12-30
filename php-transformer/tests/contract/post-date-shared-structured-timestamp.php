<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/*
 * A structured timestamp several posts share to the second does not date a post
 * whose own byline names a different day; that post takes its byline's date.
 */
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$shared = '2024-11-11T11:19:03+00:00';
$utc = '2024-11-11T11:19:03Z';
// Each post: structured date, byline text (null for none), markup after the body.
$compile = static function (string $type, array $posts, bool $declared = false): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><body><h1>Home</h1></body></html>'));
    foreach ($posts as $slug => $post) {
        [$published, $shown, $after] = $post + array(2 => '');
        $graph = json_encode(array('@context' => 'https://schema.org', '@graph' => array(array('@type' => $type, '@id' => 'https://example.test/' . $slug, 'datePublished' => $published), array('@type' => 'WebSite', 'name' => 'Example'))));
        $byline = '<div class="post-meta"><span class="post-author"> By: Office </span>' . (null === $shown ? '' : ' | <span class="post-date"> ' . $shown . ' </span>') . '</div>';
        $files[] = array('path' => 'blog/' . $slug . '.html', 'metadata' => array('post_type' => 'post') + ($declared ? array('declared_content' => array('published' => $published)) : array()), 'content' => '<!doctype html><html><head><title>Story ' . $slug . '</title><script type="application/ld+json">' . $graph . '</script></head><body><div class="top-date">July 1, 2026</div><main><article><h1>Story ' . $slug . '</h1>' . $byline . '<p>Unique body for ' . $slug . '.</p><p>Second paragraph of ' . $slug . '.</p></article>' . $after . '</main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $plan['dates'] = array();
    foreach ($plan['pages'] as $page) if ('post' === $page['post_type']) $plan['dates'][basename($page['source_path'], '.html')] = $page['publication_timestamp'] ?? null;
    return $plan;
};

// The date reaches the plan from an article node, from a page node, or from a
// content index that recorded it.
$bylines = array('one' => array($shared, 'March 26, 2026'), 'two' => array($shared, 'April 8, 2026'), 'three' => array($shared, 'August 11, 2026'));
foreach (array('article node' => array('Article', false), 'page node' => array('WebPage', false), 'content index' => array('WebPage', true)) as $case => [$type, $declared]) {
    $plan = $compile($type, $bylines, $declared);
    $dates = $plan['dates'];
    ksort($dates);
    $assert(array('one' => '2026-03-26T00:00:00Z', 'three' => '2026-08-11T00:00:00Z', 'two' => '2026-04-08T00:00:00Z') === $dates, $case . ': posts take their byline dates, got ' . json_encode($dates));
    $markup = implode('', array_column(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')), 'canonical_block_markup'));
    $assert(str_contains($markup, '<!-- wp:post-date'), $case . ': the byline renders core/post-date.');
    foreach ($plan['pages'] as $page) $assert(1 !== preg_match('/(?:March 26|April 8|August 11), 2026/', $page['canonical_block_markup']), $case . ': no literal byline date is stored in ' . $page['source_path']);
    $assert(!str_contains($markup, 'blocks_engine_post_field_'), $case . ': the byline date is not a text field.');
}

// A related entry's date is not the post's own byline.
$related = '<section><h2>Related</h2><div class="card"><h3><a href="/blog/two.html">Story two</a></h3><span class="post-date">April 8, 2026</span></div></section>';
foreach (array(false, true) as $declared) {
    $dates = $compile('Article', array(
        'one' => array($shared, 'March 26, 2026'),
        'two' => array($shared, 'April 8, 2026'),
        'agrees' => array($shared, 'November 11, 2024'),
        'undated' => array($shared, null, $related),
        'unique' => array('2025-02-03T04:05:06+00:00', 'May 5, 2026'),
        'local-one' => array('2024-12-01T23:30:00-05:00', 'December 1, 2024'),
        'local-two' => array('2024-12-01T23:30:00-05:00', 'December 9, 2024'),
    ), $declared)['dates'];
    foreach (array(
        'one' => array('2026-03-26T00:00:00Z', 'A byline that disagrees wins.'),
        'agrees' => array($utc, 'A shared date that matches the byline keeps its time of day.'),
        'undated' => array($utc, 'A post without a byline date keeps the shared date.'),
        'unique' => array('2025-02-03T04:05:06Z', 'A date only one post carries is kept.'),
        'local-one' => array('2024-12-02T04:30:00Z', 'A byline names the day in the source offset.'),
        'local-two' => array('2024-12-09T00:00:00Z', 'A byline that names another local day wins.'),
    ) as $slug => [$expected, $message]) $assert($expected === $dates[$slug], $message . ' Got ' . json_encode($dates[$slug]));
}
fwrite(STDOUT, "post-date-shared-structured-timestamp: ok\n");
