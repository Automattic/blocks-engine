<?php
declare(strict_types=1);

/**
 * A plain form around one box folds into the box, which becomes the form.
 *
 * Form builders lay the fields out in a grid inside the form. Where the form
 * adds no box of its own, the grid's group takes its tag and id, so a provider
 * that renders the form itself stores one group less. What the form says about
 * sending itself never was in its group. Rules naming the form's tag still
 * reach the box, also once a provider gives the group another tag.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$compile = static function (string $css = '', array $overrides = array(), string $attributes = '', string $beside = '', string $extra = '<input id="day" name="day" type="date">'): array {
    $box = array(0, 100, 1000, 300);
    $nodes = array(
        'o' => array('box' => array(0, 0, 1000, 400)), 't' => array('box' => array(0, 0, 1000, 100)),
        'f' => array('box' => $box), 's' => array('box' => $box), 'r' => array('box' => $box),
        'g' => array('box' => $box, 'styles' => array('display' => 'grid', 'grid-template-columns' => '500px 500px')),
        'a' => array('box' => array(0, 100, 500, 300)), 'b' => array('box' => array(500, 100, 500, 300)),
    );
    foreach ($overrides as $id => $override) $nodes[$id] = array_replace_recursive($nodes[$id], $override);
    $html = '<!doctype html><html><head><style>.mesh{display:grid;grid-template-columns:50% 50%}fieldset{margin:0;padding:0;border:0}p{margin:0}' . $css . '</style></head><body>'
        . '<main data-blocks-engine-node-id="o"><p data-blocks-engine-node-id="t">Intro</p>'
        . '<form id="order" method="post" action="/order" aria-label="Order" ' . $attributes . ' data-blocks-engine-node-id="f"><fieldset data-blocks-engine-node-id="s"><div data-blocks-engine-node-id="r"><div class="mesh" data-blocks-engine-node-id="g">'
        . '<div class="cell" data-blocks-engine-node-id="a"><label for="name">Name</label><input id="name" name="name" type="text"></div>'
        . '<div class="cell" data-blocks-engine-node-id="b"><label for="mail">Email</label><input id="mail" name="mail" type="email">' . $extra . '<button type="submit">Send</button></div>'
        . '</div></div></fieldset>' . $beside . '</form></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray();
    $readable = array();
    $find = static function (array $value) use (&$find, &$readable): void {
        if (array() !== ($value['readable_blocks'] ?? array())) $readable = $value['readable_blocks'][0];
        foreach ($value as $child) if (is_array($child)) $find($child);
    };
    $find($result);
    return $readable;
};
$folded = static fn (array $form): bool => 'form' === ($form['attrs']['tagName'] ?? '') && 'order' === ($form['attrs']['anchor'] ?? '')
    && str_contains((string) ($form['attrs']['className'] ?? ''), 'mesh') && 2 === count($form['innerBlocks'])
    && 1 === preg_match('/^<form id="order" class="[^"]*\bmesh\b/', (string) $form['innerContent'][0]);
$marked = static fn (array $form): bool => 1 === preg_match('/\bblocks-engine-source-form-/', (string) ($form['attrs']['className'] ?? ''));

$assert = static function (bool $ok, string $message, array $form) use (&$failures): void {
    if (! $ok) $failures[] = $message . ': ' . json_encode(array_intersect_key($form, array('attrs' => 1, 'innerContent' => 1)));
};
$plain = $compile();
$assert($folded($plain), 'the grid should become the form', $plain);
$ruled = $compile('.list form .cell{color:#123}form{margin:0;padding:0}');
$assert($folded($ruled) && $marked($ruled), 'rules on the form\'s tag should still reach the box by the class that names it', $ruled);

// A page that keeps the form's own content around a slot already has its box.
$composed = $compile(extra: '');
$assert(1 === substr_count((string) json_encode($composed), '"className":"mesh'), 'the slot of a composed form should hold the box once', $composed);

foreach (array(
    'the form is painted' => $compile('form{background:#eee}.mesh{width:800px}', array('f' => array('styles' => array('background-color' => 'rgb(238, 238, 238)')), 'g' => array('box' => array(0, 100, 800, 300)))),
    'the form is padded' => $compile('#order{padding:20px}', array('f' => array('box' => array(0, 80, 1000, 340), 'styles' => array('padding-top' => '20px', 'padding-right' => '20px', 'padding-bottom' => '20px', 'padding-left' => '20px')))),
    'a rule reads the method' => $compile('form[method=post]{letter-spacing:1px}'),
    'a rule reads the box inside the form' => $compile('form .mesh{row-gap:3px}form .mesh .cell{color:red}.mesh{row-gap:9px}#order>*{text-indent:2px}'),
    'a script runs the form' => $compile('', array(), 'data-run="x"><script>document.querySelector("[data-run]").focus()</script><i'),
    'the form holds something else' => $compile('', array(), '', '<p>We never share it.</p>'),
) as $case => $form) $assert(! $folded($form), $case . ': the form should keep its group', $form);

foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
if (array() !== $failures) exit(1);
echo "restated-wrapper-fold-form: ok\n";
