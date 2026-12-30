<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ArchiveEntities;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TaxonomyProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// #7463: a blog's whole tag vocabulary fits the plan, and a larger one loses
// its least-used tags instead of failing the import.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$code = 'wordpress_site_plan_taxonomy_terms_exceed_bound';
$names = static fn(string $prefix, int $count): array => array_map(static fn(int $i): string => $prefix . $i, range(1, $count));
/**
 * @param array<string,array{0:list<string>,1?:list<string>}> $posts Tags by post: in its content record, then in its own tag links.
 * @param list<string> $archives Tags with a declared archive.
 */
$compile = static function (array $posts, array $archives = array()): array {
    $page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title></head><body><main>' . $body . '</main></body></html>';
    $files = array(array('path' => 'index.html', 'content' => $page('Home', '<h1>Home</h1>')));
    foreach ($posts as $post => $tags) {
        $links = '';
        foreach ($tags[1] ?? array() as $tag) $links .= '<a href="/tag/' . $tag . '/" rel="tag">' . $tag . '</a> ';
        $files[] = array('path' => $post . '.html', 'metadata' => array('post_type' => 'post', 'declared_content' => array('terms' => $tags[0])), 'content' => $page($post, '<article><h1>' . $post . '</h1><p>Body.</p><div>' . $links . '</div></article>'));
    }
    foreach ($archives as $tag) $files[] = array('path' => 'tag/' . $tag . '.html', 'metadata' => array('route_path' => '/tag/' . $tag, 'declared_content' => array('term_archive' => array('name' => $tag))), 'content' => $page($tag, '<h1>' . $tag . '</h1>'));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? null;
    if (!is_array($plan)) throw new RuntimeException('The plan must compile: ' . json_encode(array_slice($result['diagnostics'] ?? array(), 0, 5)));
    WordPressSitePlan::assertValid($plan);
    return $plan;
};

// Two posts carry 1,000 distinct tags. A content record holds 256 tags per
// post, so each post names the rest in its own tag links.
$posts = array();
foreach (array('one', 'two') as $post) $posts[$post] = array($names($post . '-record-', 256), $names($post . '-link-', 244));
$plan = $compile($posts);
$expected = array();
foreach ($posts as $post => $tags) foreach (array_merge(...$tags) as $tag) $expected[$tag] = array($post . '.html');
$actual = array_column($plan['taxonomy_entities'], 'membership_source_paths', 'slug');
ksort($expected);
ksort($actual);
$assert(1000 === count($actual) && $expected === $actual, 'Two posts keep all 1,000 tags: ' . count($actual));
$assert(!in_array($code, array_column($plan['diagnostics'], 'code'), true), 'A plan within the bound reports no omission.');

// Above the bound, the archived and shared tags survive although they come
// last by name and, for the archived one, by use.
$posts = array();
for ($i = 1; $i <= 41; ++$i) $posts['post-' . $i] = array($names('tag-' . $i . '-', 250));
$posts['post-40'][0][] = 'zz-archived';
$posts['post-40'][0][] = 'zz-shared';
$posts['post-41'][0][] = 'zz-shared';
$plan = $compile($posts, array('zz-archived'));
$kept = array_column($plan['taxonomy_entities'], null, 'slug');
$assert(ArchiveEntities::MAX_TERMS === count($kept) && 10000 === count($kept), 'The plan is filled to its bound: ' . count($kept));
$assert(isset($kept['zz-archived']['archive']) && array('post-40.html') === $kept['zz-archived']['membership_source_paths'], 'An archived tag is kept first.');
$assert(array('post-40.html', 'post-41.html') === ($kept['zz-shared']['membership_source_paths'] ?? null), 'The most-used tag is kept next.');
$reported = array_values(array_filter($plan['diagnostics'], static fn(array $row): bool => $code === $row['code']));
$assert(1 === count($reported) && 'warning' === $reported[0]['severity'] && str_starts_with($reported[0]['message'], '252 of 10252 '), 'One warning counts the omitted tags: ' . json_encode($reported));

// Selection is independent of input order, and a child category never
// outlives an ancestor.
$term = static fn(string $taxonomy, string $slug, int $uses, array $more = array()): array => array('kind' => 'taxonomy_term', 'taxonomy' => $taxonomy, 'slug' => $slug, 'membership_source_paths' => 0 === $uses ? array() : array_map('strval', range(1, $uses))) + $more;
$entities = array($term('category', 'parent', 0, array('archive' => array())), $term('category', 'child', 9, array('archive' => array(), 'parent' => 'parent')), array('kind' => 'author', 'slug' => 'ada'));
for ($i = 0; $i < 9999; ++$i) $entities[] = $term('category', 'c' . $i, 1, array('archive' => array()));
$select = static function (array $entities): array {
    $slugs = array_column(TaxonomyProjection::withinTermBound(array('entities' => $entities, 'diagnostics' => array()))['entities'], 'slug');
    sort($slugs, SORT_STRING);
    return $slugs;
};
$slugs = $select($entities);
$assert($slugs === $select(array_reverse($entities)), 'The kept set does not depend on input order.');
$assert(10001 === count($slugs) && array() === array_diff(array('parent', 'child', 'ada'), $slugs), 'A kept child keeps its unused parent, and authors do not count.');

// The validator still rejects a plan the projection could not have produced.
$extra = array('slug' => 'one-more', 'name' => 'one more') + $kept['zz-shared'];
$first = $plan['taxonomy_entities'][0];
foreach (array('over the bound' => array_merge($plan['taxonomy_entities'], array($extra)), 'repeated term' => array($first, $first), 'nameless term' => array(array('name' => '') + $first)) as $case => $malformed) {
    try {
        ArchiveEntities::assertTerms($malformed, array_column($plan['pages'], null, 'source_path'));
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('assertTerms accepts a malformed plan: ' . $case);
}
echo "taxonomy term bound: ok\n";
