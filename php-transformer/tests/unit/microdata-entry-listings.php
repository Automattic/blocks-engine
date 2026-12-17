<?php
declare(strict_types=1);

// Listings of schema.org article microdata items are not articles: a month
// route that lists dated items is a native date archive, and any other route
// that lists several items is a page, never a post dated at import time.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$item = static fn(string $slug, string $title, string $extra = ''): string => '<div class="entry" itemscope itemtype="http://schema.org/BlogPosting">' . $extra
    . '<h3 itemprop="name"><a href="/2024/03/' . $slug . '.html">' . $title . '</a></h3>'
    . '<div itemprop="articleBody"><p>Opening lines of ' . $title . '.</p><a href="/2024/03/' . $slug . '.html#more">Read more</a></div>'
    . '<a href="/search/label/walks/index.html" rel="tag">walks</a></div>';
$dayHeadings = '<h2 class="date-header"><span>Saturday, March 9, 2024</span></h2>' . $item('second-walk', 'Second walk')
    . '<h2 class="date-header"><span>Friday, March 8, 2024</span></h2>' . $item('first-walk', 'First walk') . $item('rainy-walk', 'Rainy walk');
$published = $item('second-walk', 'Second walk', '<meta itemprop="datePublished" content="2024-03-09T10:00:00Z">')
    . $item('first-walk', 'First walk', '<meta itemprop="datePublished" content="2024-03-08T10:00:00Z">')
    . $item('rainy-walk', 'Rainy walk', '<meta itemprop="datePublished" content="2024-03-08T09:00:00Z">');
$undated = $item('second-walk', 'Second walk') . $item('first-walk', 'First walk') . $item('rainy-walk', 'Rainy walk');
$shell = static fn(string $listing): string => '<html><head><title>Walking notes: March 2024</title><link rel="alternate" type="application/atom+xml" href="/feeds/posts/default"></head>'
    . '<body><header><h1><a href="/">Walking notes</a></h1></header><main><div class="posts">' . $listing . '</div></main></body></html>';
$post = static fn(string $title, string $date, string $extra = ''): string => '<html><head><title>' . $title . '</title><link rel="alternate" type="application/atom+xml" href="/feeds/posts/default"></head>'
    . '<body><main><div itemscope itemtype="http://schema.org/BlogPosting"><h3 itemprop="name">' . $title . '</h3><time datetime="' . $date . '">' . substr($date, 0, 10) . '</time><div itemprop="articleBody"><p>The whole of ' . $title . '.</p></div></div>' . $extra . '</main></body></html>';
// An entry page with related items keeps its own article, so it stays a post.
$related = '<aside>' . $item('first-walk', 'First walk') . $item('rainy-walk', 'Rainy walk') . '</aside>';

foreach (array(
    'day headings' => array($dayHeadings, true),
    'microdata datePublished' => array($published, true),
    'undated items' => array($undated, false),
) as $name => [$listing, $native]) {
    $files = array(
        'index.html' => '<main><h1>Home</h1><a href="/2024/03/index.html">March 2024</a><a href="/search/index.html">All posts</a></main>',
        '2024/03/index.html' => $shell($listing),
        'search/index.html' => $shell($dayHeadings),
        '2024/03/first-walk.html' => $post('First walk', '2024-03-08T08:00:00Z'),
        '2024/03/rainy-walk.html' => $post('Rainy walk', '2024-03-08T09:00:00Z'),
        '2024/03/second-walk.html' => $post('Second walk', '2024-03-09T10:00:00Z', $related),
    );
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($compiled);
    WordPressSitePlan::assertValid($plan);
    $pages = array_column($plan['pages'], null, 'source_path');
    $assert($native === !isset($pages['2024/03/index.html']), "{$name}: only a dated month listing is a native date archive");
    $assert($native === (array('/2024/03') === array_map(static fn(array $declaration): string => $declaration['archive']['source_route'], $plan['date_archives'])), "{$name}: the month listing is declared as a date archive");
    if (!$native) $assert('page' === $pages['2024/03/index.html']['post_type'], "{$name}: an undated month listing is a page, not a post");
    $assert('page' === $pages['search/index.html']['post_type'], "{$name}: a listing of several items is a page, not a post");
    foreach (array('first-walk', 'rainy-walk', 'second-walk') as $slug) $assert('post' === $pages["2024/03/{$slug}.html"]['post_type'], "{$name}: entry {$slug} remains a post");
}

// Entries whose own article is not a microdata item keep their post decision
// beside a block of related microdata items.
$aside = '<aside>' . $item('first-walk', 'First walk') . $item('rainy-walk', 'Rainy walk') . '</aside>';
foreach (array(
    'json-ld article' => '<html><head><title>Hill walk</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"Hill walk"}</script></head><body><main><h1>Hill walk</h1><p>The whole hill walk.</p>' . $aside . '</main></body></html>',
    'published meta' => '<html><head><title>Hill walk</title><meta property="article:published_time" content="2024-03-10T10:00:00Z"></head><body><main><h1>Hill walk</h1><p>The whole hill walk.</p>' . $aside . '</main></body></html>',
) as $name => $html) {
    $files = array(
        'index.html' => '<main><h1>Home</h1><a href="/walks/hill-walk/index.html">Hill walk</a><a href="/walks/lake-walk/index.html">Lake walk</a></main>',
        'walks/hill-walk/index.html' => $html,
        'walks/lake-walk/index.html' => $post('Lake walk', '2024-03-11T10:00:00Z'),
        '2024/03/first-walk.html' => $post('First walk', '2024-03-08T08:00:00Z'),
        '2024/03/rainy-walk.html' => $post('Rainy walk', '2024-03-08T09:00:00Z'),
    );
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $pages = array_column((new WordPressSitePlan())->fromCompilerResult($compiled)['pages'], null, 'source_path');
    $assert('post' === $pages['walks/hill-walk/index.html']['post_type'], "{$name}: a post with related microdata items remains a post");
}

fwrite(STDOUT, "microdata entry listings tests: passed\n");
