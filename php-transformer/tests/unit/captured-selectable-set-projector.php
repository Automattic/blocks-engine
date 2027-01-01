<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedSelectableSetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ($condition) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};

$project = static function (array $files): array {
    return (new CapturedSelectableSetProjector())->project($files);
};
$codes = static function (array $result): array {
    return array_values(array_filter(array_map(static fn(array $row): string => (string) ($row['code'] ?? ''), $result['diagnostics'] ?? array())));
};
$member = static function (int $index, string $label, string $html, string $status = 'captured', bool $truncated = false, array $trigger = array(), array $set = array()): array {
    return array(
        'status' => $status,
        'kind' => 'selectable-set',
        'trigger' => array_merge(array('selector' => 'body > main > div > button:nth-of-type(' . ($index + 1) . ')', 'tag' => 'button', 'label' => $label, 'ariaHaspopup' => '', 'dataBindings' => array()), $trigger),
        'dialog' => array(
            'selector' => 'body > main > div:nth-of-type(2)',
            'tag' => 'div',
            'html' => $html,
            'htmlBytes' => strlen($html),
            'htmlTruncated' => $truncated,
        ),
        'set' => array_merge(array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => $index), $set),
    );
};
$files = static function (string $html, array $states): array {
    return array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components($states))),
        ), JSON_UNESCAPED_SLASHES)),
    );
};

$initialSource = static fn(string $heading, string $extra = ''): string => '<html><body><main><div><button type="button">Alpha</button><button type="button">Beta</button><button type="button"><span>03</span><span>Gamma</span></button></div><div><h2>' . $heading . '</h2><p>Initial content</p></div>' . $extra . '</main></body></html>';
$initialStates = array($member(0, 'Alpha', '<div><h2>Alpha</h2></div>', 'captured', false, array(), array('size' => 3)), $member(1, 'Beta', '<div><h2>Beta</h2></div>', 'captured', false, array(), array('size' => 3)));
$initial = $project($files($initialSource('Gamma'), $initialStates));
$assert(3 === substr_count((string) $initial['files'][0]['content'], 'role="tabpanel"'), 'initial panel heading corroborates the unprobed source member');
$incomplete = $project($files($initialSource('Alpha'), $initialStates));
$assert(2 === substr_count((string) $incomplete['files'][0]['content'], 'role="tabpanel"'), 'an unprobed inactive last member is not recovered after incomplete probing');
$multiSibling = $project($files($initialSource('Gamma', '<aside>After</aside>'), $initialStates));
$assert(!str_contains((string) $multiSibling['files'][0]['content'], 'data-blocks-engine-tabs-flow='), 'three-sibling layouts do not receive an unsupported display-contents order projection');
foreach (array('click-failed', 'no-dialog') as $status) {
    $reported = $project($files($initialSource('Gamma'), array_merge($initialStates, array($member(2, 'Gamma', '', $status, false, array(), array('size' => 3))))));
    $assert(2 === substr_count((string) $reported['files'][0]['content'], 'role="tabpanel"'), 'a reported ' . $status . ' member is never recovered from the initial region');
}

$source = '<html><body><main><div><button type="button">Alpha</button><button type="button">Beta</button></div><div><p>Select an item</p></div></main></body></html>';
$alphaHtml = '<div><h2>Alpha</h2><p>Alpha specification</p></div>';
$betaHtml = '<div><h2>Beta</h2><p>Beta specification</p></div>';
$captured = $project($files($source, array($member(0, 'Alpha', $alphaHtml), $member(1, 'Beta', $betaHtml))));
$markup = (string) ($captured['files'][0]['content'] ?? '');
$assert(1 === ($captured['projected_count'] ?? 0), 'two captured members project one selectable set');
$assert(str_contains($markup, 'data-blocks-engine-captured-selectable-set="true"'), 'the shared region is marked as a captured selectable set');
$assert(str_contains($markup, 'role="tablist"') && str_contains($markup, 'aria-label="Items"'), 'the projection emits an accessible tablist');
$assert(! str_contains($markup, 'data-blocks-engine-tablist-presentation="hidden"'), 'a distinct source trigger row keeps a visible tablist');
$assert(str_contains($markup, 'role="tab"') && str_contains($markup, '>Alpha<') && str_contains($markup, '>Beta<'), 'member labels become tab names');
$assert(str_contains($markup, 'Alpha specification') && str_contains($markup, 'Beta specification'), 'each captured region is inlined as a tab panel');
$assert(! str_contains($markup, 'Select an item'), 'the frozen placeholder is replaced');
$assert(str_contains($markup, 'data-blocks-engine-tablist-row='), 'a distinct source trigger row is linked onto the projected tablist');

