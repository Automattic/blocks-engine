<?php
declare(strict_types=1);

/**
 * An archive with one post: the page's list of categories stands beside the
 * only card and must not repeat with every post added later, nor must the box
 * around the list. Each device's copy of the list shows those posts, whatever
 * else the page varies by device.
 */
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

$page = static fn (string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><style>.list{padding:40px;border:2px solid #333}.card{margin:12px;padding:8px;background:#eee}</style></head><body>' . $body . '</body></html>';
$only = static fn (string $device, string $html): string => '<div data-blocks-engine-capture-device-only="' . $device . '">' . $html . '</div>';
$others = static fn (string $html): string => '<div data-blocks-engine-capture-device-hide="mobile">' . $html . '</div>';
$topics = '<div class="topics"><p><a href="/journal/">All</a></p><p><a href="/journal/topics/woods/">Woods</a></p><p><a href="/journal/topics/rivers/">Rivers</a></p></div>';
$card = static fn (string $class): string => '<div class="list ' . $class . '"><div class="card"><h2><a href="/journal/river/">River</a></h2><p>The water rose.</p></div><div class="end"></div></div>';
$files = array(
    array('path' => 'website/index.html', 'content' => $page('Home', '<main><h1>Field journal</h1></main>')),
    array('path' => 'website/journal/index.html', 'content' => $page('Journal', '<main><h1>Journal</h1></main>')),
    array('path' => 'website/journal/river/index.html', 'content' => $page('River', '<main><article><h1>River</h1><p>The water rose.</p></article></main>')),
    array('path' => 'website/journal/wood/index.html', 'content' => $page('Wood', '<main><article><h1>Wood</h1><p>The trees fell.</p></article></main>')),
    array('path' => 'website/journal/topics/rivers/index.html', 'content' => $page('Rivers', '<main>'
        . '<section>' . $only('mobile', '<p><a href="/journal/">Short menu</a></p>') . $others('<p><a href="/journal/">Long menu</a></p>') . '</section>'
        . '<section>' . $only('mobile', $topics . $card('narrow')) . $others($topics . $card('wide')) . '</section></main>')),
);
$post = static fn (string $slug, string $title, string $term): array => array('path' => '/journal/' . $slug . '/index.html', 'kind' => 'post', 'permalink' => 'https://example.org/journal/' . $slug . '/', 'published' => '2026-05-02T12:00:00Z', 'title' => $title, 'terms' => array($term));
$index = json_encode(array(
    'schema' => 'capture/content-index/v1',
    'posts' => array($post('river', 'River', 'Rivers'), $post('wood', 'Wood', 'Woods')),
    'terms' => array(array('path' => '/journal/topics/rivers/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/journal/topics/rivers', 'name' => 'Rivers')),
), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toArray()['source_reports']['wordpress_site_plan'];
$template = implode("\n", array_map(static fn (array $template): string => str_contains($template['canonical_block_markup'], 'Long menu') ? $template['canonical_block_markup'] : '', $plan['templates']));

preg_match_all('/<!-- wp:post-template.*?<!-- \/wp:post-template -->/s', $template, $cards);
foreach (array(
    'both device copies list the posts' => 2 === count($cards[0]),
    'the topics stay on the page' => 2 === substr_count($template, '>Woods<'),
    'the list box does not repeat per post' => !preg_match('/class="[^"]*(?<![\w-])(?:narrow|wide)(?![\w-])/', implode('', $cards[0])),
    'the topics do not repeat per post' => !str_contains(implode('', $cards[0]), 'Woods'),
) as $rule => $holds) {
    if (!$holds) throw new RuntimeException($rule . "\n" . $template . json_encode(array_column($plan['templates'], 'slug')));
}
echo "listing-archive-with-one-post: passed\n";
