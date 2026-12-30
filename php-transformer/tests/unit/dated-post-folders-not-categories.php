<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A blog can date its permalinks below its own folder (/journal/2020/1/3/post),
// with unpadded months and days. The day folder is a date archive, not a category.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$post = static fn(string $title, string $date): string => '<meta property="article:published_time" content="' . $date . 'T12:00:00Z"><main><article><h1>' . $title . '</h1><p>' . $title . ' body.</p></article></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main><p>Home</p></main>',
    'journal/2020/1/3/first/index.html' => $post('First', '2020-01-03'),
    'journal/2020/1/3/second/index.html' => $post('Second', '2020-01-03'),
    'journal/2021/11/24/third/index.html' => $post('Third', '2021-11-24'),
    'journal/2022/03/09/fourth/index.html' => $post('Fourth', '2022-03-09'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$pages = array_column($plan['pages'], 'post_type', 'source_path');
$assert('post' === ($pages['journal/2020/1/3/first/index.html'] ?? null) && 'post' === ($pages['journal/2022/03/09/fourth/index.html'] ?? null), 'Dated entries stay posts.');
$categories = array_values(array_filter($plan['taxonomy_entities'], static fn(array $entity): bool => 'category' === ($entity['taxonomy'] ?? null)));
$assert(array() === $categories, 'Date folders below a blog folder must not become categories: ' . json_encode(array_column($categories, 'slug')));

echo "dated-post-folders-not-categories: ok\n";
