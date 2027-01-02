<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$checked = array('kind' => 'state', 'state' => 'checked');
$paint = array('background' => '#fc0', 'box_shadow' => '1px 2px');

// Selector, field markup, resting CSS, expected patch, and selector specificity.
foreach (array(
    'checked descendant' => array('.choices label:has(:checked)', '<span><input type="radio" name="choice"></span>House', '', $paint, 21),
    'checked input descendant' => array('label:has(input:checked)', '<span><input type="checkbox" name="choice" checked></span>House', '', $paint, 12),
    'checked input child' => array('label:has(> input:checked)', '<input type="radio" name="choice">House', '', $paint, 12),
    'losing background leaves the winning shadow' => array('label:has(:checked)', '<input type="checkbox" name="choice">House', 'label{background:#fff!important}', array('box_shadow' => '1px 2px'), 11),
    'losing shadow leaves the winning background' => array('label:has(:checked)', '<input type="radio" name="choice">House', 'label{box-shadow:none!important}', array('background' => '#fc0'), 11),
    'equal resolved values' => array('label:has(:checked)', '<input type="checkbox" name="choice">House', 'label{background:#fc0;box-shadow:1px 2px}', array(), 11),
    'no checked rule' => array('', '<input type="radio" name="choice">House', 'label{background:#fff}', array(), 0),
    'nested input is not a child' => array('label:has(> input:checked)', '<span><input type="checkbox" name="choice"></span>House', '', array(), 12),
    'label outside selector scope' => array('.other label:has(:checked)', '<input type="radio" name="choice">House', '', array(), 21),
) as $case => [$selector, $field, $rest, $expected, $specificity]) {
    $css = ':root{--chosen:#fc0}' . $rest . ('' === $selector ? '' : $selector . '{background:var(--chosen);box-shadow:1px 2px}');
    $html = '<form action="/review" method="post"><div class="choices"><label>' . $field . '</label></div>'
        . '<label for="separate">Garden</label><input id="separate" type="checkbox" name="garden"><button type="submit">Send</button></form>';
    $output = (new HtmlTransformer())->transform($html, array('static_css' => $css))->toArray();
    $graph = $output['fallbacks'][0]['presentation_graph'] ?? array();
    FormPresentationGraphBuilder::assertValid($graph);
    $variants = array_values(array_filter($graph['variants'], static fn (array $variant): bool => 'state' === $variant['condition']['kind']));
    $assert(count($variants) === (array() === $expected ? 0 : 1), "$case: unexpected checked variants: " . json_encode($variants));
    if (!$variants) continue;

    $variant = $variants[0];
    $assert(0 === $variant['index'] && 'label' === $variant['role'] && $checked === $variant['condition'], "$case: checked state belongs to the choice label");
    $assert($expected === $variant['style_patch'], "$case: unexpected style patch: " . json_encode($variant['style_patch']));
    $properties = array_map(static fn (string $key): string => str_replace('_', '-', $key), array_keys($expected));
    $assert($properties === array_keys($variant['precedence']), "$case: only patch properties carry precedence");
    foreach ($variant['precedence'] as $rank) {
        $assert($specificity === $rank['specificity'] && !$rank['important'], "$case: precedence includes the :has() argument specificity");
    }
    $fact = $variant['provenance'][0];
    $assert($selector === $fact['selector'] && $checked === $fact['condition'] && $properties === $fact['properties'], "$case: provenance names the checked rule and patch properties");
    $assert(!isset($graph['controls'][0]['label']['styles']['box_shadow']), "$case: box shadow does not enter resting styles");

    $graph['variants'][array_search($variant, $graph['variants'], true)]['condition']['state'] = 'unchecked';
    try {
        FormPresentationGraphBuilder::assertValid($graph);
        $assert(false, "$case: the label rejects other states");
    } catch (InvalidArgumentException $expected) {
        $assert('Form presentation variant is invalid.' === $expected->getMessage(), "$case: the invalid state is rejected by variant validation");
    }
}

echo "Form presentation checked label: passed\n";
