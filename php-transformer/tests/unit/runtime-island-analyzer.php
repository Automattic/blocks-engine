<?php
declare(strict_types=1);

/**
 * RuntimeIslandAnalyzer, exercised without an HtmlTransformer.
 *
 * While this was `RuntimeIslandTrait` no such test was possible: every method
 * resolved against the transformer's `$this`, so asserting "an id matching a
 * behavioral runtime selector is a DOM target, but the same id matching only a
 * presentational animation selector is not" required transforming a document
 * with the right script evidence and stylesheet attached.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormControlMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PseudoFormAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\RuntimeDomState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\RuntimeSelectorState;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assertions = 0;
$failures   = array();
$assert     = static function (bool $condition, string $label, string $detail = '') use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']' . ('' !== $detail ? ': ' . $detail : '');
    }
};

$elementFrom = static function (string $html): DOMElement {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    foreach ($doc->getElementsByTagName('body')->item(0)->childNodes as $node) {
        if ($node instanceof DOMElement) {
            return $node;
        }
    }
    throw new RuntimeException('No element parsed');
};

/**
 * @param array<int,string> $domSelectors
 * @param array<int,string> $presentationalSelectors
 */
$makeAnalyzer = static function (array $domSelectors = array(), array $presentationalSelectors = array(), array $overrides = array()): RuntimeIslandAnalyzer {
    // Behavioral evidence mirrors the DOM selectors unless a selector is
    // declared presentational-only, which is exactly the distinction
    // isPresentationalRuntimeSelector() exists to make.
    $behavioral = array();
    foreach ($domSelectors as $selector) {
        if ( ! in_array($selector, $presentationalSelectors, true) ) {
            $behavioral[$selector] = true;
        }
    }
    $selectors = new RuntimeSelectorState(
        array_fill_keys($domSelectors, true),
        $behavioral,
        array()
    );

    $defaults = array(
        'attr'             => static fn (DOMElement $e, string $n): string => $e->getAttribute($n),
        'eventMetadata'    => static fn (DOMElement $e): array => array(),
        'dedupe'           => static fn (array $rows): array => array_values($rows),
    );
    $c = array_merge($defaults, $overrides);
    $session = $c['session'] ?? new HtmlTransformerSession(new Runtime(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()));
    $session->installRuntimeSelectorState($selectors);

    $metadataBuilder = new FormControlMetadataBuilder();
    $pseudoFormAnalyzer = new PseudoFormAnalyzer($metadataBuilder);
    return new RuntimeIslandAnalyzer($session, new SourceElementClassifier(), $pseudoFormAnalyzer);
};

// An id or class named by a runtime selector is a DOM target.
$byId = $makeAnalyzer(array('#mount'));
$assert($byId->isRuntimeDomTarget($elementFrom('<div id="mount"></div>')), 'id-selector-is-runtime-target');
$assert(! $byId->isRuntimeDomTarget($elementFrom('<div id="other"></div>')), 'unlisted-id-is-not-runtime-target');

$byClass = $makeAnalyzer(array('.widget'));
$assert($byClass->isRuntimeDomTarget($elementFrom('<div class="a widget b"></div>')), 'class-selector-is-runtime-target');

// A selector that is only presentational animation evidence does not make the
// element a runtime target. This is the distinction that keeps CSS-animated
// decoration out of runtime-island preservation.
$presentational = $makeAnalyzer(array('.fade'), array('.fade'));
$assert(! $presentational->isRuntimeDomTarget($elementFrom('<div class="fade"></div>')), 'presentational-only-selector-is-not-runtime-target');

// Bounded selector grammar: shapes accepted as runtime evidence.
foreach (array('#app', '.panel', 'div.panel', '[data-widget]', 'div[data-widget]', 'canvas', 'svg', 'button') as $ok) {
    $assert(RuntimeSelectorVocabulary::isBoundedScriptSelector($ok), 'bounded-selector-' . $ok);
}
$assert(RuntimeSelectorVocabulary::isBoundedScriptSelector('[data-x-stage][data-x-trigger]'), 'bounded-compound-data-selector');
foreach (array('div > span', '*', 'div:hover', '', 'div p') as $bad) {
    $assert(! RuntimeSelectorVocabulary::isBoundedScriptSelector($bad), 'unbounded-selector-rejected-' . ($bad === '' ? 'empty' : $bad));
}

