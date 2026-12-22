<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// A page resets sizing with `border-box` on its body class and `inherit` on
// everything below it. The imported page puts WordPress wrappers (the site
// blocks root, template parts) between the body and the source elements. The
// reset must stay a rule about every element: compiled to the captured
// elements' engine classes it skips those wrappers, the inheritance chain
// breaks there, and padded `max-width:100%` boxes overflow.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$css = '.root{box-sizing:border-box;margin:0}.root *{box-sizing:inherit}'
    . '.band .box{max-width:100%;padding:0 24px;margin:0 auto}';
$html = '<!doctype html><html data-blocks-engine-node-id="n0"><head data-blocks-engine-node-id="n1"><style data-blocks-engine-node-id="n2">' . $css . '</style></head><body class="root" data-blocks-engine-node-id="n3">'
    . '<main data-blocks-engine-node-id="n4"><h1 data-blocks-engine-node-id="n5">Hello there</h1><p data-blocks-engine-node-id="n6">Licensed drone photography.</p></main>'
    . '<footer class="band" data-blocks-engine-node-id="n7"><div class="box" data-blocks-engine-node-id="n8"><p data-blocks-engine-node-id="n9">Copyright 2026 Example. All rights reserved.</p></div></footer>'
    . '</body></html>';
$rules = array(
    '.root' => array('n3'),
    '.root *' => array('n4', 'n5', 'n6', 'n7', 'n8', 'n9'),
    '.band .box' => array('n8'),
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
    'nodes' => array_fill_keys(array_map(static fn(int $id): string => 'n' . $id, range(0, 9)), array('children' => array(), 'viewports' => array('desktop' => $box, 'mobile' => $box))),
    'rule_matches' => $table,
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => json_encode($tree)),
)))->toArray()['source_reports']['wordpress_site_plan'];
$styles = implode("\n", array_column($plan['assets'], 'content'));
$assert(str_contains($styles, '.be-m-'), 'The rule match table compiles the other selectors to engine classes');
$assert(1 === preg_match('/\.root \*[^{}]*\{[^{}]*box-sizing:\s*inherit/', $styles), 'A reset that matched the whole body keeps its authored selector: ' . $styles);
echo "Rule match whole-body reset passed\n";