$rowSource = '<html><body><main><div class="step-row" style="display:flex;width:1216px"><button type="button">Alpha</button><button type="button">Beta</button></div><div class="detail"><p>Select an item</p></div></main></body></html>';
$rowCaptured = $project($files($rowSource, array($member(0, 'Alpha', $alphaHtml), $member(1, 'Beta', $betaHtml))));
$rowMarkup = (string) ($rowCaptured['files'][0]['content'] ?? '');
$assert(1 === preg_match('/role="tablist"[^>]*class="step-row"/', $rowMarkup) || 1 === preg_match('/class="step-row"[^>]*role="tablist"/', $rowMarkup), 'the tablist inherits the source trigger row class');
$assert(str_contains($rowMarkup, 'display:flex') && str_contains($rowMarkup, 'width:1216px'), 'the tablist inherits the source trigger row inline geometry');
$assert(2 === substr_count($rowMarkup, 'data-blocks-engine-tablist-row='), 'the surviving trigger row and tablist share one row identity');

$fragmentSource = '<main><div><button type="button">Alpha</button><button type="button">Beta</button></div><div><p>Select an item</p></div></main>';
$fragment = $project($files($fragmentSource, array($member(0, 'Alpha', $alphaHtml), $member(1, 'Beta', $betaHtml))));
$fragmentMarkup = (string) ($fragment['files'][0]['content'] ?? '');
$assert(1 === ($fragment['projected_count'] ?? 0), 'a body-less document still projects one set');
$assert(! str_contains($fragmentMarkup, 'Select an item') && str_contains($fragmentMarkup, 'Alpha specification'), 'a body-less document replaces the shared region instead of appending');
$assert(! in_array('captured_selectable_set_region_appended', $codes($fragment), true), 'a matched body-less region does not emit the append diagnostic');
$assert(1 === substr_count($markup, 'aria-selected="true"'), 'exactly one tab starts selected');

$failed = $project($files($source, array(
    $member(0, 'Alpha', $alphaHtml),
    $member(1, 'Beta', $betaHtml),
    $member(2, 'Gamma', '<div><p>Gamma</p></div>', 'click-failed'),
    $member(3, 'Delta', '<div><p>Delta</p></div>', 'no-dialog'),
)));
$failedMarkup = (string) ($failed['files'][0]['content'] ?? '');
$assert(1 === ($failed['projected_count'] ?? 0), 'failed members do not prevent projection of captured siblings');
$assert(! str_contains($failedMarkup, 'Gamma') && ! str_contains($failedMarkup, 'Delta'), 'click-failed and no-dialog members do not become controls');
$assert(in_array('captured_selectable_set_member_failed', $codes($failed), true), 'click-failed members emit an honest diagnostic');
$assert(1 === count(array_filter($codes($failed), static fn(string $code): bool => 'captured_selectable_set_member_failed' === $code)), 'a no-dialog probe is not counted as a failed member');
$assert(in_array('captured_selectable_set_candidate_rejected', $codes($failed), true), 'a disproved selectable-set candidate is recorded as rejected');