// Attribute-selector matching drives data-attribute preservation, but never for
// canvas, form, script, or form controls.
$dataAttr = $makeAnalyzer(array('[data-widget]'));
$assert($dataAttr->retainsDataAttributeRuntimeTargetInShell($elementFrom('<div data-widget="1"></div>')) && ! $dataAttr->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<div data-widget="1"></div>')), 'empty data-attribute mount point keeps its hook in a layout shell');
$assert($dataAttr->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<ul data-widget="1"></ul>')), 'data-attribute-target-preserved');
$assert(! $dataAttr->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<canvas data-widget="1"></canvas>')), 'canvas-excluded-from-data-attribute-preservation');
$assert(! $dataAttr->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<form data-widget="1"></form>')), 'form-excluded-from-data-attribute-preservation');
$assert(! $dataAttr->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<input data-widget="1">')), 'form-control-excluded-from-data-attribute-preservation');
$compoundTarget = $makeAnalyzer(array('[data-x-stage][data-x-trigger]'));
$assert(
    ! $compoundTarget->shouldPreserveDataAttributeRuntimeTarget($elementFrom('<button type="button" data-x-trigger>Open menu</button>'))
        && $compoundTarget->retainsDataAttributeRuntimeTargetInShell($elementFrom('<div data-x-stage data-x-trigger></div>')),
    'compound data selectors require every simple selector before preserving a runtime target'
);

// Bounded attribute capture is truncated and keeps data-* alongside identity.
$attrs = $makeAnalyzer()->boundedRuntimeTargetAttributes($elementFrom('<div id="i" class="c" role="tab" data-k="' . str_repeat('x', 300) . '"></div>'));
$assert('i' === ($attrs['id'] ?? ''), 'bounded-attributes-keep-id');
$assert('tab' === ($attrs['role'] ?? ''), 'bounded-attributes-keep-role');
$assert(160 === strlen($attrs['data-k'] ?? ''), 'bounded-attributes-truncate-to-160');

// An app-shell root needs both multiple runtime targets and a root token; a
// generic wrapper with targets but no token is not a shell.
$shell = $makeAnalyzer(array('.target'));
$assert(
    ! $shell->shouldPreserveRuntimeAppShell($elementFrom('<div class="wrapper"><span class="target"></span><span class="target"></span></div>')),
    'targets-without-app-root-token-are-not-a-shell'
);
$assert(
    $shell->shouldPreserveRuntimeAppShell($elementFrom('<div id="workspace"><span class="target"></span><span class="target"></span></div>')),
    'app-root-token-with-targets-is-a-shell'
);
$assert(
    ! $shell->shouldPreserveRuntimeAppShell($elementFrom('<div id="workspace"><span class="target"></span></div>')),
    'single-target-is-not-a-shell'
);

// A global shell landmark is never treated as a runtime app shell.
$assert(
    ! $shell->shouldPreserveRuntimeAppShell($elementFrom('<header id="workspace"><span class="target"></span><span class="target"></span></header>')),
    'global-shell-landmark-is-not-a-runtime-app-shell'
);

// Native retention is limited to semantic wrappers with no interactive descendants.
// Every container is asked, so one without a signal must not match its
// descendants against the runtime selectors.
$counting = new class('x') extends DOMElement {
    public static int $reads = 0;

    public function getAttribute(string $name): string
    {
        ++self::$reads;
        return parent::getAttribute($name);
    }
};
$readsFor = static function (int $descendants) use ($counting, $shell, $assert): int {
    $doc = new DOMDocument();
    $doc->registerNodeClass(DOMElement::class, $counting::class);
    $doc->loadHTML('<body><div class="wrapper">' . str_repeat('<span class="note">Text</span>', $descendants) . '</div></body>');
    $wrapper = $doc->getElementsByTagName('div')->item(0);
    $before = $counting::$reads;
    $assert(! $shell->shouldPreserveRuntimeAppShell($wrapper), 'plain-container-is-not-an-app-shell');
    return $counting::$reads - $before;
};
$few = $readsFor(2);
$many = $readsFor(200);
$assert($few === $many, 'plain-container-does-not-inspect-every-descendant', '2 descendants: ' . $few . ' reads, 200 descendants: ' . $many);
$surface = '<span class="target"></span><span class="target"></span>';
$assert($shell->shouldPreserveRuntimeAppShell($elementFrom('<div>' . $surface . '<p contenteditable="true">Edit</p></div>')), 'editable-descendant-is-a-workspace-surface');
$assert(! $shell->shouldPreserveRuntimeAppShell($elementFrom('<div>' . $surface . '<p contenteditable="false">Read</p></div>')), 'non-editable-descendant-is-no-surface');
$assert($shell->shouldPreserveRuntimeAppShell($elementFrom('<div>' . $surface . '<canvas></canvas></div>')), 'canvas-descendant-is-a-workspace-surface');
$assert(! $shell->shouldPreserveRuntimeAppShell($elementFrom('<div>' . $surface . '<noscript><canvas></canvas></noscript></div>')), 'inert-canvas-is-no-surface');

$retain = $makeAnalyzer();
$assert($retain->canRetainRuntimeDomContractNatively($elementFrom('<section><p>text</p></section>'), 'core/group'), 'semantic-wrapper-retains-natively');
$assert(! $retain->canRetainRuntimeDomContractNatively($elementFrom('<div><p>text</p></div>'), 'core/group'), 'generic-div-does-not-retain-natively');
$assert(! $retain->canRetainRuntimeDomContractNatively($elementFrom('<section><button>go</button></section>'), 'core/group'), 'interactive-descendant-blocks-native-retention');
$assert(! $retain->canRetainRuntimeDomContractNatively($elementFrom('<section><p>t</p></section>'), 'core/image'), 'unsupported-block-name-does-not-retain');

// Block materialization delegates the complete runtime DOM recording decision.
$blockRuntimeSession = new HtmlTransformerSession(new Runtime(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()));
$runtimeDom = $blockRuntimeSession->runtimeDomState();
$blockRuntime = $makeAnalyzer(array('#mount'), array(), array(
    'session' => $blockRuntimeSession,
));
$assert($blockRuntime->recordBlockRuntimeDomContract($elementFrom('<section id="mount"><p>text</p></section>'), 'core/group'), 'runtime-block-contract-recorded');
$assert(array(array('block_name' => 'core/group', 'tag' => 'section', 'selector' => '#mount')) === $runtimeDom->preservations(), 'runtime-block-native-preservation-recorded');
$assert(! $blockRuntime->recordBlockRuntimeDomContract($elementFrom('<input id="mount">'), 'core/group'), 'runtime-form-control-block-contract-excluded');

// The neutral-flow contract is opt-in: existing component lowerings retain
// their broader safety policy, while light-DOM wrappers reject runtime/slots.
$ordinary = $makeAnalyzer();
$assert($ordinary->isSafeTransparentCustomElement($elementFrom('<size-watcher data-var="x"><header><a href="/">Logo</a></header></size-watcher>'), false, true), 'ordinary-flow-is-safe');
foreach ( array(
    '<size-watcher role="region"><header>Logo</header></size-watcher>',
    '<size-watcher><header slot="header">Logo</header></size-watcher>',
    '<size-watcher><slot>Logo</slot></size-watcher>',
    '<size-watcher><template shadowrootmode="open"><header>Logo</header></template></size-watcher>',
    '<size-watcher><header onclick="update()">Logo</header></size-watcher>',
    '<size-watcher><header data-wp-interactive="app">Logo</header></size-watcher>',
    '<size-watcher><header>Logo</header></size-watcher><script>customElements.define("size-watcher", class extends HTMLElement {});</script>',
) as $unsafe ) {
    $assert(! $ordinary->isSafeTransparentCustomElement($elementFrom($unsafe), false, true), 'non-neutral-flow-is-unsafe', $unsafe);
}
$assert(! $makeAnalyzer(array('#runtime-header'))->isSafeTransparentCustomElement($elementFrom('<size-watcher><header id="runtime-header">Logo</header></size-watcher>'), false, true), 'captured-runtime-target-is-unsafe');

// Cached data compounds must preserve the original full-scan result and order.
$dataElement = $elementFrom('<div data-match="yes" data-miss="no" data-owned="yes" data-x="yes" data-is="yes" data-unused="yes"></div>');
$author = new AuthorStyleAnalysis('', '', array(), $dataElement->ownerDocument->getElementsByTagName('body')->item(0));
$dataSession = new HtmlTransformerSession(new Runtime(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()));
$dataSession->installAuthorStyleAnalysis($author);
$dataAnalyzer = $makeAnalyzer(array(), array(), array('session' => $dataSession));
$rules = array(array('selectors' => array_map(
    static fn (string $selector): array => array('selector' => $selector, 'parsed' => CssSelectorMatcher::parse($selector)),
    array('[data-match="yes"] > span', '[data-miss="yes"]', '[data-owned]', ':not([data-x])', ':is([data-is], [data-absent])', ':not([data-absent])', '.no-data')
)));
$author->installStyleRules($rules);
$dataSession->authorSelectorProjectionState()->ensureAttributeMarker($dataElement->getNodePath(), '[data-owned]');
$fullScan = static function () use ($author, $dataSession, $dataElement): array {
    $attributes = array();
    $sourceAttributes = SourceAttribute::staticAttributes(SourceDom::htmlAttributes($dataElement));
    foreach ($author->styleRules() as $rule) {
        foreach ($rule['selectors'] as $selector) {
            foreach ($selector['parsed']['compounds'] ?? array() as $compound) {
                $names = CssSelectorCompoundInspector::dataAttributeNames($compound);
                if (array() === $names) continue;
                $parsed = array_replace($selector['parsed'], array('compounds' => array($compound), 'combinators' => array(), 'pseudo_state_suffix_span' => null));
                if (!($parsed['supported'] ?? false) || !CssSelectorMatcher::matches($dataElement, $parsed)['matches']) continue;
                $marker = $dataSession->authorSelectorProjectionState()->attributeMarker($dataElement->getNodePath() ?? '', $selector['selector']);
                if ('' !== $marker) continue;
                foreach (array_intersect_key($sourceAttributes, array_flip($names)) as $name => $value) {
                    $attributes[$name] = $value;
                }
            }
        }
    }
    return $attributes;
};
$expected = $fullScan();
$assert(array('data-match' => 'yes', 'data-is' => 'yes') === $expected, 'full-scan-data-selector-fixture');
$assert($expected === $dataAnalyzer->runtimeAttributesCarriedBy($dataElement, 'core/group'), 'cached-data-compounds-equal-full-scan');
$assert(6 === count($author->dataAttributeSelectorCompounds()), 'only-data-compounds-are-cached');
$assert($expected === $dataAnalyzer->runtimeAttributesCarriedBy($dataElement, 'core/group'), 'cached-data-compounds-reused');
$author->installStyleRules(array(array('selectors' => array(array('selector' => '[data-unused]', 'parsed' => CssSelectorMatcher::parse('[data-unused]'))))));
$assert(array('data-unused' => 'yes') === $dataAnalyzer->runtimeAttributesCarriedBy($dataElement, 'core/group'), 'reinstall-invalidates-data-compounds');
$assert($fullScan() === $dataAnalyzer->runtimeAttributesCarriedBy($dataElement, 'core/group'), 'reinstalled-data-compounds-equal-full-scan');
$author->installStyleRules(array());
$assert(array() === $author->dataAttributeSelectorCompounds() && array() === $dataAnalyzer->runtimeAttributesCarriedBy($dataElement, 'core/group'), 'empty-install-clears-data-compounds');

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Runtime island analyzer tests: ' . $assertions . " passed\n";
