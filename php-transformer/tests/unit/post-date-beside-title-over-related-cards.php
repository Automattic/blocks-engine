<?php
declare(strict_types=1);

// Related cards repeat one element id on every post, so their dates vary per
// post like a date slot of the post's own. The day printed beside the post's
// title is its publication day; a related card's day is another post's.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n" . json_encode($context, JSON_UNESCAPED_SLASHES) . "\n");
        exit(1);
    }
};
// Newest first, as the related section lists them.
$posts = array(
    'charlie' => array('May 28, 2023', '2023-05-28T00:00:00Z'),
    'bravo' => array('March 16, 2023', '2023-03-16T00:00:00Z'),
    'alpha' => array('July 2, 2020', '2020-07-02T00:00:00Z'),
    'delta' => array('October 4, 2019', '2019-10-04T00:00:00Z'),
);
$slugs = array_keys($posts);
$related = static fn(string $slug): array => array_slice(array_values(array_diff($slugs, array($slug))), 0, 2);
$compile = static function (bool $besideTitle) use ($posts, $slugs, $related): array {
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1><p>Welcome.</p></main></body></html>');
    foreach ($slugs as $slug) {
        $cards = '';
        foreach ($related($slug) as $other) {
            // The date's own element carries the repeated id.
$cards .= '<div class="item"><div id="node-related" class="red-subhead">' . $posts[$other][0] . '</div><h4><a href="/press/' . $other . '/">' . ucfirst($other) . ' headline</a></h4></div>';
        }
        $date = '<div class="red-subhead">' . $posts[$slug][0] . '</div>';
        // A date in the article's own text is not beside the title.
        $files["press/{$slug}/index.html"] = '<!doctype html><html><head><title>' . ucfirst($slug) . ' headline | Site</title></head><body><main><div class="hero">' . ($besideTitle ? $date : '') . '<h1>' . ucfirst($slug) . ' headline</h1></div>'
            . '<div class="body">' . implode('', array_map(static fn(int $line): string => "<p>Line {$line} of {$slug}.</p>", range(1, 8))) . ($besideTitle ? '' : $date) . '</div><div class="related"><h6>Related Posts</h6>' . $cards . '</div></main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    WordPressSitePlan::assertValid($plan);
    return $plan;
};

$plan = $compile(true);
$pages = array_column($plan['pages'], null, 'source_path');
foreach ($posts as $slug => [, $day]) {
    $page = $pages["press/{$slug}/index.html"];
    $assert('post' === $page['post_type'], "{$slug} is a post", $page['content_decision']);
    $assert($day === ($page['publication_timestamp'] ?? null), "{$slug} is dated by the day beside its title", array($page['publication_timestamp'] ?? null, $page['content_decision']));
    $assert(!str_contains($page['canonical_block_markup'], $posts[$slug][0]), "{$slug} leaves its date to the template", $page['canonical_block_markup']);
}
$singles = array_values(array_filter($plan['templates'], static fn(array $template): bool => str_starts_with($template['slug'], 'single')));
$assert(1 === count($singles), 'Posts whose dates all agree with their titles share one template', array_column($singles, 'slug'));
$assert(str_contains($singles[0]['canonical_block_markup'], '<!-- wp:post-date '), 'The shared template renders each post\'s own date', $singles[0]['canonical_block_markup']);

// "May" is spelled alike in full and abbreviated: the other posts prove the
// full form, for the byline and for the related cards.
foreach (array_merge($plan['templates'], $plan['pages']) as $document) {
    $assert(!str_contains($document['canonical_block_markup'], '"format":"M j, Y"'), "{$document['slug']} prints full month names", $document['canonical_block_markup']);
}

// Without a date beside the title nothing outranks the slot.
$pages = array_column($compile(false)['pages'], null, 'source_path');
foreach ($slugs as $slug) {
    $assert($posts[$related($slug)[1]][1] === ($pages["press/{$slug}/index.html"]['publication_timestamp'] ?? null), "{$slug} keeps its slot evidence", $pages["press/{$slug}/index.html"]['content_decision']);
}
fwrite(STDOUT, "post date beside title over related cards: passed\n");
