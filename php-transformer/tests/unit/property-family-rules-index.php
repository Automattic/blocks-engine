<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;

// Layer bridging asks, for every subject of every layered declaration, which
// author rules declare a property family. The family a rule declares never
// depends on the element asking, so it is derived once per family map and
// installation instead of re-testing every declaration of every rule per call.
$dom = new DOMDocument();
$dom->loadHTML('<body><p class="a">A</p></body>');
$analysis = new AuthorStyleAnalysis('', '', array(), $dom->getElementsByTagName('body')->item(0));
$rule = static fn(int $order, array $declarations): array => array('order' => $order, 'selectors' => array(array('selector' => '.r' . $order, 'parsed' => array())), 'declarations' => $declarations, 'conditions' => array());
$rules = array();
for ($i = 0; $i < 300; ++$i) {
    $rules[] = $rule($i, 0 === $i % 3 ? array('color' => 'red') : (1 === $i % 3 ? array('Margin-Top' => '1px', 'padding' => '2px') : array('padding-left' => '1px', 'margin' => '0')));
}
$analysis->installStyleRules($rules);

$families = array('margin' => '/^margin(?:-.*)?$/', 'padding' => '/^padding(?:-.*)?$/');
$entries = $analysis->propertyFamilyRules($families);
if (200 !== count($entries)) throw new RuntimeException('Only rules declaring a family are indexed: ' . count($entries));
if (array(1, 2) !== array($entries[0]['rule']['order'], $entries[1]['rule']['order'])) throw new RuntimeException('Indexed rules keep source order.');
if (array('margin', 'padding') !== $entries[0]['families'] || array('padding', 'margin') !== $entries[1]['families']) {
    throw new RuntimeException('Families follow first-declaration order, with lowercased property names.');
}

$index = new ReflectionProperty(AuthorStyleAnalysis::class, 'propertyFamilyRules');
for ($i = 0; $i < 1000; ++$i) $analysis->propertyFamilyRules($families);
$analysis->propertyFamilyRules(array('color' => '/^color$/'));
if (2 !== count($index->getValue($analysis))) throw new RuntimeException('Each family map is derived once per installation.');

$analysis->installStyleRules(array($rule(0, array('margin-left' => '1px'))));
if (array() !== $index->getValue($analysis)) throw new RuntimeException('Installing rules drops the family index.');
if (1 !== count($analysis->propertyFamilyRules($families))) throw new RuntimeException('The index follows the installed rules.');

echo "Property family rules index passed\n";
