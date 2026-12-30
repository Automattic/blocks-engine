<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

$css = '<style>.jump-link > .continue-link { color:#946200; font-size:16px; font-weight:700; text-transform:uppercase; text-decoration:none } .jump-link .continue-link:hover { background-color:#ffe9bc }</style>';
$link = static fn(string $href): string => '<div class="jump-link"><a class="continue-link" style="box-shadow:inset 0 0 0 1px #b00" href="' . $href . '">Read more</a></div>';
$files = array('index.html' => $css . '<main><h1>Field journal</h1>' . $link('/notes/river/') . '</main>');
$cards = '';
foreach (array('river', 'wood') as $slug) {
    $href = '/notes/' . $slug . '/';
    $title = ucfirst($slug);
    $summary = 'Notes from the ' . $slug . '.';
    $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2><div class="teaser">' . $summary . '</div>'
        . '<div class="card-meta"><a class="timestamp-link" href="' . $href . '"><time datetime="2026-05-02T12:00:00Z">May 2, 2026</time></a></div>' . $link($href) . '</article>';
    $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="' . $summary . '"></head><body><main><h1>' . $title . '</h1><p>' . $summary . '</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
}
$files['tag/field-notes/index.html'] = $css . '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$plan = (new ArtifactCompiler())->compile(array('class_namespace' => 'journal', 'entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$template = $templates['tag-field-notes'] ?? '';
if (!str_contains($template, '"inherit":true') || 1 !== preg_match('/<!-- wp:read-more \{.*?\} \/-->/s', $template, $match)) {
    throw new RuntimeException('The archive must emit a dynamic read-more block.');
}
$attrs = PostBlocks::sourceAttributes($match[0]);
$classes = preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array();
if (array('continue-link') !== $classes) throw new RuntimeException('The read-more must carry its own link identity, not the sibling or paragraph classes: ' . $match[0]);

// Model core's anchor, then run the generated projection registered by the theme.
require dirname(__DIR__) . '/Support/listing-link-renderer-fixture.php';
$bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
$anchor = '<a class="wp-block-read-more ' . esc_attr(implode(' ', $classes)) . '" href="/notes/wood">' . $attrs['content'] . '</a>';
$render = listingLinkRenderer($bootstrap, 'read-more');
$GLOBALS['listingLinkSupportCss'] = '';
$rendered = str_replace($match[0], $render($anchor, array('attrs' => $attrs)), $template);
$querySupportCss = $GLOBALS['listingLinkSupportCss'];
if ($anchor !== $render($anchor, array('attrs' => array()))) throw new RuntimeException('Leave unrelated read-more blocks alone.');

// Match emitted CSS against each lowered link, not just a color somewhere in
// the output. Compare the same owned declarations on the static and query link.
$paint = static function (string $markup, string $source, string $supportCss) use ($plan): array {
    $document = new DOMDocument();
    @$document->loadHTML($markup);
    $link = (new DOMXPath($document))->query('//a[contains(concat(" ", @class, " "), " continue-link ")]')->item(0);
    if (!$link instanceof DOMElement) throw new RuntimeException('Missing rendered link.');
    $paint = array();
    $sheets = array($supportCss);
    foreach ($plan['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? '') && in_array($source, array_column($asset['scopes'] ?? array(), 'source_path'), true)) $sheets[] = $asset['content'];
    }
    foreach ($sheets as $css) {
        foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
            foreach (CssValueSplitter::splitTopLevel(substr($css, $start, $boundary - $start), array(',')) as $selector) {
                $selector = trim($selector);
                if (!CssSelectorMatcher::matches($link, CssSelectorMatcher::parse($selector), true)['matches']) continue;
                foreach (CssRuleAnalyzer::declarations(substr($css, $boundary + 1, $end - $boundary - 1), array('color', 'font-size', 'font-weight', 'text-transform', 'background-color', 'box-shadow')) as $declaration) {
                    $paint[$declaration['name']] = array($declaration['value'], $selector);
                }
            }
        }
    }
    return $paint;
};
$staticMarkup = $templates['home'] ?? array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'] ?? '';
// Model core's elements support for the static paragraph, whose native
// link colour is emitted at render time, not in the imported stylesheets.
$staticSupportCss = '';
if (preg_match('~<!-- wp:paragraph \{(?:(?!-->).)*\} -->\s*<p\b[^>]*>\s*<a class="continue-link\b~s', $staticMarkup, $staticBlock)) {
    $color = PostBlocks::sourceAttributes($staticBlock[0])['style']['elements']['link']['color']['text'] ?? null;
    if (is_string($color)) {
        $GLOBALS['listingLinkSupportCss'] = '';
        wp_style_engine_get_styles(array('color' => array('text' => $color)), array('selector' => '.wp-elements-static a:where(:not(.wp-element-button))', 'context' => 'block-supports'));
        $staticSupportCss = $GLOBALS['listingLinkSupportCss'];
        $staticMarkup = str_replace($staticBlock[0], (string) preg_replace('/<p class="/', '<p class="wp-elements-static ', $staticBlock[0], 1), $staticMarkup);
    }
}
$static = $paint($staticMarkup, 'index.html', $staticSupportCss);
$query = $paint($rendered, 'tag/field-notes/index.html', $querySupportCss);
$themeJson = json_decode(array_column($plan['writes'], 'payload', 'target_path')['theme.json']['data'], true);
$palette = array_column($themeJson['settings']['color']['palette'] ?? array(), 'color', 'slug');
$resolvedColor = static function (array $paint) use ($palette): string {
    $value = $paint['color'][0] ?? '';
    if (preg_match('/^var\(--wp--preset--color--([\w-]+)(?:,\s*([^)]+))?\)$/', $value, $preset)) return $palette[$preset[1]] ?? $preset[2] ?? '';
    return $value;
};
$staticColor = $resolvedColor($static);
$queryColor = $resolvedColor($query);
unset($static['color'], $query['color']);
if ('#946200' !== $staticColor || $staticColor !== $queryColor || !str_contains($static['font-size'][0] ?? '', '16px') || '700' !== ($static['font-weight'][0] ?? null)
    || 'uppercase' !== ($static['text-transform'][0] ?? null) || '#ffe9bc' !== ($static['background-color'][0] ?? null)
    || !str_contains($static['box-shadow'][0] ?? '', 'inset 0 0 0 1px #b00') || !str_ends_with($static['background-color'][1], ':hover')
    || $static !== $query) {
    throw new RuntimeException('The rendered query link must retain the static link’s color, weight, transform and hover paint.'
        . ' Static color: ' . $staticColor . '; query color: ' . $queryColor);
}
echo "listing-card-read-more-paint: passed\n";
