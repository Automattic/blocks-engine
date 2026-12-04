<?php
declare(strict_types=1);

// Listing cards that hold full post bodies (many short paragraphs, a
// different count per card) align without expanding their paragraphs into
// separate template slots (#7632, #7652).

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };
$site = static function (array $counts): array {
    $words = array('river', 'stone', 'garden', 'window', 'lantern', 'meadow', 'harbor', 'orchard', 'valley', 'forest');
    $files = array('index.html' => '<main><h1>Home</h1><a href="/journal/">Journal</a></main>');
    $cards = '';
    foreach ($counts as $index => $count) {
        $slug = 'entry-' . ($index + 1);
        $title = 'Entry number ' . ($index + 1);
        $date = 'March ' . (28 - $index) . ', 2026';
        $body = '';
        for ($paragraph = 0; $paragraph < $count; ++$paragraph) $body .= '<p>Note ' . ($paragraph + 1) . ' about the ' . $words[($index + $paragraph) % 10] . '.</p>';
        $body = '<div class="post-body"><div class="entry-content">' . $body . '</div></div>';
        $cards .= '<article><h2><a href="/journal/' . $slug . '/">' . $title . '</a></h2><time>' . $date . '</time>' . $body . '</article>';
        $files['journal/' . $slug . '/index.html'] = '<html><head><title>' . $title . '</title></head><body><main><article><h1>' . $title . '</h1><time>' . $date . '</time>' . $body . '</article></main></body></html>';
    }
    $files['journal/index.html'] = '<html><head><title>Journal</title></head><body><main><h1>Journal</h1>' . $cards . '</main></body></html>';
    return $files;
};
$plan = static function (array $files): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    return array_column((new WordPressSitePlan())->fromCompilerResult($result)['pages'], null, 'source_path');
};
$outcome = static function (array $pages, int $cards): array {
    $posts = 0;
    for ($index = 1; $index <= $cards; ++$index) $posts += 'post' === ($pages["journal/entry-{$index}/index.html"]['post_type'] ?? null) ? 1 : 0;
    return array(
        'listing' => $pages['journal/index.html']['post_type'] ?? null,
        'query_loops' => substr_count((string) ($pages['journal/index.html']['canonical_block_markup'] ?? ''), '<!-- wp:query '),
        'posts' => $posts,
    );
};

// Each card's own post body is one post-content slot (#7652), so cards align
// on their chrome whatever their paragraph counts.
foreach (array(
    'equal bodies align into a query loop' => array(array_fill(0, 10, 8), 1),
    'unequal bodies align into a query loop' => array(array(12, 10, 7), 1),
) as $name => [$counts, $loops]) {
    $actual = $outcome($plan($site($counts)), count($counts));
    $assert(array('listing' => 'page', 'query_loops' => $loops, 'posts' => count($counts)) === $actual, "{$name}: outcome", $actual);
}

// A longer, strictly descending set of bodies still needs only one slot
// in the shared card template, rather than a slot for each short paragraph.
$counts = array(18, 16, 13, 12, 10, 7);
$pages = $plan($site($counts));
$actual = $outcome($pages, count($counts));
$assert(array('listing' => 'page', 'query_loops' => 1, 'posts' => count($counts)) === $actual, 'full-body cards align into a query loop', $actual);

$listing = $pages['journal/index.html']['canonical_block_markup'];
$assert(1 === substr_count($listing, '<!-- wp:post-content /-->'), 'full bodies use one post-content slot in the query template', $listing);
$assert(!str_contains($listing, 'Note 1 about'), 'source body paragraphs do not inflate the listing markup', $listing);

echo "listing card alignment bound: ok\n";
