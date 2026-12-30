<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/*
 * A page states its publication instant in UTC and prints a day beside its
 * title. When that day is the instant's day in some real UTC offset, it is the
 * post's own local date: the post keeps it, and its byline is a date block like
 * its siblings', so all of them share one article template.
 */
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$compile = static function (array $posts): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><body><h1>Home</h1></body></html>'));
    foreach ($posts as $slug => [$title, $published, $shown, $after]) {
        $files[] = array('path' => $slug . '.html', 'metadata' => array('post_type' => 'post'), 'content' => '<!doctype html><html><head><title>' . $title . '</title><meta property="article:published_time" content="' . $published . '"><style>.column{max-width:600px;margin:0 auto}</style></head><body><main><div class="column"><h3>' . $title . '</h3><div class="meta"><span class="details">' . $shown . '</span></div><div class="body"><p>First paragraph of ' . $title . ', long enough to be the article text of this page.</p><p>Second paragraph of ' . $title . ', which carries on with the same subject.</p></div>' . $after . '</div></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $plan['by_source'] = array_column($plan['pages'], null, 'source_path');
    return $plan;
};
$one = array('Rivers in spring', '2025-02-10T04:29:45.779Z', '10 February 2025', '');
$two = static fn(string $published, string $shown, string $after = ''): array => array('Bridges at night', $published, $shown, $after);
$local = static fn(array $plan): ?string => $plan['by_source']['two.html']['publication_local_time'] ?? null;

$plan = $compile(array('one' => $one, 'two' => $two('2025-02-10T04:17:21.549Z', '9 February 2025', '<a href="/one.html">Rivers in spring <span>10 Feb 2025</span></a>')));
$assert('2025-02-10T04:17:21Z' === $plan['by_source']['two.html']['publication_timestamp'], 'The published instant is unchanged.');
$assert('2025-02-09T23:17:21-05:00' === $local($plan), 'The day shown beside the title is the local day, got ' . json_encode($local($plan)));
$assert(!isset($plan['by_source']['one.html']['publication_local_time']), 'A day that is already the UTC day needs no offset.');
foreach (array('one.html', 'two.html') as $source) {
    $page = $plan['by_source'][$source];
    $assert(!str_contains($page['canonical_block_markup'], 'February 2025') && !str_contains($page['canonical_block_markup'], 'wp:post-date'), $source . ' leaves its byline to the template.');
    $assert('single' === ($page['route_template'] ?? 'single'), $source . ' uses the shared single template.');
}
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
$assert(str_contains($single, '<!-- wp:post-title') && str_contains($single, '<!-- wp:post-date ') && str_contains($single, 'column'), 'The template owns the column, the title and the date.');

$ahead = $compile(array('one' => $one, 'two' => $two('2025-02-10T20:30:00Z', '11 February 2025')));
$assert('2025-02-11T00:30:00+04:00' === $local($ahead), 'A day ahead of UTC reads as an eastern offset.');

foreach (array(
    'a day no offset reaches' => $two('2025-02-10T04:17:21Z', '7 February 2025'),
    'a day beyond the western offsets' => $two('2025-02-10T13:00:00Z', '9 February 2025'),
    'an instant with its own offset' => $two('2025-02-10T04:17:21+01:00', '9 February 2025'),
    'a date-only publication' => $two('2025-02-10', '9 February 2025'),
    'a date away from the title' => $two('2025-02-10T04:17:21Z', 'By the editors', '<p>9 February 2025</p>'),
) as $case => $post) {
    $value = $local($compile(array('one' => $one, 'two' => $post)));
    $assert(null === $value || str_ends_with($value, '+01:00'), $case . ' proves no local day, got ' . json_encode($value));
}
fwrite(STDOUT, "post-date-shown-local-day: ok\n");
