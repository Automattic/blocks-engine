<?php
declare(strict_types=1);

/**
 * WrapperCoalescer, exercised without an HtmlCompilation (#1935).
 *
 * coalescedSingleGroupWrapper() used to gate on one multi-term boolean
 * expression that returned a bare `null` on disqualification. Its
 * replacement, coalescingDisposition(), names each disqualification reason.
 * This file asserts specific reasons directly — the "individually testable"
 * half of the fix — the way runtime-island-analyzer.php and
 * element-conversion-prelude.php already test their collaborators without a
 * full document transform.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormControlMetadataBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\PseudoFormAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperCoalescer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\RuntimeSelectorState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutGeometryState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolutionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\SourceBlockCreatorFixture;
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
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $element = $document->getElementsByTagName('body')->item(0)?->firstElementChild;
    if ( $element instanceof DOMElement ) {
        return $element;
    }
    throw new RuntimeException('No element parsed');
};

/**
 * @param array<int,string> $runtimeDomSelectors
 * @param array<string, Closure> $overrides
 */
$makeCoalescer = static function (array $runtimeDomSelectors = array(), array $overrides = array(), array $selectors = array(), ?HtmlTransformerSession &$session = null) use ($elementFrom): WrapperCoalescer {
    $runtime = new Runtime();
    $session = new HtmlTransformerSession($runtime, new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()));

    $selectorState = new RuntimeSelectorState(array_fill_keys($runtimeDomSelectors, true), array_fill_keys($runtimeDomSelectors, true), array());
    $session->installRuntimeSelectorState($selectorState);

    $sourceDocument = new DOMDocument();
    $sourceDocument->loadHTML('<?xml encoding="utf-8" ?><body></body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $sourceBody = $sourceDocument->getElementsByTagName('body')->item(0);
    if ( ! $sourceBody instanceof DOMElement ) {
        throw new RuntimeException('No source body parsed');
    }
    $session->installAuthorStyleAnalysis(new AuthorStyleAnalysis('', '', array(), $sourceBody));
    $session->authorStyleAnalysis()->installStyleRules(array_map(static fn (string $selector, int $order): array => array(
        'order' => $order,
        'selectors' => array(array('selector' => $selector, 'parsed' => \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::parse($selector))),
        'declarations' => array('color' => 'red'),
    ), $selectors, array_keys($selectors)));
    $session->installLayoutGeometryState(new LayoutGeometryState());

    $sourceElementClassifier = new SourceElementClassifier();
    $metadataBuilder = new FormControlMetadataBuilder();
    $pseudoFormAnalyzer = new PseudoFormAnalyzer($metadataBuilder);
    $runtimeIslands = new RuntimeIslandAnalyzer($session, $sourceElementClassifier, $pseudoFormAnalyzer);

    $styleResolver = new StyleResolver($session,
        new StyleResolutionContext(
            static fn (string $selector): array => array(),
            static fn (string $className): string => $className,
            static fn (string $url): string => $url
        ),
        new HtmlTransformerAnalysisCache()
    );

    $createBlock = new SourceBlockCreatorFixture(static fn (string $name, array $attrs = array(), array $innerBlocks = array(), ?DOMElement $sourceElement = null): array => array_filter(array(
        'blockName' => $name,
        'attrs' => $attrs,
        'innerBlocks' => $innerBlocks,
    ), static fn (mixed $v): bool => array() !== $v));

    // Registered so `_source_provenance_id => 1` resolves to a digest that
    // matches `WrapperCoalescer`'s real `SourceDom::safeFallbackHtml()` call
    // against the `<p>Copy</p>` child every test wrapper below uses, letting
    // `sameSourceGroupChainLeaf()`'s real digest walk find the DOM child.
    $session->transformationProvenanceState()->registerSource(array('source_digest' => hash('sha256', SourceDom::safeFallbackHtml($elementFrom('<p>Copy</p>')))), false);

    $defaults = array(
        'soleElementChild' => static fn (DOMElement $e): ?DOMElement => $e->firstElementChild,
        'isImageOnlyAnchor' => static fn (DOMElement $e): bool => false,
        'preservesScriptStateWrapper' => static fn (DOMElement $e): bool => false,
    );
    $c = array_merge($defaults, $overrides);

    return new WrapperCoalescer(
        $sourceElementClassifier,
        $runtimeIslands,
        $styleResolver,
        $createBlock,
        $session,
        new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()),
        $c['soleElementChild'],
        $c['isImageOnlyAnchor'],
        $c['preservesScriptStateWrapper'],
        new \Automattic\BlocksEngine\PhpTransformer\Tests\Support\PatternTreeFixture()
    );
};

