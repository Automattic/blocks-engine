<?php
declare(strict_types=1);

// Shared shell extraction scans each page's landmarks once per distinct
// markup and area, not again for every cluster, area and type-population
// recursion (#7642). Pages and posts share a footer; posts carry their own
// header, so the header resolves per post type through recursive extraction.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };
$assert(method_exists(ShellExtraction::class, 'landmarkScans'), 'Shell extraction exposes its landmark scan count.');

$site = static function (int $count): array {
    $nav = '<nav><ul><li><a href="/">Home</a></li><li><a href="/about-1/">About</a></li><li><a href="/news/">News</a></li></ul></nav>';
    $pageHeader = '<header class="site-header"><a href="/">Example Site</a>' . $nav . '</header>';
    $postHeader = '<header class="news-header"><a href="/news/">Example News</a>' . $nav . '</header>';
    $footer = '<footer class="site-footer"><p>Example Site, 1 Main Street</p><p>All rights reserved.</p></footer>';
    $document = static fn(string $title, string $header, string $main): string => '<html><head><title>' . $title . '</title></head><body><div class="wrap">' . $header . '<main>' . $main . '</main>' . $footer . '</div></body></html>';
    $files = array('index.html' => $document('Home', $pageHeader, '<h1>Home</h1><p>Welcome to the example site.</p>'));
    $listing = '';
    for ($i = 1; $i <= $count; ++$i) {
        $files["about-{$i}/index.html"] = $document("About {$i}", $pageHeader, "<h1>About {$i}</h1><p>Page {$i} describes the example site.</p>");
        $date = sprintf('2024-03-%02d', $i);
        $listing .= '<article class="post"><h2><a href="/news/post-' . $i . '/">Post ' . $i . '</a></h2><time datetime="' . $date . '">' . $date . '</time><p>Summary ' . $i . '.</p></article>';
    }
    $files['news/index.html'] = $document('News', $pageHeader, '<h1>News</h1>' . $listing);
    for ($i = 1; $i <= intdiv($count, 2); ++$i) {
        $date = sprintf('2024-03-%02d', $i);
        $files["news/post-{$i}/index.html"] = $document("Post {$i}", $postHeader, '<article class="post"><h1>Post ' . $i . '</h1><time datetime="' . $date . 'T00:00:00Z">' . $date . '</time><p>' . str_repeat("Post {$i} body text. ", 8) . '</p></article>');
    }
    return $files;
};

$run = static function (int $count) use ($site): array {
    $files = $site($count);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $before = ShellExtraction::landmarkScans();
    $plan = (new WordPressSitePlan())->fromCompilerResult($result);
    return array($plan, ShellExtraction::landmarkScans() - $before, count($files));
};

[$plan, $scans, $pages] = $run(12);
$posts = array_column(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)), 'source_path');
$assert(6 === count($posts), 'The dated news entries are planned as posts.', array_column($plan['pages'], 'post_type', 'source_path'));
$owners = array();
foreach ($plan['template_parts'] ?? array() as $part) {
    $text = $part['canonical_block_markup'];
    $owner = str_contains($text, 'All rights reserved.') ? 'footer' : (str_contains($text, 'Example News') ? 'post header' : (str_contains($text, 'Example Site') ? 'page header' : $part['slug']));
    $owners[$owner] = $part['placement']['source_paths'] ?? array();
}
ksort($owners);
$assert(array('footer', 'page header', 'post header') === array_keys($owners), 'The type partition yields a page header, a post header and one shared footer.', array_keys($owners));
$assert(count($plan['pages']) === count($owners['footer']) && $posts === $owners['post header'] && array() === array_intersect($posts, $owners['page header']), 'Each header part serves its own post type; the footer serves every route.', $owners);
foreach ($plan['pages'] as $page) {
    $markup = (string) $page['canonical_block_markup'];
    $assert(!str_contains($markup, 'Example Site</a>') && !str_contains($markup, 'Example News</a>') && !str_contains($markup, 'All rights reserved.'), "{$page['source_path']}: shared chrome leaves the route.");
}
// Digest of the whole plan trunk publishes for this neutral site.
$digest = hash('sha256', (string) json_encode($plan));
$assert('1f62d2ec5a1d0e48978021bce7bb8d40ce66020517a27cf15b7e8b8fc92b0c82' === $digest, 'The published plan matches trunk byte for byte.', $digest);

// Two areas per page; a small constant per page covers candidate detection,
// inline binding and footer factoring. Recursion and clusters add nothing.
[, $larger, $largerPages] = $run(24);
$bound = static fn(int $pages): int => 2 * 7 * $pages;
$assert($scans <= $bound($pages) && $larger <= $bound($largerPages), 'Landmark scans grow with pages × areas.', array('pages' => $pages, 'scans' => $scans, 'larger_pages' => $largerPages, 'larger_scans' => $larger));
echo 'shared-shell-landmark-scan-cost: identical shell output; landmark scans ' . json_encode(array($pages => $scans, $largerPages => $larger)) . PHP_EOL;
