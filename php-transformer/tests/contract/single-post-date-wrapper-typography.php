<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

// Reduce a post byline: an unlinked date in a styled inline span, smaller
// and taller-leaded than the body. The span's typography moves onto a
// RichText <mark>, so the shared single template's post-date must keep it.
$css = '<style>body{font-size:16px;line-height:1.2}.meta{display:block}.date{font-size:14px;line-height:1.5;color:#595959}</style>';
$files = array('index.html' => '<html><head><title>Journal</title>' . $css . '</head><body><main><p>Journal home</p></main></body></html>');
foreach (array('first' => array('First story', '18 December 2023', '18'), 'second' => array('Second story', '19 December 2023', '19')) as $slug => [$title, $date, $day]) {
    $files[$slug . '.html'] = '<html><head><title>' . $title . '</title>' . $css . '<meta property="article:published_time" content="2023-12-' . $day . 'T00:00:00Z"></head><body><main><article><h1>' . $title . '</h1><div class="meta"><span class="date">' . $date . '</span></div><p>Unique body for ' . $slug . '.</p></article></main></body></html>';
}
$artifact = array('entrypoint' => 'index.html', 'files' => array());
foreach ($files as $path => $content) $artifact['files'][] = array('path' => $path, 'content' => $content) + ('index.html' === $path ? array() : array('metadata' => array('post_type' => 'post')));
$plan = (new ArtifactCompiler())->compile($artifact)->toWordPressSitePlanView()['wordpress_site_plan'];
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'] ?? '';
if (!preg_match('/<!-- wp:post-date \{.*?\} \/-->/s', $single, $match)) throw new RuntimeException('The shared single template must emit a dynamic post date.');
$attrs = PostBlocks::sourceAttributes($match[0]);
if (!empty($attrs['isLink'])) throw new RuntimeException('An unlinked source date must stay unlinked.');

// Model core's unlinked output, then run the generated theme's hook.
require dirname(__DIR__) . '/Support/listing-link-renderer-fixture.php';
$bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
$core = '<div class="wp-block-post-date ' . esc_attr($attrs['className'] ?? '') . '"><time datetime="2023-12-19T00:00:00+00:00">19 December 2023</time></div>';
$rendered = listingLinkRenderer($bootstrap, 'post-date')($core, array('attrs' => $attrs));
if (!str_contains($rendered, 'datetime="2023-12-19T00:00:00+00:00"') || !str_contains($rendered, '>19 December 2023</time>')) {
    throw new RuntimeException('Render keeps the current post’s own time: ' . $rendered);
}

$typography = static function (string $markup) use ($plan): array {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8"><body class="x">' . $markup . '</body>');
    $time = $document->getElementsByTagName('time')->item(0);
    if (!$time instanceof DOMElement) throw new RuntimeException('The date must render a time element.');
    // Inline style and the nearest declaring rule win, walking up from the time.
    $found = array();
    for ($node = $time; $node instanceof DOMElement && 'body' !== $node->tagName; $node = $node->parentNode) {
        $declared = array();
        foreach ($plan['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? '')) continue;
            $css = $asset['content'];
            foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
                foreach (CssValueSplitter::splitTopLevel(substr($css, $start, $boundary - $start), array(',')) as $selector) {
                    if (!CssSelectorMatcher::matches($node, CssSelectorMatcher::parse(trim($selector)))['matches']) continue;
                    foreach (CssRuleAnalyzer::declarations(substr($css, $boundary + 1, $end - $boundary - 1), array('font-size', 'line-height')) as $declaration) $declared[$declaration['name']] = $declaration['value'];
                }
            }
        }
        foreach (CssRuleAnalyzer::declarations($node->getAttribute('style'), array('font-size', 'line-height')) as $declaration) $declared[$declaration['name']] = $declaration['value'];
        $found += $declared;
    }
    return $found;
};
$paint = $typography($rendered);
if (!str_contains($paint['font-size'] ?? '', '14px') || '1.5' !== ($paint['line-height'] ?? null)) {
    throw new RuntimeException('The single post date must keep the source span’s 14px size and 1.5 line height: ' . json_encode($paint) . ' ' . $rendered . ' ' . $match[0]);
}
// The source has no <time>: the one core adds must inherit from the span, or
// an author rule for every descendant (main * { font-weight: 300 }) repaints it.
$document = new DOMDocument();
@$document->loadHTML('<?xml encoding="UTF-8">' . $rendered);
$style = $document->getElementsByTagName('time')->item(0)->getAttribute('style');
foreach (array('font', 'color', 'letter-spacing', 'text-transform') as $property) {
    if (!preg_match('/(?:^|;)\s*' . $property . '\s*:\s*inherit/', $style)) throw new RuntimeException("The added time element must inherit $property: " . $rendered);
}
foreach ($plan['pages'] as $page) {
    if ('post' === $page['post_type'] && str_contains($page['canonical_block_markup'], 'December 2023')) throw new RuntimeException('Literal dates must leave post content.');
}

// A label shares the byline with a linked date. Split from it, the date keeps
// the byline's type and its own link colour, and the space before it stays.
$css = '<style>body{font-size:16px;line-height:1.2}a{color:#ff8800}.stamp{font-size:14px;line-height:1.5}.stamp-link{color:#595959}</style>';
$files = array(array('path' => 'index.html', 'content' => '<html><head><title>Journal</title>' . $css . '</head><body><main><p>Journal home</p></main></body></html>'));
foreach (array('first' => 18, 'second' => 19) as $slug => $day) {
    $files[] = array('path' => $slug . '.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>Story ' . $slug . '</title>' . $css . '<meta property="article:published_time" content="2023-12-' . $day . 'T00:00:00Z"></head><body><main><article><h1>Story ' . $slug . '</h1><div class="meta"><span class="stamp">on <a class="stamp-link" href="/' . $slug . '.html"><time datetime="2023-12-' . $day . 'T00:00:00Z">' . $day . ' December 2023</time></a></span></div><p>Unique body for ' . $slug . '.</p></article></main></body></html>');
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'] ?? '';
if (!preg_match('/<!-- wp:post-date \{.*?\} \/-->/s', $single, $match)) throw new RuntimeException('A labelled byline must emit a dynamic post date.');
if (1 !== preg_match('/>on\x{A0}(?:<\/mark>)?<\/p>/u', $single)) throw new RuntimeException('The space between the label and the date must not collapse: ' . $single);
$bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
$attrs = PostBlocks::sourceAttributes($match[0]);
$rendered = listingLinkRenderer($bootstrap, 'post-date')('<div class="wp-block-post-date ' . esc_attr($attrs['className'] ?? '') . '"><time datetime="2023-12-19T00:00:00+00:00"><a href="/second/">19 December 2023</a></time></div>', array('attrs' => $attrs));
$paint = $typography($rendered);
if (!str_contains($paint['font-size'] ?? '', '14px') || '1.5' !== ($paint['line-height'] ?? null)) throw new RuntimeException('A date split from its label must keep the byline type: ' . json_encode($paint) . $rendered);
if (1 !== preg_match('/<a\b[^>]*class="[^"]*stamp-link/', $rendered)) throw new RuntimeException('The date link must keep the class that colours it: ' . $rendered);
echo "single-post-date-wrapper-typography: passed\n";