$disproved = $project($files($source, array(
    array(
        'status' => 'no-dialog',
        'kind' => 'selectable-set',
        'trigger' => array('tag' => 'button', 'label' => 'Phone. Phone. Select a country code'),
        'set' => array('size' => 2, 'index' => 0),
        'error' => 'no shared-region candidate',
    ),
    array(
        'status' => 'no-dialog',
        'kind' => 'selectable-set',
        'trigger' => array('tag' => 'button', 'label' => 'Phone. Phone. Select a country code'),
        'set' => array('size' => 2, 'index' => 1),
        'error' => 'no shared-region candidate',
    ),
)));
$disprovedMarkup = (string) ($disproved['files'][0]['content'] ?? '');
$disprovedLoss = array_values(array_filter($disproved['diagnostics'] ?? array(), static function (array $row): bool {
    return 'warning' === ($row['severity'] ?? '')
        || 'unsupported_loss' === ($row['loss_class'] ?? '')
        || in_array($row['code'] ?? '', array('captured_selectable_set_member_failed', 'captured_interaction_capture_gap'), true);
}));
$rejected = array_values(array_filter($disproved['diagnostics'] ?? array(), static fn(array $row): bool => 'captured_selectable_set_candidate_rejected' === ($row['code'] ?? '')));
$rejectedContext = is_array($rejected[0]['context'] ?? null) ? $rejected[0]['context'] : array();
$assert(0 === ($disproved['projected_count'] ?? -1), 'a disproved selectable-set candidate does not project tabs');
$assert($source === $disprovedMarkup || str_contains($disprovedMarkup, 'Select an item'), 'a disproved candidate leaves the static HTML in place');
$assert(array() === $disprovedLoss, 'a no-dialog-only selectable set is not an unsupported capture gap');
$assert(1 === count($rejected) && 'info' === ($rejected[0]['severity'] ?? ''), 'a disproved candidate is one info record, not a loss');
$assert(2 === ($rejectedContext['status_counts']['no-dialog'] ?? -1), 'status_counts count recorded no-dialog outcomes');
$assert(0 === ($rejectedContext['status_counts']['click-failed'] ?? -1) && 0 === ($rejectedContext['status_counts']['captured'] ?? -1), 'status_counts do not invent other statuses');
$assert(2 === ($rejectedContext['recorded_state_count'] ?? -1) && 0 === ($rejectedContext['captured_state_count'] ?? -1), 'a rejected candidate records the outcomes capture actually produced');

$clickFailedOnly = $project($files($source, array(
    $member(0, 'Alpha', $alphaHtml, 'click-failed'),
)));
$clickFailedGaps = array_values(array_filter($clickFailedOnly['diagnostics'] ?? array(), static fn(array $row): bool => 'captured_selectable_set_member_failed' === ($row['code'] ?? '')));
$assert(1 === count($clickFailedGaps) && 'warning' === ($clickFailedGaps[0]['severity'] ?? ''), 'a click-failed member still reports one capture gap');
$assert(! in_array('captured_selectable_set_candidate_rejected', $codes($clickFailedOnly), true), 'click-failed is not recorded as a rejected candidate');

$truncatedHtml = '<div><p>Huge</p></div>';
$truncated = $project($files($source, array(
    $member(0, 'Alpha', $alphaHtml),
    array_merge($member(1, 'Beta', $truncatedHtml), array('dialog' => array(
        'selector' => 'body > main > div:nth-of-type(2)',
        'tag' => 'div',
        'html' => $truncatedHtml,
        'htmlBytes' => strlen($truncatedHtml),
        'htmlTruncated' => true,
    ))),
)));
$assert(0 === ($truncated['projected_count'] ?? -1), 'a truncated sibling leaves fewer than two members and does not project');
$assert(in_array('captured_selectable_set_member_truncated', $codes($truncated), true), 'truncated members emit a diagnostic');
$assert(in_array('captured_selectable_set_insufficient_members', $codes($truncated), true), 'a set that drops below two members is reported');

