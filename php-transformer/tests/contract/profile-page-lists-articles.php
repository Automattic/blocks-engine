<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

/*
 * A schema.org ProfilePage lists its person's articles in `hasPart`. Their
 * dates are the articles', so the profile is a page and not another post.
 */
$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) throw new RuntimeException($message . (null === $context ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES))); };
$article = static fn(string $slug, string $date): array => array('@type' => 'Article', 'headline' => $slug, 'url' => 'https://example-bakery.test/post/' . $slug, 'datePublished' => $date);
$profile = static fn(array $parts): array => array('@context' => 'https://schema.org', '@type' => 'ProfilePage', 'dateCreated' => '2024-01-05T08:00:00.000Z', 'mainEntity' => array('@type' => 'Person', 'name' => 'Baker'), 'hasPart' => $parts);
$document = static fn(string $title, array $schema, string $class = ''): string => '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">' . json_encode($schema) . '</script></head><body class="' . $class . '"><main><h1>' . $title . '</h1><p>Text of ' . $title . '.</p></main></body></html>';
$rye = $article('rye', '2024-03-02T10:30:00.000Z');
$oat = $article('oat', '2024-04-06T10:30:00.000Z');
$documents = array(
    'post/rye' => $document('Rye', $rye),
    'post/oat' => $document('Oat', $oat + array('author' => $profile(array()))),
    'profile/baker/profile' => $document('Baker', $profile(array($rye, $oat))),
    'profile/miller/profile' => $document('Miller', $profile(array($oat))),
    // An article beside the profile is the document's own.
    'post/spelt' => $document('Spelt', array('@graph' => array($article('spelt', '2024-05-04T10:30:00.000Z'), $profile(array())))),
    // WordPress names this one a post: the listed articles do not date it.
    'classed' => $document('Classed', $profile(array($rye)), 'single-post postid-7'),
);
$files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1></main></body></html>'));
foreach ($documents as $path => $html) $files[] = array('path' => $path . '/index.html', 'content' => $html);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$pages = array_column($plan['pages'], null, 'source_path');

foreach (array('baker', 'miller') as $person) {
    $page = $pages['profile/' . $person . '/profile/index.html'];
    $assert('page' === $page['post_type'] && !isset($page['publication_timestamp']), 'A profile is an undated page: ' . $person, $page['content_decision']);
    $assert(array(array('source' => 'json-ld:ProfilePage')) === $page['content_decision']['evidence'], 'The decision names the profile: ' . $person, $page['content_decision']);
}
foreach (array('rye' => '2024-03-02', 'oat' => '2024-04-06', 'spelt' => '2024-05-04') as $slug => $day) {
    $page = $pages['post/' . $slug . '/index.html'];
    $assert('post' === $page['post_type'] && $day . 'T10:30:00Z' === ($page['publication_timestamp'] ?? null), 'An article stays a post with its own date: ' . $slug, $page['content_decision']);
}
$assert('post' === $pages['classed/index.html']['post_type'] && !isset($pages['classed/index.html']['publication_timestamp']), 'A known post is not dated by the articles it lists.', $pages['classed/index.html']['content_decision']);
fwrite(STDOUT, "profile-page-lists-articles: ok\n");
