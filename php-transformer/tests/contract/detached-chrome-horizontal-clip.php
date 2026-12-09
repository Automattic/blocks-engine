<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

// A page wrapper clips its overflow and holds the header, whose announcement
// bar is wider than the viewport. In the source the wrapper clips the bar.
// Detached into a template part, the header renders before the wrapper and
// nothing clips the bar, so the document scrolls sideways. The wrapper's
// horizontal clip moves to the template root, which again contains the
// header, whatever element holds the template's content: post-content, or a
// group that inlines it (a single-product template).
$compile = static function (string $pageRule): string {
    $document = static function (string $title) use ($pageRule): string {
        $inner = '<div id="page"><header class="top"><p class="banner">Research use only. Free delivery on every order.</p></header><main><h1>' . $title . '</h1><p>Route content</p></main><footer class="site-footer"><p>Copyright Fresh Greens</p></footer></div>';
        return '<!doctype html><html><head><style>body{margin:0}' . $pageRule . '.banner{width:1459px;margin-left:23px;white-space:nowrap}@media (max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:601px){.data-blocks-engine-capture-mobile-document{display:none}}</style></head><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $inner . '</div><div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . str_replace('order.</p></header>', 'order. Mobile</p></header>', $inner) . '</div></body></html>';
    };
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $document('Home'), 'shop/index.html' => $document('Shop'))))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = array_column($plan['template_parts'], 'placement', 'slug');
    if ('shared_shell' !== ($parts['header']['kind'] ?? null)) throw new RuntimeException('The header renders from the template: ' . json_encode($parts));
    return implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
};

// Rendered template shapes: the header part as a sibling of post-content, as a
// sibling of a group inlining the content, and nested inside the content
// (not detached at the root, so the wrapper still encloses it).
$shapes = array(
    'post-content' => '<div class="wp-site-blocks"><div class="wp-block-template-part"><header class="top"></header></div><main class="wp-block-post-content"><div id="page"><main></main></div></main><div class="wp-block-template-part"><footer class="site-footer"></footer></div></div>',
    'inlined content' => '<div class="wp-site-blocks"><div class="wp-block-template-part"><header class="top"></header></div><div class="wp-block-group woocommerce product"><div id="page"><main></main></div></div><div class="wp-block-template-part"><footer class="site-footer"></footer></div></div>',
    'nested part' => '<div class="wp-site-blocks"><div class="wp-block-group"><div id="page"><div class="wp-block-template-part"><header class="top"></header></div><main></main></div></div></div>',
);

// Overflow declarations the generated hand-off rules (those keyed on the
// template root) apply to the root and to the wrapper.
$handoff = static function (string $css, string $markup): array {
    $document = HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
    $xpath = new DOMXPath($document);
    $targets = array('root' => $xpath->query('//*[@class="wp-site-blocks"]')->item(0), 'wrapper' => $document->getElementById('page'));
    $found = array('root' => array(), 'wrapper' => array());
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body) use ($targets, &$found): void {
        if (!str_contains($selector, '.wp-site-blocks')) return;
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
            foreach ($targets as $name => $element) {
                $match = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse(trim($candidate)));
                if (!$match['supported']) throw new RuntimeException('Unsupported hand-off selector ' . $candidate);
                if (!$match['matches']) continue;
                foreach (array('overflow-x', 'overflow-y') as $property) {
                    if (1 === preg_match('/(?:^|;)\s*' . $property . '\s*:\s*([a-z]+)/', $body, $value)) $found[$name][$property] = $value[1];
                }
            }
        }
    });
    return $found;
};

foreach (array(
    'clips both axes' => array('#page{overflow:clip}', array('overflow-x' => 'clip', 'overflow-y' => 'clip'), array('overflow-x' => 'clip', 'overflow-y' => 'visible')),
    'hidden both axes' => array('#page{overflow:hidden}', array('overflow-x' => 'clip', 'overflow-y' => 'clip'), array('overflow-x' => 'clip', 'overflow-y' => 'visible')),
    'clips horizontally' => array('#page{overflow-x:clip}', array('overflow-x' => 'clip'), array()),
    'clips vertically' => array('#page{overflow-y:clip}', array('overflow-y' => 'clip'), array('overflow-y' => 'visible')),
    'no clip' => array('#page{position:relative}', array(), array()),
) as $label => [$rule, $root, $wrapper]) {
    $css = $compile($rule);
    foreach ($shapes as $shape => $markup) {
        $found = $handoff($css, $markup);
        $expected = 'nested part' === $shape ? array('root' => array(), 'wrapper' => array()) : array('root' => $root, 'wrapper' => $wrapper);
        ksort($found['root']);
        ksort($found['wrapper']);
        if ($expected !== $found) throw new RuntimeException('FAIL ' . $label . ' / ' . $shape . ': expected ' . json_encode($expected) . ', got ' . json_encode($found));
    }
}
echo "detached-chrome-horizontal-clip: ok\n";