$dialogOnly = $project($files($source, array(array(
    'status' => 'captured',
    'kind' => 'dialog',
    'trigger' => array('selector' => 'body > main > div > button', 'tag' => 'button', 'label' => 'Open', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
    'dialog' => array('html' => '<div><p>Dialog</p></div>', 'htmlBytes' => strlen('<div><p>Dialog</p></div>'), 'htmlTruncated' => false),
))));
$assert(0 === ($dialogOnly['projected_count'] ?? -1) && array() === $codes($dialogOnly), 'dialog-kind states are ignored without diagnostics');

$nineteen = array();
for ($index = 0; $index < 19; ++$index) {
    $html = '<div><h2>Item ' . $index . '</h2><p>' . str_repeat('spec ', 20) . $index . '</p></div>';
    $nineteen[] = $member($index, 'Item ' . $index, $html);
}
$large = $project($files($source, $nineteen));
$largeMarkup = (string) ($large['files'][0]['content'] ?? '');
$assert(1 === ($large['projected_count'] ?? 0), 'nineteen captured members still project as one set');
$assert(19 === substr_count($largeMarkup, 'role="tabpanel"'), 'all nineteen region states are inlined');
$assert(str_contains($largeMarkup, 'Item 0') && str_contains($largeMarkup, 'Item 18'), 'first and last member labels are present');

$dialogLimit = (new CapturedDialogProjector())->project($files($source, $nineteen));
$assert(0 === ($dialogLimit['projected_count'] ?? -1), 'selectable-set states do not count toward the captured-dialog page limit');
$assert(! in_array('captured_interaction_state_limit_exceeded', $codes($dialogLimit), true), 'nineteen selectable-set states do not trip the dialog state cap');

$scripted = $project($files($source, array(
    $member(0, 'Alpha', '<div><p>Safe</p><script>window.x=1</script><form action="https://evil.example"><p>Kept</p></form></div>'),
    $member(1, 'Beta', $betaHtml),
)));
$scriptedMarkup = (string) ($scripted['files'][0]['content'] ?? '');
$assert(str_contains($scriptedMarkup, 'Safe') && str_contains($scriptedMarkup, 'Kept'), 'sanitized region content is retained');
$assert(! str_contains($scriptedMarkup, 'window.x') && ! str_contains($scriptedMarkup, 'evil.example') && ! str_contains($scriptedMarkup, '<script'), 'executable markup and form endpoints are stripped');

$videoFrame = '<iframe src="https://www.youtube-nocookie.com/embed/aBcDeFgHiJk?rel=0" title="Demo video" width="1152" height="648" allowfullscreen="" loading="lazy" onload="x()" srcdoc-x="1" data-be-safe-iframe="1"></iframe>';
$framed = $project($files($source, array(
    $member(0, 'Alpha', '<div><p>Intro</p><div class="aspect-video">' . $videoFrame . '</div></div>'),
    $member(1, 'Beta', '<div><p>Other</p><iframe src="http://insecure.example/x"></iframe><iframe srcdoc="<p>x</p>" src="https://example.test/y"></iframe><iframe src="javascript:alert(1)" data-be-safe-iframe="1"></iframe></div>'),
)));
$framedMarkup = (string) ($framed['files'][0]['content'] ?? '');
$assert(str_contains($framedMarkup, 'src="https://www.youtube-nocookie.com/embed/aBcDeFgHiJk?rel=0"') && str_contains($framedMarkup, 'width="1152"') && str_contains($framedMarkup, 'title="Demo video"'), 'a plain https video iframe survives in a projected panel');
$assert(! str_contains($framedMarkup, 'onload') && ! str_contains($framedMarkup, 'data-be-safe-iframe'), 'event handlers and the internal marker never reach the output');
$assert(1 === substr_count($framedMarkup, '<iframe'), 'insecure, srcdoc, and javascript iframes are still removed, even with a spoofed marker');

$unmatched = $project($files('<html><body><main><p>No region</p></main></body></html>', array($member(0, 'Alpha', $alphaHtml), $member(1, 'Beta', $betaHtml))));
$unmatchedMarkup = (string) ($unmatched['files'][0]['content'] ?? '');
$assert(1 === ($unmatched['projected_count'] ?? 0), 'an unmatched region still projects by appending');
$assert(str_contains($unmatchedMarkup, 'Alpha specification'), 'appended tabs still carry captured content');
$assert(in_array('captured_selectable_set_region_appended', $codes($unmatched), true), 'unmatched regions emit an append diagnostic');

$idSource = '<html><body><main><section><h1>Heading</h1><div role="tablist"><button type="button" role="tab" id="t-:r1:-trigger-one">Alpha</button><button type="button" role="tab" id="t-:r1:-trigger-two">Beta</button></div><div role="tabpanel" id="t-:r1:-content-one"><p>Select an item</p></div></section><footer><p>After the tabs</p></footer></main></body></html>';
$idMember = static fn(int $index, string $label, string $html): array => $member($index, $label, $html, 'captured', false, array('selector' => '#t-\\:r1\\:-trigger-' . (0 === $index ? 'one' : 'two')), array('selector' => 'body > main > section > div:nth-of-type(1)'));
$idStates = array_map(static function (array $state): array {
    $state['dialog']['selector'] = '#t-\\:r1\\:-content-one';
    return $state;
}, array($idMember(0, 'Alpha', $alphaHtml), $idMember(1, 'Beta', $betaHtml)));
$byId = $project($files($idSource, $idStates));
$byIdMarkup = (string) ($byId['files'][0]['content'] ?? '');
$assert(1 === ($byId['projected_count'] ?? 0), 'a region selected by a CSS-escaped id projects one set');
$assert(! in_array('captured_selectable_set_region_appended', $codes($byId), true), 'a CSS-escaped id region is matched in place rather than appended');
$assert(! str_contains($byIdMarkup, 'Select an item') && str_contains($byIdMarkup, 'Alpha specification') && str_contains($byIdMarkup, 'Beta specification'), 'the id-selected region is replaced by the captured panels');
$assert(false !== strpos($byIdMarkup, 'Alpha specification') && strpos($byIdMarkup, 'Alpha specification') < strpos($byIdMarkup, 'After the tabs'), 'the captured panels stay inside the source layout instead of trailing the document');

$graphicSource = '<html><body><main><div><svg><g><text>FR1</text><text>1,530 ft²</text></g><g><text>FR2</text><text>1,530 ft²</text></g></svg></div><div><p>Select a zone</p></div></main></body></html>';
$graphicTrigger = static function (int $index, string $label): array {
    return array(
        'selector' => 'body > main > div:nth-of-type(1) > svg > g:nth-of-type(' . ($index + 1) . ')',
        'tag' => 'g',
        'label' => $label,
        'ariaHaspopup' => '',
        'dataBindings' => array(),
    );
};
$graphicSet = array('selector' => 'body > main > div:nth-of-type(1) > svg', 'size' => 2);
$graphic = $project($files($graphicSource, array(
    $member(0, 'FR11,530 ft²', $alphaHtml, 'captured', false, $graphicTrigger(0, 'FR11,530 ft²'), $graphicSet),
    $member(1, 'FR21,530 ft²', $betaHtml, 'captured', false, $graphicTrigger(1, 'FR21,530 ft²'), $graphicSet),
)));
$graphicMarkup = (string) ($graphic['files'][0]['content'] ?? '');
$assert(1 === ($graphic['projected_count'] ?? 0), 'graphic-host members still project one selectable set');
$assert(str_contains($graphicMarkup, 'data-blocks-engine-tablist-presentation="hidden"'), 'triggers inside a graphic host hide the projected tablist');
$assert(! str_contains($graphicMarkup, 'data-blocks-engine-tablist-row='), 'graphic-host triggers do not project a visible trigger-row identity onto the tablist');
$assert(! str_contains($graphicMarkup, 'display:none') && ! str_contains($graphicMarkup, 'display: none'), 'the hidden tablist does not use display:none');
$assert(str_contains($graphicMarkup, 'role="tablist"') && 2 === substr_count($graphicMarkup, 'role="tab"'), 'the hidden tablist remains an accessible tab control');
$assert(str_contains($graphicMarkup, '>FR1 1,530 ft') && str_contains($graphicMarkup, '>FR2 1,530 ft'), 'graphic-host labels keep element-separated text');
$assert(! str_contains($graphicMarkup, '>FR11,530'), 'run-together graphic-host labels are not kept');

// Inactive panels a tab library leaves behind (empty, hidden, labelled by this set's own triggers) are removed.
$leftoverSource = '<html><body><main><div class="root"><div role="tablist"><button type="button" role="tab" id="t-alpha">Alpha</button><button type="button" role="tab" id="t-beta">Beta</button><button type="button" role="tab" id="t-gamma">Gamma</button></div><div role="tabpanel" aria-labelledby="t-alpha"><p>Select an item</p></div><div role="tabpanel" aria-labelledby="t-beta" hidden=""></div><div role="tabpanel" aria-labelledby="t-gamma" hidden=""><p>Kept: has text</p></div><div role="tabpanel" aria-labelledby="other-set" hidden=""></div></div></main></body></html>';
$leftoverStates = array(
    $member(0, 'Alpha', '<div><h2>Alpha</h2></div>', 'captured', false, array('selector' => '#t-alpha', 'id' => 't-alpha', 'role' => 'tab'), array('selector' => 'body > main > div > div:nth-of-type(1)')),
    $member(1, 'Beta', '<div><h2>Beta</h2></div>', 'captured', false, array('selector' => '#t-beta', 'id' => 't-beta', 'role' => 'tab'), array('selector' => 'body > main > div > div:nth-of-type(1)')),
);
foreach ($leftoverStates as &$leftoverState) {
    $leftoverState['dialog']['selector'] = 'body > main > div > div:nth-of-type(2)';
}
unset($leftoverState);
$leftover = $project($files($leftoverSource, $leftoverStates));
$leftoverMarkup = (string) $leftover['files'][0]['content'];
$assert(str_contains($leftoverMarkup, 'aria-label="Items"'), 'the set still projects its own native tab list');
$assert(! str_contains($leftoverMarkup, 'aria-labelledby="t-beta"'), 'an empty hidden source panel labelled by a member trigger is removed');
$assert(str_contains($leftoverMarkup, 'aria-labelledby="t-gamma"'), 'a labelled source panel that holds text is kept');
$assert(str_contains($leftoverMarkup, 'aria-labelledby="other-set"'), 'an empty panel labelled by an unrelated trigger is kept');

// Both semantic tab states capture a different view of the same source panel.
$sharedSource = '<html><body><main><div id="shared-tabs" role="tablist"><button id="alpha-tab" role="tab" aria-controls="shared-panel">Alpha</button><button id="beta-tab" role="tab" aria-controls="shared-panel">Beta</button><button id="unobserved-tab" role="tab" aria-controls="shared-panel">Unobserved</button></div><div id="shared-panel" role="tabpanel" aria-labelledby="alpha-tab">Initial panel</div></main><aside id="shared-panel-2">Unrelated content</aside></body></html>';
$semanticFiles = static function (string $html, array $states) use ($files): array {
    $input = $files($html, array());
    $report = json_decode($input[2]['content'], true);
    $report['pages'][0]['components'] = array(array(
        'kind' => 'tabs',
        'selector' => '#shared-tabs',
        'status' => 'captured',
        'initial' => 'tab-1',
        'states' => $states,
    ));
    $input[2]['content'] = json_encode($report);
    return $input;
};
$sharedStates = array(
    array('id' => 'tab-0', 'html' => '<div id="shared-panel" role="tabpanel" aria-labelledby="alpha-tab">Alpha specification</div>'),
    array('id' => 'tab-1', 'html' => '<div id="shared-panel" role="tabpanel" aria-labelledby="beta-tab">Beta specification</div>'),
);
$shared = $project($semanticFiles($sharedSource, $sharedStates));
$assert(1 === $shared['projected_count'], 'semantic tabs that share a source panel still project');
$sharedMarkup = (string) $shared['files'][0]['content'];
$sharedDocument = HtmlSerialization::parseDocument($sharedMarkup);
$sharedXPath = new DOMXPath($sharedDocument);
$alphaTarget = $sharedDocument->getElementById('alpha-tab')?->getAttribute('aria-controls');
$betaTarget = $sharedDocument->getElementById('beta-tab')?->getAttribute('aria-controls');
$assert('shared-panel' === $alphaTarget && $alphaTarget !== $betaTarget, 'each tab controls a different panel, retaining the original ID once');
$assert('Alpha specification' === $sharedDocument->getElementById((string) $alphaTarget)?->textContent, 'the first tab controls its captured content');
$assert('Beta specification' === $sharedDocument->getElementById((string) $betaTarget)?->textContent, 'the second tab controls its captured content');
$assert(2 === $sharedXPath->query('//*[@role="tabpanel"]')->length && !str_contains($sharedMarkup, 'Initial panel'), 'the shared source panel is replaced by exactly the two captured panels');
$ids = array_map(static fn(DOMElement $element): string => $element->getAttribute('id'), iterator_to_array($sharedXPath->query('//*[@id]')));
$assert(count($ids) === count(array_unique($ids)), 'panel IDs do not collide with one another or unrelated document IDs');
$assert(null === $sharedDocument->getElementById('unobserved-tab'), 'the unobserved sibling tab is still pruned');
$assert('1' === $sharedDocument->getElementsByTagName('main')->item(0)->getAttribute(CapturedSelectableSetProjector::ACTIVE_TAB_ATTRIBUTE), 'the observed initial tab retains its position');
$sharedBlocks = (new HtmlTransformer())->transform($sharedMarkup)->toArray()['serialized_blocks'];
$assert(str_contains($sharedBlocks, '<!-- wp:tabs') && 2 === substr_count($sharedBlocks, '<!-- wp:tab-panel '), 'the shared-panel import lowers to native tabs with both states');

$nestedSource = str_replace('<button id="alpha-tab" role="tab" aria-controls="shared-panel">Alpha</button>', '<div role="tab"><button id="alpha-tab" role="tab" aria-controls="shared-panel">Alpha</button></div>', $sharedSource);
$nestedStates = $sharedStates;
$nestedStates[0]['id'] = 'tab-1';
$nestedStates[1]['id'] = 'tab-2';
$nested = $project($semanticFiles($nestedSource, $nestedStates));
$assert(0 === $nested['projected_count'] && $nestedSource === $nested['files'][0]['content'], 'pruning an unobserved ancestor cannot detach an observed tab');

$rootTargetSource = str_replace('id="shared-panel" role="tabpanel"', 'role="tabpanel"', $sharedSource);
$rootTargetSource = str_replace('aria-controls="shared-panel"', 'aria-controls="shared-tabs"', $rootTargetSource);
$rootTargetStates = array_map(static function (array $state): array {
    $state['html'] = str_replace('id="shared-panel"', 'id="shared-tabs"', $state['html']);
    return $state;
}, $sharedStates);
$rootTarget = $project($semanticFiles($rootTargetSource, $rootTargetStates));
$assert(0 === $rootTarget['projected_count'] && $rootTargetSource === $rootTarget['files'][0]['content'], 'a panel replacement cannot remove the tablist itself');

$insideSource = '<html><body><main><div></div><div id="details"><div class="inside-row"><button id="inside-alpha">Alpha</button><button id="inside-beta">Beta</button></div></div></main></body></html>';
$inside = $project($files($insideSource, array(
    $member(0, 'Alpha', $alphaHtml, 'captured', false, array('selector' => '#inside-alpha')),
    $member(1, 'Beta', $betaHtml, 'captured', false, array('selector' => '#inside-beta')),
)));
$insideMarkup = (string) $inside['files'][0]['content'];
$assert(1 === $inside['projected_count'] && 2 === substr_count($insideMarkup, 'role="tabpanel"'), 'triggers inside the replaced region still project two panels');
$assert(!str_contains($insideMarkup, 'data-blocks-engine-tablist-row='), 'a detached trigger row is not linked as a surviving source row');

if (0 !== $failures) {
    fwrite(STDERR, "captured-selectable-set-projector failed: {$failures} failure(s), {$passes} pass(es)\n");
    exit(1);
}
echo "OK: captured-selectable-set-projector passed ({$passes} assertions)\n";
