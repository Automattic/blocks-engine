<?php
declare(strict_types=1);

/**
 * A captured tag page whose footer differs from the site's, held once per
 * device document, renders through its archive template. That footer leaves
 * the page content as a route variant part, so the archive template must
 * reference the part or the tag page shows no footer at all.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (string $title, string $main, string $footerClass): string {
    $body = '';
    foreach (array('desktop', 'mobile') as $device) {
        $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><div id="root">'
            . '<header id="SITE_HEADER"><a href="/">Field journal masthead</a><nav><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></header>'
            . '<main>' . $main . '</main>'
            . '<footer id="SITE_FOOTER" class="' . $footerClass . '"><p>Field journal colophon</p><a href="/about/">About</a></footer></div></div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><style>.wide{padding:40px}.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}.data-blocks-engine-capture-mobile-document{display:block}}</style></head><body>' . $body . '</body></html>';
};
$files = array(
    array('path' => 'website/index.html', 'content' => $page('Home', '<h1>Field journal</h1>', 'plain')),
    array('path' => 'website/about/index.html', 'content' => $page('About', '<h1>About us</h1>', 'plain')),
    array('path' => 'website/visit/index.html', 'content' => $page('Visit', '<h1>Visit us</h1>', 'plain')),
    array('path' => 'website/river/index.html', 'content' => $page('River', '<article><h1>River</h1><p>The water rose during the storm.</p></article>', 'plain')),
    array('path' => 'website/tags/wetlands/index.html', 'content' => $page('Wetlands', '<article><h2><a href="/river/">River</a></h2></article>', 'wide')),
);
$index = json_encode(array(
    'schema' => 'capture/content-index/v1',
    'posts' => array(array('path' => '/river/index.html', 'kind' => 'post', 'permalink' => 'https://example.org/river/', 'published' => '2026-05-02T12:00:00Z', 'title' => 'River', 'terms' => array('Wetlands'))),
    'terms' => array(array('path' => '/tags/wetlands/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/tags/wetlands', 'name' => 'Wetlands')),
), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$variants = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area'] && 'route_device_bundle' === ($part['provenance']['reason'] ?? null)));
$assert(1 === count($variants), 'The tag page footer is one route variant part: ' . json_encode(array_map(static fn(array $part): array => array($part['slug'], $part['provenance']['reason'] ?? null), $plan['template_parts'])));
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(isset($templates['tag-wetlands']), 'The tag page renders through its archive template: ' . implode(', ', array_keys($templates)));
$assert(1 === substr_count($templates['tag-wetlands'], '"slug":"' . $variants[0]['slug'] . '"'), 'The tag archive renders its own footer once: ' . $templates['tag-wetlands']);
$assert(!str_contains($templates['tag-wetlands'], '"slug":"footer"'), 'The tag archive does not also render the site footer.');

echo "archive-route-device-bundle-footer: passed\n";
