<?php
declare(strict_types=1);

/**
 * A chain of wrappers folds into its paragraph one wrapper at a time. When the
 * innermost fold (`.text-content` into `<p>`) restates
 * `.text-block .text-content > :first-child` as
 * `.text-block .text-content:first-child`, a later fold of `.text-block` onto
 * the same paragraph must keep that arm reaching it
 * (`.text-block.text-content:first-child`). Otherwise the paragraph loses the
 * reset and takes the generic `p` margin it never rendered with.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro</p><div class="col">'
    . '<div class="block text-block" data-blocks-engine-node-id="b"><div class="block-content" data-blocks-engine-node-id="c"><div class="text-content" data-blocks-engine-node-id="t"><p data-blocks-engine-node-id="p">Body copy</p></div></div></div>'
    . '<div class="block image-block"><div class="block-content"><p>Other</p></div></div>'
    . '</div></main></body></html>';
$css = 'p{margin:1em 0}.text-block .text-content>*:first-child{margin-top:0}';
$box = array(0, 100, 800, 29);
$wrapper = array('box' => $box, 'styles' => array('margin-top' => '0px', 'margin-bottom' => '0px'));
$nodes = array('b' => $wrapper, 'c' => $wrapper, 't' => $wrapper, 'p' => array('box' => $box, 'styles' => array('margin-top' => '0px', 'margin-bottom' => '16px')));
$result = (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    box_tree_fixture_sidecar('index.html', $html, $nodes),
)))->toArray();
$markup = (string) $result['serialized_blocks'];
$styles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));

$fail = static function (string $message, string $detail): void {
    fwrite(STDERR, "restated-wrapper-fold-chain-arm: {$message}\n{$detail}\n");
    exit(1);
};
if (1 !== preg_match('/<p class="[^"]*\btext-block\b[^"]*\btext-content\b[^"]*">Body copy<\/p>/', $markup) || str_contains($markup, 'wp-block-group block text-block')) {
    $fail('the wrapper chain folds into the paragraph', $markup);
}
$dom = new DOMDocument();
$previous = libxml_use_internal_errors(true);
$dom->loadHTML('<html><body>' . $markup . '</body></html>');
libxml_clear_errors();
libxml_use_internal_errors($previous);
$paragraph = (new DOMXPath($dom))->query('//p[contains(@class,"text-block")]')->item(0);
$resolved = $paragraph instanceof DOMElement ? (new StaticCssCascade($dom, $styles))->resolve($paragraph, array('margin-top'), array()) : array();
if ('0' !== ($resolved['margin-top'] ?? null)) {
    $fail('the folded paragraph keeps the first-child margin reset', json_encode($resolved) . "\n" . $styles);
}
echo "PASS restated wrapper fold chain arm\n";
