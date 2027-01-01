<?php
declare(strict_types=1);

/**
 * A rule for what stands in a box still reaches the same elements once the
 * box folds into its child. It concerns no control outside that box: a button
 * every page repeats keeps one name whether or not a page has such a box, so
 * its pages share one template and the button is stored once.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = 'div,h2,p{margin:0;padding:0}button{border:0;background:#fff}.rows{display:grid}'
    . '.around>.outer{position:relative;left:63px}.inner{display:grid;grid-template-rows:min-content 1fr;position:static}.inner>.rows{align-self:start}'
    . '%s';
$page = static function (string $name, string $inside = '', string $beside = ''): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><button class="skip">Skip to content</button><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="around" data-blocks-engine-node-id="h"><div class="outer" data-part="aContent" data-blocks-engine-node-id="w"><div class="inner" data-part="bContent" data-blocks-engine-node-id="c">'
        . '<div class="rows" data-blocks-engine-node-id="r"><h2 data-blocks-engine-node-id="t">' . $name . '</h2><p data-blocks-engine-node-id="p">One session</p>' . $inside . '</div></div>' . $beside . '</div></div></main><footer><p>Foot</p></footer></body></html>';
    $box = array('box' => array(0, 120, 1440, 400), 'viewports' => array('mobile' => array('box' => array(0, 120, 390, 400))));
    $grid = $box + array('styles' => array('display' => 'grid', 'position' => 'static', 'grid-template-columns' => '1440px', 'grid-template-rows' => '400px'));
    $grid['viewports']['mobile']['styles'] = array('grid-template-columns' => '390px');
    $line = static fn (int $y): array => array('box' => array(0, $y, 390, 40), 'styles' => array('align-self' => 'start'));
    return array(
        array('path' => $name . '.html', 'kind' => 'html', 'content' => $html),
        box_tree_fixture_sidecar($name . '.html', $html, array(
            'm' => $box, 'h' => $box, 'w' => $box + array('styles' => array('position' => 'relative', 'left' => '63px', 'top' => '0px', 'right' => '0px', 'bottom' => '0px')),
            'c' => $grid, 'r' => $grid, 't' => $line(120), 'p' => $line(160), 'b' => $line(200),
        )),
    );
};
$rule = '';
$compile = static function (array ...$pages) use ($css, &$rule): array {
    return (new ArtifactCompiler())->compile(array('files' => array_merge(array(array('path' => 's.css', 'kind' => 'css', 'content' => sprintf($css, $rule))), ...$pages)))->toArray();
};
$control = static function (string $markup, string $label): string {
    return 1 === preg_match('/<!-- wp:button \{(?:(?!-->).)*?(blocks-engine-control-[a-f0-9]+-\d+)(?:(?!<!-- \/wp:button).)*>' . $label . '<\/button>/s', $markup, $match) ? $match[1] : '';
};
$moved = static fn (array $result): string => implode("\n", array_map(static fn (array $asset): string => 1 <= preg_match_all('/[^{}]*\{[^{}]*pointer-events:auto[^}]*\}/', (string) ($asset['content'] ?? ''), $rules) ? implode("\n", $rules[0]) : '', $result['assets']));
$failures = array();

// Once folded, the box is named by its attribute's marker, or by the classes of both boxes.
foreach (array('an attribute' => '[data-part$=Content]>:not([data-part$=-grid]){pointer-events:auto}', 'two classes' => '.outer>.inner>:not(.none){pointer-events:auto}') as $case => $rule) {
    $kept = $compile($page('index', '', '<p>Beside</p>'));
    $folded = $compile($page('index'));
    if (str_contains($kept['serialized_blocks'], 'outer inner') || ! str_contains($folded['serialized_blocks'], 'outer inner')) $failures[] = $case . ': the two pages do not differ in the folded box';
    $name = $control($kept['serialized_blocks'], 'Skip to content');
    if ('' === $name || $name !== $control($folded['serialized_blocks'], 'Skip to content')) $failures[] = $case . ': a button outside the folded box is named after that box';
    if (str_contains($moved($folded), 'blocks-engine-control-')) $failures[] = $case . ': the rule of the folded box names a button outside it';

    $inside = $compile($page('index', '<button class="own" data-blocks-engine-node-id="b">Book</button>'));
    if (! str_contains($inside['serialized_blocks'], 'outer inner')) $failures[] = $case . ': the box with a button of its own no longer folds';
    $own = $control($inside['serialized_blocks'], 'Book');
    if ('' === $own || ! str_contains($moved($inside), $own)) $failures[] = $case . ': the rule of the folded box lost the button inside it';
    if ($name !== $control($inside['serialized_blocks'], 'Skip to content')) $failures[] = $case . ': a button outside the folded box is named after the button inside it';
}

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-control-identity:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-control-identity: ok\n";
