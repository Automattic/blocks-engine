<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compileTitle = static function (string $head, string $heading): string {
    $files = array(
        array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Site</title></head><body><p>Welcome</p></body></html>'),
        array('path' => 'post/index.html', 'content' => '<!doctype html><html><head>' . $head . '</head><body><article><h1>' . $heading . '</h1></article></body></html>', 'metadata' => array('post_type' => 'post')),
    );
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['pages'], 'title', 'source_path')['post/index.html'];
};
$article = static fn(string $headline): string => '<script type="application/ld+json">' . json_encode(array('@type' => 'BlogPosting', 'mainEntityOfPage' => array('@id' => '/post/'), 'headline' => $headline)) . '</script>';

foreach ( array(
    // A body H1 that contradicts the page's own article headline is content.
    array('<title>Real Title</title>' . $article('Real Title'), '<p>Intro paragraph</p>', 'Real Title'),
    // A visible H1 still names the post over a different SEO title.
    array('<title>SEO Title | Site</title>', 'Visible Headline', 'Visible Headline'),
    array('<title>SEO Title | Site</title>' . $article('Visible Headline'), 'Visible Headline', 'Visible Headline'),
) as [$head, $heading, $expected] ) {
    $title = $compileTitle($head, $heading);
    if ($expected !== $title) throw new RuntimeException("Expected post title {$expected}, got {$title}.");
}

// #9588: peers whose H1 names the post show where this site prints its titles.
// The page under test is `seo`; every other post is a peer.
$compilePosts = static function (array $posts): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Site</title></head><body><p>Welcome</p></body></html>'));
    foreach ($posts as $slug => [$title, $headline, $article]) {
        $jsonLd = null === $headline ? '' : '<script type="application/ld+json">' . json_encode(array('@type' => 'BlogPosting', 'mainEntityOfPage' => array('@id' => "/{$slug}/"), 'headline' => $headline)) . '</script>';
        $files[] = array('path' => "{$slug}/index.html", 'content' => "<!doctype html><html><head><title>{$title}</title>{$jsonLd}</head><body><header><p>Site</p></header><main>{$article}</main><footer><p>Footer</p></footer></body></html>", 'metadata' => array('post_type' => 'post'));
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$titled = static fn(int $id, string $h1, string $category = 'news'): string => "<article id=\"post-{$id}\" class=\"post-{$id} post category-{$category}\"><div class=\"entry-header\"><h1 class=\"entry-title\">{$h1}</h1></div><div class=\"entry-content\"><p>Body {$id}.</p><p>More {$id}.</p></div></article>";
$stray = '<article id="post-9" class="post-9 post category-news"><div class="entry-header"><p>Kicker</p></div><div class="entry-content"><p>Body 9.</p><h1 class="entry-title">Stray</h1><p>More 9.</p></div></article>';
$peers = array(
    'one' => array('First Post | Site', null, $titled(1, 'First Post')),
    'two' => array('Second Post | Site', 'Second Post', $titled(2, 'Second Post', 'events')),
    'three' => array('Third Post | Site', null, $titled(3, 'Third Post')),
);
$flat = static fn(string $body): string => "<article>{$body}</article>";
$flatPeers = array('one' => array('First Post', null, $flat('<h1>First Post</h1><p>One.</p>')), 'two' => array('Second Post', null, $flat('<h1>Second Post</h1><p>Two.</p>')));
$titleOf = static fn(array $plan): string => array_column($plan['pages'], 'title', 'source_path')['seo/index.html'];

foreach (array(
    'a headline repeating the title yields to an H1 in the title place' => array($peers, array('SEO Title | Site', 'SEO Title | Site', $titled(9, 'Visible Title', 'guides')), 'Visible Title'),
    'a headline equal to the title without its site name only repeats it' => array($peers, array('SEO Title | Site', 'SEO Title', $titled(9, 'Visible Title')), 'Visible Title'),
    'an encoded headline still repeats the title' => array($peers, array('SEO &amp; Title', 'SEO &amp; Title', $titled(9, 'Visible Title')), 'Visible Title'),
    'a stray H1 in the article body is content' => array($peers, array('Real Title', 'Real Title', $stray), 'Real Title'),
    'a stray H1 below the text of a flat article is content' => array($flatPeers, array('Real Title', 'Real Title', $flat('<p>Intro.</p><h1>Stray</h1><p>More.</p>')), 'Real Title'),
    'a headline that differs from the title overrules the H1' => array($peers, array('SEO Title | Site', 'Article Headline', $titled(9, 'Visible Title')), 'Article Headline'),
    'a headline that drops more than the site name differs' => array($peers, array('Real Title - Part Two', 'Real Title', $titled(9, 'Visible Title')), 'Real Title'),
    'without peers the headline overrules the H1' => array(array(), array('Real Title', 'Real Title', $titled(9, 'Visible Title')), 'Real Title'),
    'posts whose own headline conflicts are no peers' => array(array('one' => array('Other Title', 'Other Title', $titled(1, 'Other H1'))), array('Real Title', 'Real Title', $titled(9, 'Visible Title')), 'Real Title'),
) as $case => [$others, $post, $expected]) {
    $title = $titleOf($compilePosts(array('seo' => $post) + $others));
    if ($expected !== $title) throw new RuntimeException("{$case}: expected {$expected}, got {$title}.");
}

// The recovered title joins the peers' template instead of staying in content.
// Peers that differ in wrapper ids, classes or labels do not share a template at all, so use a plain wrapper.
$plan = $compilePosts(array_map(
    static fn(array $post): array => array($post[0], $post[1], preg_replace('~<article [^>]*>(.*)</article>~', '<div class="post">$1</div>', $post[2])),
    array('seo' => array('SEO Title | Site', 'SEO Title | Site', $titled(9, 'Visible Title'))) + $peers
));
$singles = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
if (1 !== count($singles) || !str_contains($singles[0]['canonical_block_markup'], '<!-- wp:post-title')) throw new RuntimeException('Expected one single template with the post title.');
foreach ($plan['pages'] as $page) {
    if ('post' !== ($page['post_type'] ?? null)) continue;
    if ($singles[0]['slug'] !== ($page['route_template'] ?? 'single')) throw new RuntimeException("Expected {$page['source_path']} to use the shared template.");
    if (preg_match('/<h1|wp:post-title|Visible Title/', $page['canonical_block_markup'])) throw new RuntimeException("Expected no title in the content of {$page['source_path']}.");
}
