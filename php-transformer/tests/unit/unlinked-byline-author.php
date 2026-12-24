<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A byline that prints its author without a link renders the post's author
// when the page's own metadata names the same person.
$jsonLd = static fn(string $author): string => '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebSite', 'name' => 'Journal'),
    array('@type' => 'Person', '@id' => '/#author', 'name' => $author),
    array('@type' => 'BlogPosting', 'headline' => 'Post', 'author' => array('@id' => '/#author')),
))) . '</script>';
$meta = static fn(string $author): string => '<meta name="author" content="' . $author . '">';
$compile = static function (array $posts, callable $evidence, string $label = 'بقلم: ', string $aside = ''): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Journal</title></head><body><header class="site-header"><p>Shared header</p></header><main><h1>Journal</h1><p><a href="/a.html">A</a></p></main></body></html>'));
    foreach ($posts as $slug => $author) {
        $files[] = array('path' => $slug . '.jpg', 'content_base64' => base64_encode('image-' . $slug), 'mime_type' => 'image/jpeg');
        $day = 11 + ord($slug) - ord('a');
        $files[] = array(
            'path' => $slug . '.html',
            'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => 'Post ' . $slug, 'slug' => $slug, 'published' => '2026-03-' . $day . 'T00:00:00Z')),
            'content' => '<!doctype html><html><head><title>Post ' . $slug . '</title>' . $evidence($author) . '<style>.post-meta{font-size:14px}.post-author{color:#aa3300;font-weight:700}</style></head><body><header class="site-header"><p>Shared header</p></header><main><article><h1>Post ' . $slug . '</h1>'
                . '<div class="post-meta"><span class="post-author"> ' . $label . $author . ' </span> | <span class="post-date"> مارس ' . $day . ', 2026 </span></div>'
                . '<figure class="featured"><img src="/' . $slug . '.jpg" alt=""></figure>'
                . '<div class="entry-content"><p>' . $slug . ' body one.</p><p>' . $slug . ' thanks ' . $author . ' for the notes.</p></div></article>' . $aside . '</main><footer><p>Footer</p></footer></body></html>',
        );
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$failures = array();
$check = static function (bool $holds, string $message) use (&$failures): void {
    if (!$holds) $failures[] = $message;
};
$singles = static fn(array $plan): array => array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
$posts = array('a' => 'TranslationS', 'b' => 'TranslationS', 'c' => 'Noor Translation');
$plan = $compile($posts, $jsonLd);
$authorsOf = static fn(array $plan): array => array_column($plan['author_entities'], 'membership_source_paths', 'name');
$expected = array('TranslationS' => array('a.html', 'b.html'), 'Noor Translation' => array('c.html'));

$single = $singles($plan);
$markup = $single[0]['canonical_block_markup'] ?? '';
$check(1 === count($single), 'Posts by two authors share one single template.');
$check(str_contains($markup, '<!-- wp:post-featured-image {"isLink":false'), 'An image the source does not link gains no link.');
$check(str_contains($markup, ' بقلم: </mark>') && str_contains($markup, '<p>  | </p>'), 'The label and separator stay in the template.');
$check(1 === preg_match('/<!-- wp:post-author-name (\{.*?\}) \/-->.*<!-- wp:post-date .*<!-- wp:post-featured-image /s', $markup, $block), 'The template renders the author, the date and the featured image after them.');
$attrs = json_decode($block[1] ?? '', true) ?: array();
$check(!isset($attrs['isLink']), 'An author the source does not link stays unlinked.');
$check('700' === ($attrs['style']['typography']['fontWeight'] ?? null) && 'primary' === ($attrs['textColor'] ?? null) && str_contains($attrs['className'] ?? '', 'post-author'), 'The author keeps its source paint and class.');
$check($expected === $authorsOf($plan), 'Each post carries its own author.');
foreach ($posts as $slug => $author) {
    $page = array_column($plan['pages'], null, 'source_path')[$slug . '.html'];
    $check(!str_contains($markup, $author) && 1 === substr_count($page['canonical_block_markup'], $author), $slug . ': only prose still names the author.');
    $check(str_contains($page['canonical_block_markup'], 'thanks ' . $author . ' for'), $slug . ': prose that mentions the author stays literal.');
    $check(!str_contains($page['canonical_block_markup'], 'post-meta'), $slug . ': the byline is not stored in the content.');
}

$plan = $compile($posts, $meta, 'By ');
$check(1 === count($singles($plan)) && $expected === $authorsOf($plan), 'The author meta tag is the same proof.');

// A site's JSON-LD may name its organization on every post while the share
// card names the writer.
$cardOf = static fn(string ...$pairs): string => implode('', array_map(static fn(int $index, string $value): string => '<meta name="twitter:label' . ($index + 1) . '" content="Label"><meta name="twitter:data' . ($index + 1) . '" content="' . $value . '">', array_keys($pairs), $pairs));
$plan = $compile($posts, static fn(string $author): string => $jsonLd('Site Owner') . $cardOf($author, '6 minutes'));
$check(1 === count($singles($plan)) && $expected === $authorsOf($plan), 'The share card names the author its byline prints.');

// A name outside the post's own byline proves nothing about the post.
$card = '<section><h2>Related</h2><p>By Site Owner</p></section>';
foreach (array(
    'no author evidence' => array(static fn(string $author): string => '', ''),
    'evidence naming someone else' => array(static fn(string $author): string => $meta('Site Owner'), $card),
    'a share card with one value' => array(static fn(string $author): string => $cardOf($author), ''),
    'a person who is not the article author' => array(static fn(string $author): string => '<script type="application/ld+json">' . json_encode(array('@graph' => array(array('@type' => 'Person', 'name' => $author), array('@type' => 'BlogPosting', 'headline' => 'Post')))) . '</script>', ''),
) as $case => [$evidence, $aside]) {
    $plan = $compile($posts, $evidence, 'By ', $aside);
    // An unproven byline may be stored as the post's own literal field.
    $all = json_encode(array($plan['templates'], $plan['template_parts'], $plan['pages']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $check(array() === $plan['author_entities'] && !str_contains($all, 'wp:post-author-name'), 'No author is claimed from ' . $case . '.');
    $check(str_contains($all, 'By TranslationS') && str_contains($all, 'By Noor Translation'), 'The byline stays literal with ' . $case . '.');
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n" . $markup . "\n");
    exit(1);
}
echo "ok\n";
