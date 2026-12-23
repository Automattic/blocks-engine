<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TaxonomyProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// #9611: a rel="tag" link in a post's own article names a term and proves the
// post has it, when the tag's archive was not captured.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$origin = 'https://example.com';
$slug = '%d8%aa%d8%b1%d8%ac%d9%85%d8%a9-%d9%85%d8%b9%d8%aa%d9%85%d8%af%d8%a9';
$name = 'ترجمة معتمدة';
$tag = static fn(string $href, string $label): string => '<a href="' . $href . '" rel="tag">' . $label . '</a>';
$row = static fn(string ...$links): string => '<div class="meta"><div><strong>Tags: </strong>' . implode(' ', $links) . '</div></div>';
$article = static fn(string $title, string $inner, string $after = ''): string => '<main><article id="post-' . strlen($title) . '"><h1>' . $title . '</h1><div><p>Body.</p></div>' . $inner . '</article>' . $after . '</main>';
/** @param array<string,string> $posts @param array<string,string> $others Bodies by route. */
$project = static function (array $posts, array $others = array(), array $metadata = array()): array {
    $documents = $routes = array();
    foreach ($posts + $others as $route => $body) {
        $source = trim($route, '/') . '.html';
        $documents[] = array('source_path' => $source, 'html' => '<!doctype html><html><head><title>T</title></head><body>' . $body . '</body></html>', 'metadata' => (isset($posts[$route]) ? array('post_type' => 'post') : array()) + ($metadata[$route] ?? array()));
        $routes[] = array('source_path' => $source, 'target_path' => $route);
    }
    return TaxonomyProjection::project($documents, $routes, 'https://example.com:443');
};
$members = static fn(array $result): array => array_column($result['declared_entities'], 'membership_source_paths', 'slug');

// Source slugs and names, from absolute and localized links alike.
$result = $project(array(
    '/one' => $article('One', $row($tag($origin . '/tag/' . $slug . '/', $name), $tag($origin . '/tag/plain/', 'Plain  words'))),
    '/two' => $article('Two', $row($tag('/tag/' . strtoupper($slug) . '/index.html', $name))),
    '/three' => $article('Three', $row()),
));
$assert(array($slug => array('one.html', 'two.html'), 'plain' => array('one.html')) === $members($result), 'Posts get the source slugs of their own tag links: ' . json_encode($members($result)));
$assert(array('kind' => 'taxonomy_term', 'taxonomy' => 'post_tag', 'slug' => $slug, 'name' => $name, 'membership_source_paths' => array('one.html', 'two.html'), 'evidence' => array('membership' => true, 'name' => true), 'provenance' => 'link:rel-tag') === $result['declared_entities'][0], 'A linked tag is a term without an archive.');
$assert('Plain words' === $result['declared_entities'][1]['name'] && array() === $result['entities'], 'The link text names the term.');

// Links outside the post's own article assign nothing.
$cloud = $tag('/tag/cloud/', 'Cloud');
$card = static fn(string $title): string => '<div><h3><a href="/two">' . $title . '</a></h3><p>' . $tag('/tag/related/', 'Related') . '</p></div>';
$outside = array(
    'sidebar' => array('', '<aside><div>' . $cloud . '</div></aside>'),
    'sidebar without a landmark' => array('', '<div id="sidebar"><div>' . $cloud . '</div></div>'),
    'related card in the article' => array('<section><h2>Related</h2>' . $card('Two') . '</section>', ''),
    'untitled related item' => array('<ul><li><a href="/two">Two</a> ' . $tag('/tag/related/', 'Related') . '</li></ul>', ''),
    'related article' => array('<article>' . $card('Two') . '</article>', ''),
    'related articles after it' => array('', '<article>' . $card('Two') . '</article>'),
);
foreach ($outside as $case => [$inner, $after]) {
    $result = $project(array('/one' => $article('One', $row($tag('/tag/own/', 'Own')) . $inner, $after), '/two' => $article('Two', '')));
    $assert(array('own' => array('one.html')) === $members($result), $case . ' assigns nothing: ' . json_encode($members($result)));
}
// Without an article element, slots that list posts and links every post
// repeats are chrome, as they are for archive listings.
$bare = static fn(string $title, string $links): string => '<div id="content"><h1>' . $title . '</h1><p>Body.</p><footer>' . $links . '</footer></div><div id="side"><ul><li><a href="/two">Two</a></li><li>' . $tag('/tag/listed/', 'Listed') . '</li></ul></div><div id="tags">' . $cloud . '</div>';
$result = $project(array('/one' => $bare('One', $tag('/tag/own/', 'Own')), '/two' => $bare('Two', '')));
$assert(array('own' => array('one.html')) === $members($result), 'Chrome is excluded without an article element: ' . json_encode($members($result)));
// Other posts linked beside the row do not make the row a card.
$result = $project(array('/one' => $article('One', '<div>' . $row($tag('/tag/own/', 'Own')) . '<ul><li><a href="/two">Two</a></li><li><a href="/three">Three</a></li></ul></div>'), '/two' => $article('Two', ''), '/three' => $article('Three', '')));
$assert(array('own' => array('one.html')) === $members($result), 'A related list next to the tag row leaves the row the post\'s own.');

