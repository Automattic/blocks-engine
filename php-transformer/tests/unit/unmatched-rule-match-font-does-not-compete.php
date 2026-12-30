<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// A captured page whose headings carry a display-font utility the heading
// rule also lists. Its sheet styles a print-only `.print-sheet` that no
// element of the page carries. The box tree's rule-match table lists every
// author rule, matched or not, so the unmatched selector's text is in the
// sidecar. That listing is the sheet's inventory, not evidence the class is
// ever used: the rule must not survive, nor compete with the heading font,
// so headings follow the Global Styles heading element.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// Each rule's selector list, with the node ids each selector matched.
$selectors = array(
    'body' => array('body' => array('n2')),
    'h1, h2, .font-strong' => array('h1' => array('n3'), 'h2' => array('n5'), '.font-strong' => array('n3', 'n5', 'n6')),
    '.print-sheet' => array('.print-sheet' => array()),
);
$css = 'body{font-family:Body,sans-serif;color:#111}'
    . 'h1,h2,.font-strong{font-family:Display,sans-serif}'
    . '.print-sheet{font-family:Body,sans-serif;border:1px solid #ccc;padding:20px}';
$html = '<!doctype html><html><head><title>Home</title><style data-blocks-engine-node-id="n1">' . $css . '</style></head>'
    . '<body data-blocks-engine-node-id="n2">'
    . '<h1 class="font-strong" data-blocks-engine-node-id="n3">Plan your term</h1>'
    . '<p data-blocks-engine-node-id="n4">Body copy in the body face.</p>'
    . '<h2 class="font-strong" data-blocks-engine-node-id="n5">Reports</h2>'
    . '<p class="font-strong" data-blocks-engine-node-id="n6">A lead in the display face.</p>'
    . '</body></html>';
$nodes = array();
foreach (array('n1', 'n2', 'n3', 'n4', 'n5', 'n6') as $id) {
    $nodes[$id] = array('children' => array(), 'viewports' => array('desktop' => array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array())));
}
$rules = array();
$matches = array();
foreach (array_keys($selectors) as $index => $selector) {
    $rules[] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array_map(static fn (string $arm): array => array('text' => $arm), array_keys($selectors[$selector])));
    $matches[] = array_values($selectors[$selector]);
}
$tree = array(
    'schema' => BoxTree::SCHEMA,
    'source_path' => 'index.html',
    'viewports' => array('desktop' => array('width' => 1440, 'height' => 900)),
    'nodes' => $nodes,
    'rule_matches' => array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 'n1', 'inline' => 0)),
        'rules' => $rules,
        'viewports' => array('desktop' => $matches),
    ),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 'box-tree/index.json', 'kind' => 'json', 'content' => (string) json_encode($tree)),
)))->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
foreach ($plan['writes'] as $write) {
    if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
}
$styles = implode("\n", array_column($plan['assets'], 'content'));
$assert(!str_contains($styles, 'print-sheet'), 'A rule no captured element matches is dropped: ' . $styles);
$assert(is_array($theme) && str_starts_with((string) ($theme['styles']['elements']['heading']['typography']['fontFamily'] ?? ''), 'var:preset|font-family|'), 'The heading element owns the display family: ' . json_encode($theme['styles']['elements']['heading'] ?? null));
$assert(1 === preg_match('/\.font-strong:not\(:where\(h1,h2,h3,h4,h5,h6\)\)\{font-family:/', $styles) && 1 !== preg_match('/\.font-strong\{font-family:/', $styles), 'The display utility yields its family on headings to the heading element: ' . $styles);
echo "Unmatched rule-match font does not compete passed\n";
