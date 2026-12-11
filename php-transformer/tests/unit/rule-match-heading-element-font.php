<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// A hand-written one-page site sets its display face on `h1,h2,h3` and its
// body face on `body`, which its `h4` keeps; part of each `h1` and `h2` is set
// in an italic serif. Its capture carries a box-tree `rule_matches` table, so
// author selectors compile to per-element engine classes. A bare heading
// selector must stay an element rule: Global Styles projects it as the
// heading typeface, which the editor canvas renders too. Compiled to classes,
// theme.json fell back to `heading: inherit`, which the editor scopes above
// the class rule, so editor headings showed the body face.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$css = 'body{font-family:Body,system-ui,sans-serif;color:#0e1a1c;background:#f6f3ee}'
    . 'h1,h2,h3{font-family:Display,Body,sans-serif;font-weight:600;line-height:1.02}'
    . '.it{font-family:Serif,Georgia,serif;font-style:italic}'
    . '.logo{font-family:Display,sans-serif;color:#fff}'
    . '.hero h1{font-size:96px}'
    . '.fact h3{font-size:21px}'
    . 'footer h4{font-size:13px}';
$html = '<!doctype html><html data-blocks-engine-node-id="n0"><head data-blocks-engine-node-id="n1"><style data-blocks-engine-node-id="n2">' . $css . '</style></head><body data-blocks-engine-node-id="n3">'
    . '<header class="nav" data-blocks-engine-node-id="n4"><a class="logo" href="/" data-blocks-engine-node-id="n5">Lake House</a></header>'
    . '<section class="hero" data-blocks-engine-node-id="n6"><h1 data-blocks-engine-node-id="n7">A house <span class="it" data-blocks-engine-node-id="n21">on the lake</span></h1><p data-blocks-engine-node-id="n8">Short intro text.</p></section>'
    . '<section class="head" data-blocks-engine-node-id="n9"><h2 data-blocks-engine-node-id="n10">Photos <span class="it" data-blocks-engine-node-id="n22">of the house</span></h2><p data-blocks-engine-node-id="n11">Some photos.</p></section>'
    . '<div class="fact" data-blocks-engine-node-id="n12"><h3 data-blocks-engine-node-id="n13">Garden</h3><p data-blocks-engine-node-id="n14">Large garden.</p></div>'
    . '<div class="fact" data-blocks-engine-node-id="n15"><h3 data-blocks-engine-node-id="n16">Dock</h3><p data-blocks-engine-node-id="n17">Private dock.</p></div>'
    . '<footer data-blocks-engine-node-id="n18"><h4 data-blocks-engine-node-id="n19">Contact</h4><p data-blocks-engine-node-id="n20">Call us.</p></footer>'
    . '</body></html>';

// The capture browser's match table: each rule's selectors and, per selector,
// the elements it matched at every viewport.
$rules = array(
    'body' => array('body' => array()),
    'h1,h2,h3' => array('h1' => array('n7'), 'h2' => array('n10'), 'h3' => array('n13', 'n16')),
    '.it' => array('.it' => array('n21', 'n22')),
    '.logo' => array('.logo' => array('n5')),
    '.hero h1' => array('.hero h1' => array('n7')),
    '.fact h3' => array('.fact h3' => array('n13', 'n16')),
    'footer h4' => array('footer h4' => array('n19')),
);
$table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 'n2', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
foreach (array_keys($rules) as $index => $selector) {
    $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array_map(static fn(string $text): array => array('text' => $text), array_keys($rules[$selector])));
    foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array_values($rules[$selector]);
}
$box = array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array());
$tree = array(
    'schema' => BoxTree::SCHEMA,
    'source_path' => 'website/index.html',
    'source_hash' => hash('sha256', $html),
    'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)),
    'nodes' => array_fill_keys(array_map(static fn(int $id): string => 'n' . $id, range(0, 22)), array('children' => array(), 'viewports' => array('desktop' => $box, 'mobile' => $box))),
    'rule_matches' => $table,
);

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'kind' => 'html', 'content' => $html),
    array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => json_encode($tree)),
)))->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
foreach ($plan['writes'] as $write) {
    if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
}
$assert(is_array($theme), 'Compiled theme.json is present');
$styles = implode("\n", array_column($plan['assets'], 'content'));
$assert(str_contains($styles, '.be-m-'), 'The rule match table compiles the class selectors to engine classes');
$families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
$elements = $theme['styles']['elements'] ?? array();
foreach (array('h1', 'h2', 'h3') as $level) {
    $family = $elements[$level]['typography']['fontFamily'] ?? $elements['heading']['typography']['fontFamily'] ?? null;
    $slug = is_string($family) && str_starts_with($family, 'var:preset|font-family|') ? substr($family, strlen('var:preset|font-family|')) : '';
    $assert(str_starts_with((string) ($families[$slug] ?? ''), 'Display'), $level . ' takes the display face from Global Styles: ' . json_encode(array('elements' => $elements, 'families' => $families)));
}
echo "Rule match heading element font passed\n";
