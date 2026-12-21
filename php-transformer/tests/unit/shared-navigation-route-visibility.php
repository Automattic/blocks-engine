<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

// Use a native class as the hide marker so it is consumed by navigation
// conversion rather than carried into distinct route-specific headers.
$page = static function (string $title, array $hidden, string $visibilitySheet): string {
    $items = '';
    foreach (array(1 => 'One', 'Two', 'Three', 'Four') as $position => $label) {
        $items .= '<li' . (in_array($position, $hidden, true) ? ' class="wp-block-navigation-link"' : '') . '><a href="/' . strtolower($label) . '/">' . $label . '</a></li>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/tabs.css"><link rel="stylesheet" href="/' . $visibilitySheet . '"></head><body>'
        . '<header><h1>Site</h1><nav><ul class="tabs">' . $items . '</ul></nav></header><main><h2>' . $title . '</h2></main></body></html>';
};
$hide = '@media(max-width:640px){.wp-block-navigation-link{display:none!important}}';
$expectedByRoute = array('index.html' => array(3, 4), 'b.html' => array(1, 2));
$transformer = new CssStylesheetTransformer();

// Exercise route variants of a common stylesheet and separate route-owned projections.
foreach (array('route-owned sheets' => false, 'common sheet' => true) as $case => $shared) {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'class_namespace' => 'fixture',
        'files' => array(
            'index.html' => $page('a', $expectedByRoute['index.html'], 'a.css'),
            'b.html' => $page('b', $expectedByRoute['b.html'], $shared ? 'a.css' : 'b.css'),
            'tabs.css' => '.tabs{display:flex;gap:20px}.tabs a{padding:5px}',
            'a.css' => $hide,
        ) + ($shared ? array() : array('b.css' => $hide)),
    ))->toArray()['source_reports']['wordpress_site_plan'];

    $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
    if (1 !== count($headers) || 2 !== count($plan['pages'])) {
        throw new RuntimeException("$case: expected two routes sharing one header.");
    }
    $header = $headers[0];
    preg_match('/<!-- wp:navigation (\{.*?\}) \/-->/', $header['canonical_block_markup'], $opening);
    $navigation = json_decode($opening[1] ?? '{}', true);
    $classes = $navigation['className'] ?? '';

    foreach ($plan['pages'] as $route) {
        $source = $route['source_path'];
        if ('' === $classes || !in_array($source, $header['placement']['source_paths'] ?? array_keys($header['provenance']['sources']), true)) {
            throw new RuntimeException("$case: $source does not render the shared header navigation.");
        }
        // Model the native menu with its published classes and the route's
        // actual root class. Core's link class is now on every item, so
        // the projected hide must select by position and route instead.
        $dom = HtmlSerialization::parseDocument('<html class="' . ($route['document_metadata']['root_attributes']['class'] ?? '') . '"><body>'
            . '<nav class="wp-block-navigation ' . $classes . '"><ul class="wp-block-navigation__container">'
            . str_repeat('<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content">Item</a></li>', 4) . '</ul></nav></body></html>');
        $hidden = array();
        foreach ($plan['assets'] as $asset) {
            if ('css' !== $asset['kind']) continue;
            foreach ($asset['scopes'] ?? array() as $scope) {
                if ('global' !== $scope['kind'] && $source !== ($scope['source_path'] ?? null)) continue;
                $transformer->visitStyleRules($asset['content'], static function (string $selector, string $body, array $atRules) use ($dom, &$hidden): void {
                    foreach ($atRules as $rule) {
                        if (str_starts_with($rule, '@media') && !CssCascade::mediaConditionApplies(substr($rule, 6), 390, 16)) return;
                    }
                    foreach (CssRuleAnalyzer::declarations($body, array('display')) as $declaration) {
                        if ('none' !== CssValueInspector::comparable($declaration['value'])) continue;
                        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                            $parsed = CssSelectorMatcher::parse($arm);
                            foreach ($dom->getElementsByTagName('li') as $index => $item) {
                                if (CssSelectorMatcher::matches($item, $parsed)['matches']) $hidden[$index + 1] = true;
                            }
                        }
                    }
                });
                break;
            }
        }
        ksort($hidden);
        $expected = $expectedByRoute[$source];
        if ($expected !== array_keys($hidden)) {
            throw new RuntimeException("$case: $source should hide only items " . implode(', ', $expected) . ' at 390px; matched hides for ' . implode(', ', array_keys($hidden)) . '.');
        }
    }
}
echo "Shared navigation route visibility tests passed\n";
