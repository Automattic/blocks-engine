<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// #8519: the later, equal-specificity body-scoped rule wins in Blogger.
$css = '.page_body .widget{margin-bottom:16px}.item-view #header,.item-view .Header{margin-bottom:5px;margin-right:15px}';
// Give delivery enough variant bytes to retain an actual route copy. These
// rules don't declare the property under test.
for ($i = 1; $i <= 75; ++$i) $css .= '@media(min-width:' . (2000 + $i) . 'px){.item-view #header{padding-top:' . $i . 'px}}';
$files = array('style.css' => $css);
$inline = array('2026/12/blog-post_14.html' => 'Second Post', '2026/12/blog-post_16.html' => 'Fourth Post');
foreach (array('index.html' => 'Home', 'about.html' => 'About', 'visit.html' => 'Visit') + $inline as $path => $title) {
    $bodyClass = 'index.html' === $path ? 'index-view' : 'item-view';
    $post = isset($inline[$path]);
    // An additional class match in post chrome produces a complementary
    // route variant while keeping #Header1 itself a normal block on every route.
    $extra = $post ? '<p>More <span class="Header">' . $title . '</span></p>' : '';
    $content = '<div class="page"><div class="page_body"><div class="centered">'
        . '<header class="centered-top-container"><div class="centered-top"><div class="blog-name"><div id="header"><div id="Header1" class="widget Header"><a href="/">Trend Katha</a></div></div></div></div>' . $extra . '</header>'
        . '<main><article><h1>' . $title . '</h1><p>Content for ' . $title . '</p></article></main></div></div></div>';
    // The shared part's donors have captured body-equivalent wrappers. The
    // two posts keep their headers in post content with no item-view wrapper.
    $body = '<main>' . $content . '</main>';
    if (!$post) {
        $body = '';
        foreach (array('desktop', 'mobile') as $device) {
            $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><div class="' . $bodyClass . '">'
                . ('mobile' === $device ? str_replace('Trend Katha', 'Trend Katha Mobile', $content) : $content) . '</div></div>';
        }
    }
    $date = $post ? '<meta property="article:published_time" content="2026-12-14T00:00:00Z">' : '';
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css">' . $date . '</head><body class="' . $bodyClass . '">' . $body . '</body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$pages = array_column($plan['pages'], null, 'source_path');
$templates = ThemeTemplates::rendered($plan);
$parts = array_column($plan['template_parts'], null, 'slug');
$assets = array_column($plan['assets'], null, 'target_path');
$transformer = new CssStylesheetTransformer();
foreach (array_merge(array_keys($inline), array('about.html', 'visit.html', 'index.html')) as $path) {
    $page = $pages[$path];
    $markup = $page['canonical_block_markup'];
    $expected = 'index.html' === $path ? '16px' : '5px';
    $template = $templates[$page['route_template'] ?? (isset($inline[$path]) ? 'single' : ('index.html' === $path ? 'front-page' : 'page'))];
    if (isset($inline[$path]) && ('post' !== $page['post_type'] || '<!-- wp:post-content /-->' !== trim($template)
        || !str_contains($markup, 'id="Header1"') || str_contains($markup, 'item-view'))) {
        throw new RuntimeException("{$path} must render its header in post content, without a body-class wrapper.");
    }
    if (('5px' === $expected ? 'item-view' : 'index-view') !== $page['document_metadata']['body_attributes']['class']
        || 'shared_shell' !== ($parts['header']['placement']['kind'] ?? null)) {
        throw new RuntimeException('Expected source body state and a detached shared header on the other routes.');
    }
    $root = htmlspecialchars($page['document_metadata']['root_attributes']['class'], ENT_QUOTES);
    $rendered = str_replace('<!-- wp:post-content /-->', '<div class="wp-block-post-content">' . $markup . '</div>', $template);
    $rendered = preg_replace_callback('/<!-- wp:template-part (\{[^}]+\}) \/-->/', static function (array $match) use ($parts): string {
        $slug = json_decode($match[1], true)['slug'];
        return '<div class="wp-block-template-part">' . $parts[$slug]['canonical_block_markup'] . '</div>';
    }, $rendered);
    // Reproduce the served ancestor chain from the issue: no item-view on
    // body either. The stamped root is the document's remaining route state.
    $dom = HtmlSerialization::parseDocument('<html class="' . $root . '"><body><div class="wp-site-blocks">' . $rendered . '</div></body></html>');
    $header = $dom->getElementById('Header1');
    if (!$header instanceof DOMElement) throw new RuntimeException('Expected the original .Header subject.');

    $winner = null;
    $weight = -1;
    $matchingOverrides = 0;
    $routeCopy = false;
    foreach (ThemeBootstrap::documentStylesheets($plan, $path) as $delivery) {
        if ('editor' === $delivery['stylesheet_target']) continue;
        $asset = $assets[$delivery['target_path']];
        $routeCopy = $routeCopy || (str_contains($delivery['target_path'], '/shared-chrome-') && str_contains($delivery['target_path'], '.route-'));
        $transformer->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $context) use ($header, &$winner, &$weight, &$matchingOverrides): void {
            // The reduction's competing declarations are unconditional,
            // non-important longhands. Resolve by specificity then sheet order.
            if (array() !== $context) return;
            $declarations = CssRuleAnalyzer::declarations($body, array('margin-bottom'));
            if (array() === $declarations) return;
            $specificity = -1;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $selector = CssSelectorMatcher::parse($arm);
                if (CssSelectorMatcher::matches($header, $selector)['matches']) $specificity = max($specificity, CssSelectorMatcher::specificity($selector));
            }
            if ($specificity < 0) return;
            foreach ($declarations as $declaration) {
                if ('5px' === $declaration['value']) ++$matchingOverrides;
                if ($specificity < $weight) continue;
                $winner = $declaration['value'];
                $weight = $specificity;
            }
        });
    }
    if (isset($inline[$path]) && !$routeCopy) throw new RuntimeException("{$path} must exercise route-scoped shared-chrome delivery.");
    if ($expected !== $winner || ('5px' === $expected ? 1 : 0) !== $matchingOverrides) {
        throw new RuntimeException("{$path}: expected .Header to resolve to {$expected}; got {$winner} ({$matchingOverrides} matching 5px declarations).");
    }
}
echo "Body-class shared chrome delivery passed.\n";