// A plain single-child div wrapper with no identity of its own coalesces into
// its child, and the reason names the successful path rather than a bare
// non-null return.
$plain = $makeCoalescer();
$wrapper = $elementFrom('<div><p>Copy</p></div>');
$childBlock = array('blockName' => 'core/group', 'attrs' => array(), 'innerBlocks' => array(), '_source_provenance_id' => 1);
$disposition = $plain->coalescingDisposition($wrapper, $childBlock);
$assert($disposition->isCoalesce(), 'plain-wrapper-coalesces');
$assert('single_child_wrapper_absorbed' === $disposition->reason, 'plain-wrapper-reason-names-success', $disposition->reason);
$built = $plain->coalescedSingleGroupWrapper($wrapper, array('blockName' => 'core/group', 'attrs' => array('className' => 'child'), 'innerBlocks' => array(), '_source_provenance_id' => 1));
$assert('core/group' === ($built['blockName'] ?? null), 'plain-wrapper-builds-child-block');

// Each of the following holds every other check permissive and flips exactly
// one authored signal, so the resulting disposition names that signal.
$span = $elementFrom('<span><p>Copy</p></span>');
$reason = $makeCoalescer()->coalescingDisposition($span, array('blockName' => 'core/group'))->reason;
$assert('unrepresentable_wrapper_tag' === $reason, 'non-div-wrapper-names-tag-reason', $reason);

$unsupportedChild = $makeCoalescer()->coalescingDisposition($elementFrom('<div><p>Copy</p></div>'), array('blockName' => 'core/paragraph'))->reason;
$assert('unsupported_child_block_name' === $unsupportedChild, 'unsupported-child-block-names-reason', $unsupportedChild);

$runtimeTargetWrapper = $elementFrom('<div class="mount"><p>Copy</p></div>');
$runtimeReason = $makeCoalescer(array('.mount'))->coalescingDisposition($runtimeTargetWrapper, array('blockName' => 'core/group'))->reason;
$assert('runtime_dom_target' === $runtimeReason, 'runtime-dom-target-names-reason', $runtimeReason);

$idWrapper = $elementFrom('<div id="hero"><p>Copy</p></div>');
$idReason = $makeCoalescer()->coalescingDisposition($idWrapper, array('blockName' => 'core/group'))->reason;
$assert('has_id_attribute' === $idReason, 'id-attribute-names-reason', $idReason);

$roleWrapper = $elementFrom('<div role="region"><p>Copy</p></div>');
$roleReason = $makeCoalescer()->coalescingDisposition($roleWrapper, array('blockName' => 'core/group'))->reason;
$assert('has_role_attribute' === $roleReason, 'role-attribute-names-reason', $roleReason);

$interactiveWrapper = $elementFrom('<div tabindex="0"><p>Copy</p></div>');
$interactiveReason = $makeCoalescer()->coalescingDisposition($interactiveWrapper, array('blockName' => 'core/group'))->reason;
$assert('has_interactive_attributes' === $interactiveReason, 'interactive-attribute-names-reason', $interactiveReason);

$dataWrapper = $elementFrom('<div data-state="open"><p>Copy</p></div>');
$dataReason = $makeCoalescer()->coalescingDisposition($dataWrapper, array('blockName' => 'core/group'))->reason;
$assert('has_data_attributes_without_proof' === $dataReason, 'data-attribute-names-reason', $dataReason);

$structureSignalReason = $makeCoalescer()->coalescingDisposition($elementFrom('<div class="card"><p>Copy</p></div>'), array('blockName' => 'core/group'))->reason;
$assert('has_structure_signals_without_proof' === $structureSignalReason, 'structure-signal-names-reason', $structureSignalReason);

// No `_source_provenance_id` and not a `core/image` child, so
// `matchingSourceChild()` never has a leaf to find — no override needed.
$missingChildReason = $makeCoalescer()->coalescingDisposition($elementFrom('<div><p>Copy</p></div>'), array('blockName' => 'core/group'))->reason;
$assert('missing_matching_source_child' === $missingChildReason, 'missing-source-child-names-reason', $missingChildReason);

$motionTokenReason = $makeCoalescer()->coalescingDisposition($elementFrom('<div class="slider"><p>Copy</p></div>'), array('blockName' => 'core/group'))->reason;
$assert('has_motion_structure_token' === $motionTokenReason, 'motion-structure-token-names-reason', $motionTokenReason);

