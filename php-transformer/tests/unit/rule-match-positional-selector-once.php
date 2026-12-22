<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// Tailwind's `space-y-3` spaces every child after the first with a selector
// that tests position only. One card's second child is a link, which lowers to
// a paragraph around the anchor; another card's second child is a button, whose
// class moves to its wrapper, so the rule keeps its authored text. That text
// matches the paragraph standing in the link's place. The compiled class on the
// anchor inside it must not state the margin a second time.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$stack = '.space-y-3>:not([hidden])~:not([hidden])';
$css = '.card{display:flex;flex-direction:column}' . $stack . '{margin-top:12px}.wide{display:block;overflow:hidden}.go{padding:8px;background:#123456;color:#fff}';
$id = static fn(int $n): string => ' data-blocks-engine-node-id="n' . $n . '"';
$html = '<!doctype html><html' . $id(0) . '><head' . $id(1) . '><style' . $id(2) . '>' . $css . '</style></head><body' . $id(3) . '><main' . $id(4) . '>'
    . '<div class="card space-y-3"' . $id(5) . '><h3' . $id(6) . '>Email</h3><a class="wide" href="mailto:hello@example.com"' . $id(7) . '>hello@example.com</a></div>'
    . '<div class="card space-y-3"' . $id(8) . '><h3' . $id(9) . '>Order</h3><button class="go" type="button"' . $id(10) . '>Start</button></div>'
    . '</main></body></html>';
$rules = array(
    '.card' => array('n5', 'n8'),
    $stack => array('n7', 'n10'),
    '.wide' => array('n7'),
    '.go' => array('n10'),
);
$table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 'n2', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
foreach (array_keys($rules) as $index => $selector) {
    $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
    foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($rules[$selector]);
}
$box = array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array());
$tree = array(
    'schema' => BoxTree::SCHEMA,
    'source_path' => 'website/index.html',
    'source_hash' => hash('sha256', $html),
    'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)),
    'nodes' => array_fill_keys(array_map(static fn(int $n): string => 'n' . $n, range(0, 10)), array('children' => array(), 'viewports' => array('desktop' => $box, 'mobile' => $box))),
    'rule_matches' => $table,
);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => json_encode($tree)),
)))->toArray();

$assert(1 === preg_match('/<p\b[^>]*><a\b[^>]*class="([^"]*)"[^>]*>hello@example\.com/', $result['serialized_blocks'], $link), 'The link lowers to a paragraph around its anchor: ' . $result['serialized_blocks']);
$prelude = '';
foreach ($result['assets'] as $asset) {
    if (1 === preg_match('/([^{}]*)\{margin-top:12px\}/', (string) ($asset['content'] ?? ''), $rule)) $prelude = $rule[1];
}
$assert(str_contains($prelude, $stack), 'The authored selector keeps spacing the paragraph in the link\'s place: ' . $prelude);
preg_match_all('/be-m-[0-9a-f]+/', $link[1], $classes);
foreach ($classes[0] as $class) {
    $assert(!str_contains($prelude, $class), 'The anchor inside that paragraph does not take the same margin again: ' . $prelude);
}
echo "Rule match positional selector once passed\n";
