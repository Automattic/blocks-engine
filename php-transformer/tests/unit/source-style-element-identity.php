<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

$document = new DOMDocument();
$document->loadHTML('<!doctype html><ul>' . str_repeat('<li><div><p class="price">Price</p></div></li>', 200) . '</ul>');
$state = new SourceStyleResolutionState();
$state->installStylesheetAnalysis(array(), array(
    'static' => array(array('selector' => '.price', 'declarations' => array('color' => 'red'))),
    'conditional' => array(), 'navigation_state' => array(), 'reveal_state' => array(),
    'image_shape' => array(), 'pseudo' => array(), 'custom_properties' => array(),
));
$read = static function (DOMElement $element) use ($state, $assert): void {
    $assert(1 === count($state->matchingRules($element, 'static')), 'sibling card matches its source rule');
    $assert(array('color' => 'red') === $state->derivedFromMatchingRules($element, 'static', 'color', static fn (array $rules): array => $rules[0]['declarations']), 'derived declarations remain identical');
    $assert(1 === count($state->matchingRulesInCascadeOrder($element, 'static')), 'cascade shares matched rules');
    $state->cascadedDeclarations($element, static fn (DOMElement $node): array => array('--price' => $node->getAttribute('style')));
    $state->cascadedCustomProperties($element, false, static fn (array $chain): array => array('--price' => $chain[0]->getAttribute('style')));
    $state->stateStyleFamilies($element, static fn (DOMElement $node): array => array('color' => true));
};
foreach ( $document->getElementsByTagName('p') as $element ) {
    for ( $repeat = 0; $repeat < 5; ++$repeat ) {
        $read($element);
    }
}
$assert(200 === $state->selectorMatchCache->connectedElementKeyBuilds, 'all style memos share one node-path build per sibling element, not per lookup');
$element = $document->getElementsByTagName('p')->item(0);
$assert($element instanceof DOMElement, 'fixture has a price');
$element->setAttribute('style', 'changed');
$assert('changed' === $state->cascadedDeclarations($element, static fn (DOMElement $node): array => array('--price' => $node->getAttribute('style')))['custom']['--price'], 'inline changes recompute declarations');
$assert('changed' === $state->cascadedCustomProperties($element, false, static fn (array $chain): array => array('--price' => $chain[0]->getAttribute('style')))['--price'], 'inline changes recompute inherited custom properties');
$replacement = $document->createElement('p');
$element->parentNode->replaceChild($replacement, $element);
$assert(array() === $state->matchingRules($replacement, 'static'), 'replacement at the same path does not reuse prior rules');
$assert(array('--detached' => 'fresh') === $state->cascadedDeclarations($element, static fn (DOMElement $node): array => array('--detached' => 'fresh'))['declarations'], 'detached declarations are evaluated afresh');
$replacement->setAttribute('class', 'price');
$builds = $state->selectorMatchCache->connectedElementKeyBuilds;
$state->invalidateSelectorMatches();
$read($replacement);
$assert($builds + 1 === $state->selectorMatchCache->connectedElementKeyBuilds, 'invalidation clears shared element identities with style memos');

// Which devices read an element is one answer for all its rules: more rules
// limited to a device must not walk its ancestors again.
$counting = new class('x') extends DOMElement {
    public static int $reads = 0;

    public function getAttribute(string $name): string
    {
        self::$reads += str_starts_with($name, 'data-blocks-engine-') ? 1 : 0;
        return parent::getAttribute($name);
    }
};
$readsFor = static function (int $rules) use ($counting, $assert): int {
    $document = new DOMDocument();
    $document->registerNodeClass(DOMElement::class, $counting::class);
    $document->loadHTML('<!doctype html>' . str_repeat('<div>', 20) . '<p class="price">Price</p>' . str_repeat('</div>', 20));
    $static = array();
    for ( $rule = 0; $rule < $rules; ++$rule ) {
        $device = 0 === $rule % 2 ? 'desktop' : 'mobile';
        $static[] = array('selector' => '.price', 'declarations' => array('order' => (string) $rule), 'capture_devices' => array($device));
    }
    $state = new SourceStyleResolutionState();
    $state->installStylesheetAnalysis(array(), array(
        'static' => $static,
        'conditional' => array(), 'navigation_state' => array(), 'reveal_state' => array(),
        'image_shape' => array(), 'pseudo' => array(), 'custom_properties' => array(),
    ));
    $element = $document->getElementsByTagName('p')->item(0);
    $before = $counting::$reads;
    $assert((int) ceil($rules / 2) === count($state->matchingRules($element, 'static')), 'only rules for the device that reads the element match');
    return $counting::$reads - $before;
};
$few = $readsFor(2);
$many = $readsFor(40);
$assert($few > 0 && $few === $many, 'device lookups do not grow with the rules (2 rules: ' . $few . ', 40 rules: ' . $many . ')');
$document = new DOMDocument();
$document->registerNodeClass(DOMElement::class, $counting::class);
$document->loadHTML('<!doctype html>' . str_repeat('<div>', 20) . str_repeat('<p>Leaf</p>', 40) . str_repeat('</div>', 20));
// Keep the wrappers alive, as the source analysis does during compilation.
$elements = iterator_to_array($document->getElementsByTagName('*'));
$leaves = array_filter($elements, static fn (DOMElement $node): bool => 'p' === $node->tagName);
$leaves = array_values($leaves);
$state = new SourceStyleResolutionState();
$copies = $state->deviceCopies();
$before = $counting::$reads;
foreach ($leaves as $leaf) {
    $assert(array('desktop') === $copies->devicesReading($leaf), 'ungated text reads the desktop sheet');
}
$assert($counting::$reads - $before <= 2 * (40 + 22), 'siblings should not reread their shared device gates');
$leaves[0]->parentNode->setAttribute(CaptureEvidence::DEVICE_ONLY, 'mobile');
$state->invalidateSelectorMatches();
$assert(array('mobile') === $state->deviceCopies()->devicesReading($leaves[0]), 'invalidation refreshes inherited device gates');

$state->installStylesheetAnalysis(array(), array(
    'static' => array(), 'navigation_state' => array(), 'reveal_state' => array(),
    'image_shape' => array(), 'pseudo' => array(), 'custom_properties' => array(),
    'conditional' => array(array(
        'selector' => 'body', 'conditions' => array('@media (prefers-color-scheme: dark)'),
        'cascadedDeclarations' => array('--ink' => 'white'),
    )),
));
foreach ($leaves as $leaf) {
    for ($repeat = 0; $repeat < 5; ++$repeat) {
        $assert(array('--ink' => true) === $state->liveColorSchemeProperties($leaf), 'dark palette token is inherited');
    }
}
$assert(count($elements) === $state->colorSchemePropertyReads, 'each element reads its own conditional rules once');

$state->installStylesheetAnalysis(array(), array(
    'static' => array(
        array('selector' => 'p', 'declarations' => array('color' => 'red')),
        array('selector' => 'p', 'customPropertyReferences' => array('--ink')),
    ),
    'conditional' => array(), 'navigation_state' => array(), 'reveal_state' => array(),
    'image_shape' => array(), 'pseudo' => array(), 'custom_properties' => array(),
));
$before = $state->selectorMatchCache->candidateRuleChecks;
foreach ($leaves as $leaf) {
    $assert(1 === count($state->matchingRules($leaf, 'static-conditional-pseudo-readers')), 'only the variable reader remains a candidate');
}
$assert(1 === $state->selectorMatchCache->candidateRuleChecks - $before, 'the shared subject candidate list excludes nonreaders');
echo "Source style element identity passed.\n";
