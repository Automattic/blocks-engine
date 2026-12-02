<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach (array(
    'inline paragraph' => array('p', '<p style="text-align:justify">Alpha beta gamma delta.</p>'),
    'stylesheet paragraph' => array('p', '<style>.x{text-align:justify}</style><p class="x">Alpha beta gamma delta.</p>'),
    'inline heading' => array('h2', '<h2 style="text-align:justify">Alpha beta gamma delta.</h2>'),
    'stylesheet heading' => array('h2', '<style>.x{text-align:justify}</style><h2 class="x">Alpha beta gamma delta.</h2>'),
) as $case => [$tag, $fixture]) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><body><main>' . $fixture . '</main></body></html>')->toArray();
    $markup = $result['serialized_blocks'];
    if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '') || str_contains($markup, '<!-- wp:html')) {
        throw new RuntimeException($case . ' must retain valid native block markup: ' . $markup);
    }

    $document = new DOMDocument();
    $document->loadHTML('<!doctype html><html><body>' . $markup . '</body></html>');
    $element = $document->getElementsByTagName($tag)->item(0);
    $justified = false;
    if ($element instanceof DOMElement) {
        foreach ($result['assets'] as $asset) {
            if ('css' !== ($asset['kind'] ?? '')) continue;
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $selectors, string $body) use ($element, &$justified): void {
                $alignment = CssRuleAnalyzer::declarations($body, array('text-align'))[0]['value'] ?? '';
                if ('justify' !== $alignment) return;
                foreach (CssStylesheetTransformer::splitSelectorList($selectors) ?? array() as $selector) {
                    if (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector))['matches']) $justified = true;
                }
            });
        }
    }
    if (!$justified) throw new RuntimeException($case . ' must match a generated text-align:justify rule: ' . $markup);
}

echo "Justified text alignment passed.\n";
