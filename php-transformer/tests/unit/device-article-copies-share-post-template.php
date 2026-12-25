<?php
declare(strict_types=1);

// A document can print its whole article once per device: a copy only phones
// show, beside the one phones hide. Each copy has its own title, date and
// body, so the template needs their slots in each of them. Taking the title
// from one copy and the body from the other left a new post without a visible
// title on desktop, in the page's width instead of the article's column.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$article = static fn(string $title, string $body, string $column): string => '<article class="' . $column . '"><header><h1 class="headline">' . $title . '</h1><p class="when">April 10, 2026</p></header><section class="story">' . $body . '</section></article>';
$post = static function (string $slug, string $title, string $extra, string $phoneExtra, ?string $tabletExtra = null) use ($article): array {
    $body = static fn(string $last): string => '<p>Opening of ' . $slug . '.</p><p>Middle of ' . $slug . '.</p><p>' . $last . '</p>';
    $wide = $article($title, $body($extra), 'wide');
    // A tablet copy sits inside the one phones hide.
    if (null !== $tabletExtra) $wide = '<div data-blocks-engine-capture-device-only="tablet">' . $article($title, $body($tabletExtra), 'narrow') . '</div><div data-blocks-engine-capture-device-hide="tablet">' . $wide . '</div>';
    $html = '<!doctype html><html><head><title>' . $title . '</title><style>.wide{max-width:740px;margin:0 auto}.narrow{padding:0 18px}@media(max-width:600px){[data-blocks-engine-capture-device-hide~="mobile"]{display:none}}@media(min-width:601px){[data-blocks-engine-capture-device-only="mobile"]{display:none}}@media(min-width:601px) and (max-width:900px){[data-blocks-engine-capture-device-hide~="tablet"]{display:none}}@media(min-width:901px){[data-blocks-engine-capture-device-only="tablet"]{display:none}}</style></head><body><main>'
        . '<div id="feed--data-blocks-engine-capture-mobile" data-blocks-engine-capture-device-only="mobile">' . $article($title, $body($phoneExtra), 'narrow') . '</div>'
        . '<div id="feed" data-blocks-engine-capture-device-hide="mobile">' . $wide . '</div>'
        . '</main></body></html>';
    return array('path' => $slug . '.html', 'content' => $html, 'metadata' => array('route_path' => '/' . $slug, 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => '2026-04-10T08:00:00Z')));
};

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Journal</title></head><body><main><h1>Journal</h1><p>Notes.</p></main></body></html>'),
    $post('alpha', 'Alpha story', 'End of alpha.', 'End of alpha.'),
    // The phone copy of this post says something else.
    $post('beta', 'Beta story', 'End of beta.', 'Short end of beta.'),
    $post('gamma', 'Gamma story', 'End of gamma.', 'End of gamma.', 'Tablet end of gamma.'),
)))->toArray()['source_reports']['wordpress_site_plan'];

$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$rendered = array_map(static fn(string $markup): string => preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn(array $match): string => $parts[json_decode($match[1], true)['slug'] ?? ''] ?? '', $markup), array_column($plan['templates'], 'canonical_block_markup', 'slug'));
$pages = array_column($plan['pages'], null, 'source_path');

/** The markup of the block with an anchor. */
$anchored = static function (string $markup, string $anchor): string {
    $index = new BlockMarkupIndex($markup);
    foreach ($index->ranges() as $range) {
        $slice = substr($markup, $range['offset'], $range['length']);
        if (preg_match('/^<!-- wp:\S+ (\{.*?\}) -->/', $slice, $match) && $anchor === (json_decode($match[1], true)['anchor'] ?? null)) return $slice;
    }
    return '';
};

$single = $rendered['single'] ?? '';
foreach (array('feed--data-blocks-engine-capture-mobile' => 'phone', 'feed' => 'desktop') as $anchor => $device) {
    $slice = $anchored($single, $anchor);
    foreach (array('title', 'date', 'content') as $slot) $assert(1 === substr_count($slice, '<!-- wp:post-' . $slot), "a new post's {$device} copy has one post-{$slot}", $single);
}
// Block comments carry the editor's label for the source article.
$shown = preg_replace('/<!--.*?-->/s', '', $single);
foreach (array('Alpha', 'Beta', 'Gamma', 'April 10', 'Opening of', 'End of', 'end of') as $own) $assert(!str_contains($shown, $own), 'single.html holds nothing of one post: ' . $own, $single);

foreach (array('alpha', 'beta', 'gamma') as $slug) {
    $page = $pages[$slug . '.html'];
    $body = $page['canonical_block_markup'];
    $assert(str_contains($body, 'Opening of ' . $slug) && str_contains($body, 'End of ' . $slug), $slug . ' stores its desktop body', $body);
    $assert(!str_contains($body, '<!-- wp:heading'), $slug . ' stores its body without its title', $body);
}
$beta = $rendered[$pages['beta.html']['route_template'] ?? 'single'];
$assert(str_contains($beta, 'Short end of beta.'), 'a phone copy with another text keeps it in the post\'s own template', $beta);
$gamma = $rendered[$pages['gamma.html']['route_template'] ?? 'single'];
$assert(3 === substr_count($gamma, '<!-- wp:post-title'), 'a tablet copy nested in the desktop one leaves every copy its own title slot', $gamma);
$assert(!str_contains($pages['gamma.html']['canonical_block_markup'], 'Tablet end') && str_contains($gamma, 'Tablet end of gamma.'), 'the nested tablet copy keeps its own text in the template', $gamma);

fwrite(STDOUT, "device article copies share post template: passed\n");
