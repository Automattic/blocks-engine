<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/*
 * WordPress names a singular view's post type in its body classes: `page` with
 * `page-id-N`, `single-post` with `postid-N`. That outranks schema markup, and
 * an explicit declaration outranks it.
 */
$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) throw new RuntimeException($message . (null === $context ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES))); };
$published = '2024-12-13T21:24:36Z';
$schema = static fn(string $type, string $date = '2024-12-13T21:24:36+00:00'): string => '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@graph' => array(array('@type' => $type) + ('' === $date ? array() : array('datePublished' => $date))))) . '</script>';
$document = static fn(string $title, string $class, string $head = '', string $body = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $head . '</head><body' . ('' === $class ? '' : ' class="' . $class . '"') . '><main><h1>' . $title . '</h1>' . $body . '<p>Text of ' . $title . '.</p></main></body></html>';
$compile = static function (array $documents, array $metadata = array(), string $home = '') use ($document): array {
    $files = array(array('path' => 'index.html', 'content' => '' === $home ? $document('Home', '') : $home));
    foreach ($documents as $path => $html) $files[] = array('path' => $path . '/index.html', 'content' => $html) + (isset($metadata[$path]) ? array('metadata' => $metadata[$path]) : array());
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $pages = array();
    foreach ($plan['pages'] as $page) $pages[preg_replace('~/?index\.html$~', '', $page['source_path'])] = $page;
    return $pages;
};
$sources = static fn(array $page): array => array_column($page['content_decision']['evidence'], 'source');
$article = $schema('Article');
$pageClass = 'rtl wp-singular page-template page page-id-348';
$postClass = 'wp-singular single single-post postid-77 single-format-standard';

$pages = $compile(array(
    'rates' => $document('Rates', $pageClass, $article),
    'story' => $document('Story', $postClass, $article),
    'plain-story' => $document('Plain story', $postClass),
    'web-story' => $document('Web story', $postClass, '<meta property="article:published_time" content="2024-12-13T21:24:36+00:00">' . $schema('WebPage', '')),
    'shown-story' => $document('Shown story', $postClass, '', '<span class="post-date">March 26, 2024</span>'),
    'unclassed' => $document('Unclassed', '', $article),
    'lone-page' => $document('Lone page', 'page', $article),
    'lone-id' => $document('Lone id', 'page-id-9', $article),
    'bad-id' => $document('Bad id', 'page page-id-9x', $article),
    'lone-single' => $document('Lone single', 'single-post'),
    'declared-post' => $document('Declared post', $pageClass, $article),
    'declared-page' => $document('Declared page', $postClass, $article),
    'archive-view' => $document('Archive view', 'archive category category-news', $article),
    'blog-view' => $document('Blog view', 'blog', $schema('CollectionPage', '')),
), array('declared-post' => array('post_type' => 'post'), 'declared-page' => array('post_type' => 'page')));

$assert('page' === $pages['rates']['post_type'], 'page-id decides page over a dated Article.', $pages['rates']['content_decision']);
$assert('inferred' === $pages['rates']['content_decision']['state'] && 'body-class:page-id' === $sources($pages['rates'])[0], 'The page decision names the body classes.', $pages['rates']['content_decision']);
$assert($published === ($pages['rates']['publication_timestamp'] ?? null), 'The page keeps its publication date.');
foreach (array('story', 'plain-story', 'web-story', 'shown-story') as $path) $assert('post' === $pages[$path]['post_type'] && in_array('body-class:postid', $sources($pages[$path]), true), 'postid decides post: ' . $path, $pages[$path]['content_decision']);
foreach (array('story', 'web-story') as $path) $assert($published === ($pages[$path]['publication_timestamp'] ?? null), 'The post keeps its date: ' . $path, $pages[$path]['content_decision']);
$assert('2024-03-26T00:00:00Z' === ($pages['shown-story']['publication_timestamp'] ?? null), 'A known post takes the only date it shows.');
$expected = array(array('source' => 'json-ld:Article', 'publication_timestamp' => $published));
foreach (array('unclassed', 'lone-page', 'lone-id', 'bad-id', 'archive-view') as $path) $assert('post' === $pages[$path]['post_type'] && $expected === $pages[$path]['content_decision']['evidence'], 'Without a full pair the inference is unchanged: ' . $path, $pages[$path]['content_decision']);
$assert('page' === $pages['lone-single']['post_type'] && 'defaulted' === $pages['lone-single']['content_decision']['state'], 'A lone single-post class decides nothing.');
$assert(array('json-ld:CollectionPage') === $sources($pages['blog-view']), 'A posts index keeps its inference.');
foreach (array('declared-post' => 'post', 'declared-page' => 'page') as $path => $type) {
    $decision = $pages[$path]['content_decision'];
    $assert($type === $pages[$path]['post_type'] && 'declared' === $decision['state'] && $expected === $decision['evidence'], 'An explicit declaration wins: ' . $path, $decision);
}

// The entry document is the static front page, so it stays a page.
$assert('page' === $compile(array('about' => $document('About', $pageClass)), array(), $document('Home', $postClass, $article))['']['post_type'], 'The entry document stays a page.');

// Two dated siblings make their parent a listing; a page is not one of them.
$dated = static fn(string $title, string $class, string $day): string => $document($title, $class, '', '<span class="post-date">' . $day . '</span>');
$one = array('guides/one' => $dated('One', '', 'March 26, 2024'));
$assert('post' === $compile($one + array('guides/two' => $dated('Two', '', 'April 8, 2024')))['guides/one']['post_type'], 'Two dated siblings prove a listing.');
$pages = $compile($one + array('guides/two' => $dated('Two', $pageClass, 'April 8, 2024')));
$assert('page' === $pages['guides/one']['post_type'] && 'page' === $pages['guides/two']['post_type'], 'A page does not vote for a listing.', $pages['guides/one']['content_decision']);

// Unmarked dates need variation across sibling posts; a page adds none.
$slot = static fn(string $title, string $class, string $day): string => $document($title, $class, $schema('BlogPosting', ''), '<p id="stamp">' . $day . '</p>');
$one = array('notes/one' => $slot('One', '', 'March 26, 2024'));
$assert('2024-03-26T00:00:00Z' === ($compile($one + array('notes/two' => $slot('Two', '', 'April 8, 2024')))['notes/one']['publication_timestamp'] ?? null), 'Varying sibling slots date a post.');
$assert(!isset($compile($one + array('notes/two' => $slot('Two', $pageClass, 'April 8, 2024')))['notes/one']['publication_timestamp']), 'A page does not vote for a date slot.');

// Dated permalinks: a page's dated route is no vote, and a known post is
// never turned into a page by the site's permalink pattern.
$meta = '<meta property="article:published_time" content="2024-04-23T12:00:00+00:00">';
$candidate = array('books' => $document('Books', '', $meta));
$routes = static fn(string $class): array => array('2024/04/23/one' => $document('One', $class, $meta), '2024/04/24/two' => $document('Two', $class, $meta));
$assert('page' === $compile($candidate + $routes(''))['books']['post_type'], 'Dated posts make a meta-only document a page.');
$assert('post' === $compile($candidate + $routes($pageClass))['books']['post_type'], 'Pages do not vote for a dated permalink pattern.');
$assert('post' === $compile(array('books' => $document('Books', $postClass, $meta)) + $routes(''))['books']['post_type'], 'A known post stays a post on a dated site.');
fwrite(STDOUT, "body-class-post-type: ok\n");
