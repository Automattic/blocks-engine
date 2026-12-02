<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Each entry shows the two newest other entries in the same tag.
$titles = array('oak' => 'Oak notes', 'elm' => 'Elm notes', 'ash' => 'Ash notes', 'maple' => 'Maple notes');
$archive = '';
foreach ($titles as $slug => $title) {
    $archive .= '<li><a href="/journal/' . $slug . '/">' . $title . '</a></li>';
}
$header = '<header><p>Tree Journal</p></header>';
$footer = '<footer><p>End of journal</p></footer>';
$files = array(array('path' => 'index.html', 'content' => '<html><body>' . $header . '<main><h1>Tree Journal</h1><ul>' . $archive . '</ul></main>' . $footer . '</body></html>'));
foreach (array_keys($titles) as $i => $slug) {
    $title = $titles[$slug];
    $date = sprintf('2024-04-%02d', $i + 1);
    $peers = array_slice(array_diff(array_reverse(array_keys($titles)), array($slug)), 0, 2);
    $items = '';
    foreach ($peers as $peer) {
        $items .= '<li><a href="/journal/' . $peer . '/">' . $titles[$peer] . '</a></li>';
    }
    $html = <<<HTML
<!doctype html><html><head><title>{$title}</title></head><body>{$header}<main class="site-main"><article class="post">
<h1 class="post-title">{$title}</h1><p class="post-date"><time datetime="{$date}">{$date}</time></p>
<div class="post-body"><p>Observations about {$slug} trees.</p><p>A second note about {$slug} leaves.</p><p>A final note about {$slug} bark.</p></div>
<div class="related"><h3>Related Posts</h3><ul class="related-list">{$items}</ul></div>
</article></main>{$footer}</body></html>
HTML;
    $files[] = array(
        'path' => 'journal/' . $slug . '/index.html',
        'content' => $html,
        'metadata' => array(
            'post_type' => 'post',
            'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => $date . 'T00:00:00Z', 'terms' => array('Trees')),
        ),
    );
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$posts = array_values(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)));
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$single = $templates['single'] ?? '';
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(count($titles) === count($posts), 'All entries are projected as posts');
$assert(1 === preg_match_all('~<!-- wp:query (\{[^\n]*\}) -->~', $single, $matches), 'The shared single template has one related query');
$query = json_decode($matches[1][0], true, 512, JSON_THROW_ON_ERROR)['query'];
$assert(2 === $query['perPage'] && 'date' === $query['orderBy'] && 'desc' === $query['order'], 'The query selects the two newest entries');
$assert(true === ($query['excludeCurrent'] ?? null), 'The related query excludes the current post');
$assert(array('include' => array('post_tag' => array('{{wordpress-site-plan:term:post_tag:trees}}'))) === ($query['taxQuery'] ?? null), 'The related query stays scoped to the Trees tag');
$assert(str_contains($single, '>Related Posts</h3>'), 'The template retains the related section heading');
$assert(1 === preg_match('~<!-- wp:post-template\b.*?<!-- wp:post-title \{"isLink":true\} /-->.*?<!-- /wp:post-template -->~s', $single), 'The loop renders linked post titles dynamically');
foreach ($posts as $post) {
    $assert('single' === ($post['route_template'] ?? 'single'), 'All posts use the shared single template');
    $body = $post['canonical_block_markup'];
    $assert(str_contains($body, 'Observations about') && !str_contains($body, 'Related Posts') && !str_contains($body, '<!-- wp:query'), 'Post bodies retain their prose, not the related section');
}
echo "post-chrome-shared-related-query: passed\n";
