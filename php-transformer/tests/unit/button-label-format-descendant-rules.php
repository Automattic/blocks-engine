<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * A format tag in a button label keeps the rules that name it through the link.
 *
 * core/button does not save the link's class, and a bare `<strong>` has no
 * marker, so `.offer strong` matched nothing and the label lost its size.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$reaches = static function (string $rule, string $label, string $tag) use ($assert): bool {
    $html = '<style>.offer{display:grid;padding:14px;border:1px solid #ccc;background:#eef;color:#123}' . $rule . '</style>'
        . '<main><section class="wrap"><h2>Plans</h2><a class="offer" href="#a">' . $label . '</a></section></main>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $css = '';
    foreach ($result['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? '')) $css .= $asset['content'];
    }
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8"><body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
    $element = (new DOMXPath($dom))->query('//a[contains(@class,"wp-block-button__link")]//' . $tag)->item(0);
    $assert($element instanceof DOMElement, "The label keeps its <$tag>. Got: " . $result['serialized_blocks']);
    $matched = false;
    (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $selector, string $body) use ($element, &$matched): string {
        if (str_contains($body, '.98rem')) {
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                $parsed = CssSelectorMatcher::parse($arm);
                $matched = $matched || ($parsed['supported'] && CssSelectorMatcher::matches($element, $parsed)['matches']);
            }
        }
        return $selector . '{' . $body . '}';
    });
    return $matched;
};

$label = '<strong>First</strong><span>Ask</span>';
$assert($reaches('.offer strong{font-size:.98rem}', $label, 'strong'), 'A descendant rule reaches the label format');
$assert($reaches('.offer>strong{font-size:.98rem}', $label, 'strong'), 'A child rule reaches the label format');
$assert($reaches('.offer>span{font-size:.98rem}', $label, 'span'), 'A child rule reaches a bare label span');
$assert($reaches('.wrap .offer strong{font-size:.98rem}', $label, 'strong'), 'A rule through an outer ancestor reaches the label format');
$assert($reaches('.offer,.pick{gap:2px}.offer strong,.pick strong{font-size:.98rem}', $label, 'strong'), 'A shared selector list reaches the label format');
$assert($reaches('.offer em{font-size:.98rem}', '<em>First</em><span>Ask</span>', 'em'), 'The rule holds for other formats');
$assert(! $reaches('.other strong{font-size:.98rem}', $label, 'strong'), 'A rule for another link stays off this label');

echo "button-label-format-descendant-rules: ok\n";