// WrapperDecision (#7471) owns the guard table: every refusal names the
// stage whose guard produced it, and the table is the inventory of guards.
$stages = WrapperDecision::guardStages();
$assert(25 === count($stages), 'decision-guard-inventory-size', (string) count($stages));
$assert(array() === array_diff(array_unique(array_values($stages)), WrapperDecision::STAGES), 'decision-guards-belong-to-known-stages');
$stageCases = array(
    array('<div id="hero"><p>Copy</p></div>', 'core/group', 'has_id_attribute', WrapperDecision::STAGE_IDENTITY),
    array('<div tabindex="0"><p>Copy</p></div>', 'core/group', 'has_interactive_attributes', WrapperDecision::STAGE_IDENTITY),
    array('<div style="padding:4px"><p>Copy</p></div>', 'core/group', 'non_neutral_geometry_without_proof', WrapperDecision::STAGE_GEOMETRY),
    array('<span><p>Copy</p></span>', 'core/group', 'unrepresentable_wrapper_tag', WrapperDecision::STAGE_RESTATEMENT),
    array('<div><p>Copy</p></div>', 'core/group', 'missing_matching_source_child', WrapperDecision::STAGE_RESTATEMENT),
);
foreach ($stageCases as [$html, $blockName, $expectedReason, $expectedStage]) {
    $decided = $makeCoalescer()->decision()->decide($elementFrom($html), array('blockName' => $blockName));
    $assert($decided->isPreserve() && $expectedReason === $decided->reason, 'decision-reason-' . $expectedReason, $decided->reason);
    $assert($expectedStage === $decided->stage, 'decision-stage-' . $expectedReason, (string) $decided->stage);
    $assert(($stages[$decided->reason] ?? null) === $decided->stage, 'decision-stage-matches-inventory-' . $expectedReason);
}
$scriptState = $makeCoalescer(array(), array('preservesScriptStateWrapper' => static fn (DOMElement $e): bool => true))
    ->decision()->decide($elementFrom('<div><p>Copy</p></div>'), array('blockName' => 'core/group', '_source_provenance_id' => 1));
$assert('preserves_script_state' === $scriptState->reason && WrapperDecision::STAGE_IDENTITY === $scriptState->stage, 'decision-preflight-script-state', $scriptState->reason);
$coalesced = $makeCoalescer()->decision()->decide($elementFrom('<div><p>Copy</p></div>'), array('blockName' => 'core/group', '_source_provenance_id' => 1));
$assert($coalesced->isCoalesce() && null === $coalesced->stage, 'decision-coalesce-has-no-refusing-stage');
// Inherited-text values guard.
$textWrapper = $elementFrom('<div><p>Copy</p></div>');
$assert(! $makeCoalescer()->decision()->inheritedTextValues($textWrapper, array())->isCoalesce(), 'inherited-text-empty');
$assert($makeCoalescer()->decision()->inheritedTextValues($textWrapper, array('color' => 'red'))->isCoalesce(), 'inherited-text-restated');

$geometry = 'be-inline-geometry-0123456789abcdef';
$geometryGroup = array(
    'blockName' => 'core/group',
    'attrs' => array('className' => $geometry),
    'innerBlocks' => array(array('blockName' => 'core/paragraph')),
    'innerContent' => array('<div class="surface">', null, '</div>'),
);
$coalescer = $makeCoalescer();
$assert(null === $coalescer->groupWrapperDescriptor($geometryGroup), 'attribute-only-geometry-keeps-core-projection');
$geometryGroup['innerContent'][0] = '<div class="surface ' . $geometry . '">';
$assert(null !== $coalescer->groupWrapperDescriptor($geometryGroup), 'saved-geometry-is-render-safe-to-fold');
$geometryGroup['attrs']['className'] .= ' be-inline-geometry-fedcba9876543210';
$assert(null === $coalescer->groupWrapperDescriptor($geometryGroup), 'every-geometry-token-must-be-saved');

if ( array() !== $failures ) {
    foreach ( $failures as $failure ) {
        fwrite(STDERR, $failure . PHP_EOL);
    }
    fwrite(STDERR, count($failures) . " wrapper coalescer disposition test(s) failed\n");
    exit(1);
}

$wideWrapper = $elementFrom('<div><div>' . str_repeat('<span>Copy</span>', 128) . '</div></div>');
if ($plain->selectorMatchingSurvivesWrapperCoalescing($wideWrapper, $wideWrapper->firstElementChild)) {
    throw new RuntimeException('A selector-survival proof outside its element budget must preserve the wrapper.');
}
// An element below the fold keeps its attributes and siblings: only a rule
// that can read a folded box above it is matched against it, before and after.
$links = '';
$rules = array();
for ($i = 0; $i < 40; ++$i) {
    $links .= '<a class="link-' . $i . '">Copy</a>';
    array_push($rules, '.link-' . $i, 'section .link-' . $i);
}
$card = $elementFrom('<section><div class="card"><div class="meta">' . $links . '</div></div></section>')->firstElementChild;
$coalescer = $makeCoalescer(array(), array(), $rules, $session);
if (!$coalescer->selectorMatchingSurvivesWrapperCoalescing($card, $card->firstElementChild, true)) throw new RuntimeException('Rules that name no folded box survive the fold.');
$matches = $session->sourceStyleResolutionState()->selectorMatchCache->matchExecutions;
if ($matches > 40 * 6) throw new RuntimeException('A fold must not match every rule against every element below it: ' . $matches);
foreach (array('.card > .meta > .link-3', '.card .meta .link-3', ':is(.card .meta) .link-3', 'section > div > div > a') as $rule) {
    if ($makeCoalescer(array(), array(), array_merge($rules, array($rule)))->selectorMatchingSurvivesWrapperCoalescing($card, $card->firstElementChild, true)) throw new RuntimeException('A rule that reads both boxes above an element must keep them: ' . $rule);
}
echo 'Wrapper coalescer disposition tests: ' . $assertions . " passed\n";
