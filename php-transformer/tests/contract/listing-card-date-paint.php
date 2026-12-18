<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

// Reduce a captured byline: a permalink wrapping the publication time,
// with muted, smaller, bold paint owned by the link rather than the card.
$css = '<style>.card-meta .byline > .timestamp-link { color:rgba(250,250,250,.537); font-size:13px; font-weight:600 }</style>';
$date = static fn(string $href): string => '<div class="card-meta"><span class="byline"><a class="timestamp-link" href="' . $href . '" rel="bookmark"><time class="published" datetime="2026-11-24T12:00:00Z">November 24, 2026</time></a></span></div>';
$files = array('index.html' => $css . '<main><h1>Field journal</h1>' . $date('/notes/river/') . '</main>');
$cards = '';
foreach (array('river', 'wood') as $slug) {
    $href = '/notes/' . $slug . '/';
    $title = ucfirst($slug);
    $summary = 'Notes from the ' . $slug . '.';
    $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2>' . $date($href) . '<p>' . $summary . '</p></article>';
    $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-11-24T12:00:00Z"><meta name="description" content="' . $summary . '"></head><body><main><h1>' . $title . '</h1><p>' . $summary . '</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
}
$archive = 'tag/field-notes/index.html';
$files[$archive] = $css . '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$plan = (new ArtifactCompiler())->compile(array('class_namespace' => 'journal', 'entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$template = $templates['tag-field-notes'] ?? '';
if (!str_contains($template, 'wp:post-template') || !preg_match('/<!-- wp:post-date \{.*?\} \/-->/s', $template, $match)) {
    throw new RuntimeException('The archive must emit a dynamic post date.');
}
$attrs = PostBlocks::sourceAttributes($match[0]);
if (true !== ($attrs['isLink'] ?? null) || 'F j, Y' !== ($attrs['format'] ?? null)) {
    throw new RuntimeException('The date must keep its dynamic permalink and format.');
}

// Model core's output, then run the hook if the generated theme provides it.
require dirname(__DIR__) . '/Support/listing-link-renderer-fixture.php';
$bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
$core = '<div class="wp-block-post-date ' . esc_attr($attrs['className'] ?? '') . '"><a href="/notes/wood"><time datetime="2026-11-24T12:00:00Z">November 24, 2026</time></a></div>';
$render = listingLinkRenderer($bootstrap, 'post-date');
$renderedDate = $render($core, array('attrs' => $attrs));
$rendered = str_replace($match[0], $renderedDate, $template);
if ($core !== $render($core, array('attrs' => array()))) throw new RuntimeException('Ordinary post dates must stay untouched.');
if (!str_contains($renderedDate, 'href="/notes/wood"') || !str_contains($renderedDate, 'datetime="2026-11-24T12:00:00Z"')) {
    throw new RuntimeException('Project paint without replacing the current post’s permalink or time.');
}

$paint = static function (string $markup, string $source) use ($plan): array {
    $document = new DOMDocument();
    @$document->loadHTML($markup);
    $link = (new DOMXPath($document))->query('//a[time]')->item(0);
    if (!$link instanceof DOMElement) throw new RuntimeException('The date must keep its linked time element.');
    $paint = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '') || !in_array($source, array_column($asset['scopes'] ?? array(), 'source_path'), true)) continue;
        $css = $asset['content'];
        foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
            foreach (CssValueSplitter::splitTopLevel(substr($css, $start, $boundary - $start), array(',')) as $selector) {
                if (!CssSelectorMatcher::matches($link, CssSelectorMatcher::parse(trim($selector)))['matches']) continue;
                foreach (CssRuleAnalyzer::declarations(substr($css, $boundary + 1, $end - $boundary - 1), array('color', 'font-size', 'font-weight')) as $declaration) {
                    $paint[$declaration['name']] = $declaration['value'];
                }
            }
        }
    }
    ksort($paint);
    return $paint;
};
$static = $paint($templates['home'] ?? array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'], 'index.html');
if (!str_contains($static['color'] ?? '', 'rgba(250,250,250,.537)') || !str_contains($static['font-size'] ?? '', '13px') || '600' !== ($static['font-weight'] ?? null)
    || $static !== $paint($rendered, $archive)) {
    throw new RuntimeException('The query date must match the static link’s authored color, size and weight: ' . $match[0]);
}
if (!in_array('listing_read_more', array_column($plan['theme']['bootstrap_units'], 'feature'), true)) {
    throw new RuntimeException('Date paint must reuse the existing listing link bootstrap unit.');
}
echo "listing-card-date-paint: passed\n";
