<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// A capture sees a disclosure closed, so its table matches `.faq summary::after`
// but never `.faq details[open] summary::after`. core/details has no class on
// its summary: a class goes to a span inside it. If only the first rule
// compiled to a class, the two would style different boxes and an open row
// would draw both indicators.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$rules = array(
    '.faq summary' => array('display:flex;justify-content:space-between;list-style:none', array('n7')),
    '.faq summary::before' => array('content:"Q"', array('n7')),
    '.faq summary::after' => array('content:"+";font-size:26px', array('n7')),
    '.faq details[open] summary' => array('color:#123456', array()),
    '.faq details[open] summary::before' => array('content:"A"', array()),
    '.faq details[open]>summary::after' => array('content:"-"', array()),
);
$css = '';
foreach ($rules as $selector => [$body]) $css .= $selector . '{' . $body . '}';
$id = static fn(int $n): string => ' data-blocks-engine-node-id="n' . $n . '"';
$html = '<!doctype html><html' . $id(0) . '><head' . $id(1) . '><style' . $id(2) . '>' . $css . '</style></head><body' . $id(3) . '><main' . $id(4) . '>'
    . '<section class="faq"' . $id(5) . '><h2' . $id(10) . '>Delivery</h2><details class="item"' . $id(6) . '><summary' . $id(7) . '><h3' . $id(8) . '>Do you deliver?</h3></summary><p' . $id(9) . '>Every weekday.</p></details><p' . $id(11) . '>Call us for more.</p></section>'
    . '</main></body></html>';
$table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 'n2', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
foreach (array_keys($rules) as $index => $selector) {
    [$matched, $pseudo] = explode('::', $selector) + array(1 => null);
    $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array(array('text' => $selector, 'matched_as' => $matched, 'pseudo_element' => $pseudo)));
    foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($rules[$selector][1]);
}
$box = array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array());
$tree = array(
    'schema' => BoxTree::SCHEMA,
    'source_path' => 'website/index.html',
    'source_hash' => hash('sha256', $html),
    'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)),
    'nodes' => array_fill_keys(array_map(static fn(int $n): string => 'n' . $n, range(0, 11)), array('children' => array(), 'viewports' => array('desktop' => $box, 'mobile' => $box))),
    'rule_matches' => $table,
);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => json_encode($tree)),
)))->toArray();
$blocks = $result['serialized_blocks'];
$shipped = implode("\n", array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets']));

$assert(str_contains($blocks, '<!-- wp:details'), 'The disclosure lowers to core/details: ' . $blocks);
$assert(1 === preg_match('/<summary>(.*?)<\/summary>/s', $blocks, $summary) && !str_contains($summary[1], BoxTree::RULE_MATCH_CLASS_PREFIX), 'No box inside the summary takes the summary\'s compiled class: ' . $blocks);
foreach ($rules as $selector => [$body]) {
    $assert(1 === preg_match('/(?:^|[},])\s*' . str_replace('\>', '\s*>\s*', preg_quote($selector, '/')) . '\s*\{/m', $shipped), 'Resting and open rules both name the summary itself: ' . $selector . ' in ' . $shipped);
}
echo "Rule match summary open state passed\n";