// Only this site's tag links name tags.
$result = $project(array('/one' => $article('One', $row($tag('/category/news/', 'News'), $tag('/category/tag/child/', 'Child'), $tag('https://other.example/tag/foreign/', 'Foreign'), $tag('/topics/thing/', 'Thing'), '<a href="/tag/unmarked/">Unmarked</a>'))));
$assert(array() === $result['declared_entities'], 'Categories, other sites and unmarked links assign no tag: ' . json_encode($members($result)));

// Two names for one slug follow the declared-term ambiguity rule.
$result = $project(array('/one' => $article('One', $row($tag('/tag/same/', 'Same'))), '/two' => $article('Two', $row($tag('/tag/same/', 'Other')))));
$assert(array() === $result['declared_entities'] && array('wordpress_site_plan_taxonomy_declared_term_ambiguous') === array_column($result['diagnostics'], 'code'), 'An ambiguous slug is reported, not projected.');

// Archive-backed and declared terms are unchanged and emitted once.
$archive = array('/tag/linux' => '<h1>Linux</h1><a href="/one">One</a>');
$result = $project(array('/one' => $article('One', $row($tag('/tag/linux/', 'Linux'))), '/two' => $article('Two', $row($tag('/tag/linux/', 'Linux')))), $archive);
$assert(array('linux') === array_column($result['entities'], 'slug') && array('one.html') === $result['entities'][0]['membership_source_paths'] && array() === $result['declared_entities'], 'A captured archive keeps its own proof.');
$result = $project(array('/one' => $article('One', $row($tag('/tag/linux/', 'Linux'), $tag('/tag/foo-and-bar/', 'Foo & Bar')))), array(), array('/one' => array('declared_content' => array('terms' => array('Linux', 'Foo & Bar')))));
$assert(array('linux', 'foo-bar') === array_column($result['declared_entities'], 'slug') && array('metadata:content_index') === array_values(array_unique(array_column($result['declared_entities'], 'provenance'))), 'A declared term also linked is emitted once, as declared.');

// The compiled plan carries the terms and stays valid, however many there are.
$compile = static function (array $links) use ($article, $row): array {
    $files = array(array('path' => 'index.html', 'content' => '<html><head><title>Home</title></head><body><h1>Home</h1></body></html>'));
    foreach ($links as $path => $tags) $files[] = array('path' => $path . '/index.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>' . $path . '</title></head><body>' . $article($path, $row(...$tags)) . '</body></html>');
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'provenance' => array('source_url' => 'https://example.com/')))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
$plan = $compile(array('one' => array($tag('/tag/' . $slug . '/', $name)), 'two' => array()));
$assert(array($slug => array('one/index.html')) === array_column($plan['taxonomy_entities'], 'membership_source_paths', 'slug'), 'The plan emits the linked tag and its membership.');
$many = array();
for ($i = 0; $i < 260; ++$i) $many[] = $tag('/tag/t' . $i . '/', 'T' . $i);
$plan = $compile(array('one' => $many, 'two' => array()));
$assert(256 === count($plan['taxonomy_entities']) && in_array('wordpress_site_plan_taxonomy_linked_terms_exceed_bound', array_column($plan['diagnostics'], 'code'), true), 'Linked tags stop at the plan bound with a warning instead of failing the plan.');
echo "taxonomy linked tags without archive: ok\n";
