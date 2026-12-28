<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CaptureReceiptReport;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;

$failures = 0;
$case = '';
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$case): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, 'FAIL [' . $case . ']: ' . $message . ('' !== $detail ? "\n" . substr($detail, 0, 1600) : '') . PHP_EOL);
    }
};

$projector = new CapturedDialogProjector();
$compiler = new ArtifactCompiler();
$binding = array();
$dialogHtml = '<nav aria-label="Site"><a href="/features">Features</a></nav>';
$codes = static function (array $result): array {
    return array_values(array_filter(array_map(static fn(array $row): string => (string) ($row['code'] ?? ''), $result['diagnostics'] ?? array())));
};
$state = static function (array $trigger) use ($dialogHtml): array {
    return array(
        'status' => 'captured',
        'trigger' => $trigger,
        'dialog' => array('html' => $dialogHtml, 'htmlBytes' => strlen($dialogHtml), 'htmlTruncated' => false),
    );
};
$captureFiles = static function (array $pages, array $statesByUrl): array {
    $routes = array();
    $pageRows = array();
    $reportPages = array();
    foreach ($pages as $url => $html) {
        $path = $pages === array() ? 'website/index.html' : 'website/' . trim(parse_url($url, PHP_URL_PATH) ?: '/', '/') . '/index.html';
        if ('website//index.html' === $path || 'website/index.html' === $path) {
            $path = 'website/index.html';
        }
        $routes[] = array('url' => $url, 'path' => $path);
        $pageRows[] = array('path' => $path, 'content' => $html);
        $reportPages[] = array('sourceUrl' => $url, 'components' => captured_components($statesByUrl[$url] ?? array()));
    }
    $pageRows[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes), JSON_UNESCAPED_SLASHES));
    $pageRows[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => $reportPages), JSON_UNESCAPED_SLASHES));
    return $pageRows;
};

$scopedHtml = '<html><body><div data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="mobile">'
    . '<div id="scope-toggle" role="button" tabindex="0" aria-label="Menu" data-blocks-engine-capture-disclosure-label="Menu" aria-haspopup="dialog" aria-controls="scope-panel" data-blocks-engine-capture-dialog-trigger="scope-panel"><span></span><span></span><span></span></div>'
    . '<div id="scope-panel" hidden data-blocks-engine-capture-dialog-panel="scope-panel"><button data-blocks-engine-capture-dialog-close="scope-panel">Close</button><p>Scoped content</p></div></div>'
    . '<script data-blocks-engine-capture-disclosure-runtime>document.querySelectorAll("[data-blocks-engine-capture-dialog-trigger]").forEach(function(node){node.addEventListener("click",function(){document.getElementById(node.getAttribute("aria-controls")).hidden=false;});});</script></body></html>';
$scopedFiles = $captureFiles(array('https://example.test/' => $scopedHtml), array('https://example.test/' => array($state(array('selector' => '#scope-toggle', 'tag' => 'div', 'label' => 'Menu', 'ariaHaspopup' => 'dialog')))));

$bindingTrigger = array('selector' => 'body > header > nav > a:nth-of-type(2)', 'tag' => 'a', 'ariaHaspopup' => 'dialog', 'label' => 'Contact', 'dataBindings' => array('data-popupid' => 'contact'));
$bindingHtml = '<html><body><header><nav><a href="/">Home</a><a role="button" aria-haspopup="dialog" data-popupid="contact">Contact</a></nav></header></body></html>';
$bindingFiles = $captureFiles(array('https://example.test/' => $bindingHtml), array('https://example.test/' => array($state($bindingTrigger))));

$largeFiles = $bindingFiles;
$largeReceipt = json_decode($largeFiles[1]['content'], true);
for ($route = 0; $route < 24000; ++$route) {
    $largeReceipt['routes'][] = array('url' => 'https://example.test/additional-route-' . $route, 'path' => 'website/additional-route-' . $route . '/index.html');
}
$largeFiles[1]['content'] = json_encode($largeReceipt, JSON_UNESCAPED_SLASHES);

$rejectedFiles = $largeFiles;
$rejectedFiles[1]['content'] = '{broken';
foreach ($rejectedFiles as &$rejectedFile) $rejectedFile['kind'] = str_ends_with($rejectedFile['path'], '.html') ? 'html' : 'json';
unset($rejectedFile);
$oversizedFiles = array(array('path' => 'capture-receipt.json', 'content' => str_repeat(' ', ArtifactNormalizer::MAX_REPORT_FILE_BYTES + 1)));
$invalidSchemaFiles = array(array('path' => 'capture-receipt.json', 'content' => '{"schema":"unknown","routes":[]}'));

$overlaySource = '<html><body><header><button id="menu" type="button" aria-controls="overlay" aria-label="Open menu" aria-expanded="false" data-blocks-engine-capture-disclosure-label="Open menu" data-blocks-engine-capture-dialog-trigger="overlay" aria-haspopup="dialog"><span></span><span></span><span></span></button><div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="overlay" data-blocks-engine-capture-dialog-panel="overlay"><div><button type="button">Close</button><nav><a href="/social">Social</a><a href="mailto:hello@example.test">Contact</a></nav></div></div></header></body></html>';
$overlayDialog = '<div><nav><a href="/social">Social</a><a href="mailto:hello@example.test">Contact</a></nav></div>';
$overlayState = array(
    'status' => 'captured',
    'trigger' => array('selector' => '#menu', 'tag' => 'button', 'label' => 'Open menu', 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('html' => $overlayDialog, 'htmlBytes' => strlen($overlayDialog), 'htmlTruncated' => false),
);

$menuTrigger = array(
    'selector' => 'body > div > div > div:nth-of-type(2) > header > nav > div > button',
    'tag' => 'button',
    'ariaHaspopup' => '',
    'label' => 'Menu',
    'dataBindings' => array(),
);
$responsiveHtml = '<html><body>'
    . '<div class="data-blocks-engine-capture-desktop-document"><div><div><div></div><div><header><nav><div><details><summary aria-label="Menu">Menu</summary></details></div></nav></header></div></div></div></div>'
    . '<div class="data-blocks-engine-capture-mobile-document"><div><div><div></div><div><header><nav><div><details><summary aria-label="Menu">Menu</summary></details></div></nav></header></div></div></div></div>'
    . '</body></html>';

$variantHtml = '<html><body>'
    . '<div class="site-document-variant-default"><header><button aria-label="Menu">Menu</button></header></div>'
    . '<div class="site-document-variant-mobile"><header><button aria-label="Menu">Menu</button></header></div>'
    . '</body></html>';

$homeHtml = '<html><body><div class="data-blocks-engine-capture-mobile-document"><button aria-label="Menu">Menu</button></div></body></html>';
$aboutHtml = '<html><body><div class="data-blocks-engine-capture-mobile-document"><button aria-label="Menu">Menu</button></div></body></html>';

$ambiguousHtml = '<html><body><header><button aria-label="Menu">Menu</button><button aria-label="Menu">Menu</button></header></body></html>';

$missingHtml = '<html><body><header><button aria-label="Search">Search</button></header></body></html>';

$selectorHtml = '<html><body><div class="data-blocks-engine-capture-mobile-document"><div><div><div></div><div><header><nav><div><button type="button">Open</button></div></nav></header></div></div></div></div></body></html>';
$selectorTrigger = array('selector' => 'body > div > div > div:nth-of-type(2) > header > nav > div > button', 'tag' => 'button', 'ariaHaspopup' => '', 'label' => '', 'dataBindings' => array());

// Retirement requires the published disclosure runtime body.
$publishedRuntime = trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js'));
$alteredRuntime = str_replace('function triggers(){', 'function triggers( ){', $publishedRuntime);
$closeRuntime = $publishedRuntime;
$closeTrigger = array('selector' => 'body > header > button', 'tag' => 'button', 'ariaHaspopup' => 'dialog', 'label' => 'Menu', 'dataBindings' => array());
$closeHtml = '<html><head><script data-blocks-engine-capture-disclosure-runtime="true">' . $closeRuntime . '</script></head><body><header><button type="button" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-haspopup="dialog" aria-label="Menu">Menu</button></header><button type="button" hidden data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0" aria-label="Close Menu">Close</button></body></html>';
$closeRows = $captureFiles(array('https://example.test/' => $closeHtml), array('https://example.test/' => array($state($closeTrigger))));
$closeRows[] = array('path' => 'website/index.inline-4.js', 'content' => $closeRuntime, 'source' => 'inline-script', 'source_path' => 'website/index.html');

$siblingHtml = str_replace('</body>', '<button type="button" hidden data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-9" aria-label="Close leftover">Close</button></body>', $closeHtml);

$panelDialog = '<div><button type="button" hidden data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0">Close</button><p>Panel</p></div>';
$panelState = array('status' => 'captured', 'trigger' => $closeTrigger, 'dialog' => array('html' => $panelDialog, 'htmlBytes' => strlen($panelDialog), 'htmlTruncated' => false));

// A capture that already wired its dialogs in the exported document: each
// trigger sits beside an in-place hidden panel with a hidden close helper. Both
// the matched trigger and one whose positional selector no longer matches must
// bind natively so the wiring runtime is retired.
$wiredRuntime = $publishedRuntime;
$wiredPanel = static fn (string $key, string $body): string => '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $body . '</div>';
$wiredHtml = '<html><head><script data-blocks-engine-capture-disclosure-runtime="true">' . $wiredRuntime . '</script></head><body><main>'
    . '<header><button type="button" aria-label="Menu" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-1" aria-controls="data-blocks-engine-capture-dialog-1" aria-expanded="false" aria-haspopup="menu">Menu</button>'
    . $wiredPanel('data-blocks-engine-capture-dialog-1', '<nav><a href="/a">Alpha</a></nav>') . '</header>'
    . '<section><div><button type="button" data-blocks-engine-capture-disclosure-label="Card title Open the record" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0" aria-expanded="false" aria-haspopup="dialog">Card title</button>'
    . '<button type="button" hidden data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0" aria-label="Close Card title">Close</button>'
    . $wiredPanel('data-blocks-engine-capture-dialog-0', '<div><h2>Record details</h2></div>') . '</div></section></main></body></html>';
$wiredStates = array(
    $state(array('selector' => 'body > main > header > button', 'tag' => 'button', 'ariaHaspopup' => 'menu', 'label' => 'Menu', 'dataBindings' => array())),
    array('status' => 'captured', 'trigger' => array('selector' => 'body > main > section > div:nth-of-type(3) > button', 'tag' => 'button', 'ariaHaspopup' => 'dialog', 'label' => 'Card title Open the record', 'dataBindings' => array()), 'dialog' => array('html' => '<div><h2>Record details</h2></div>', 'htmlBytes' => strlen('<div><h2>Record details</h2></div>'), 'htmlTruncated' => false)),
);
$wiredRows = $captureFiles(array('https://example.test/' => $wiredHtml), array('https://example.test/' => $wiredStates));
$wiredRows[] = array('path' => 'website/index.inline-5.js', 'content' => $wiredRuntime, 'source' => 'inline-script', 'source_path' => 'website/index.html');

$alteredWiredHtml = str_replace($publishedRuntime, $alteredRuntime, $wiredHtml);

$sharedTrigger = static fn(string $label): string => '<button type="button" aria-label="' . $label . '" data-blocks-engine-capture-disclosure-label="' . $label . '" data-blocks-engine-capture-dialog-trigger="shared" aria-controls="shared" aria-haspopup="dialog">' . $label . '</button>';
$sharedBody = $sharedTrigger('First') . $sharedTrigger('Second') . $wiredPanel('shared', '<div><p>Shared content</p></div>');
$sharedStates = array($state(array('selector' => 'body > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'First', 'ariaHaspopup' => 'dialog', 'dataBindings' => array())));

// One source popup opened by several buttons: the capture saves a copy per button under its own key,
// beside the device document's content. An inert import has removed the runtime that opened them.
$repeatedPanels = array('popup' => 'any', 'popup-2' => 'any', 'popup-3' => 'other');
$repeatedHtml = '<html><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="desktop"><main>'
    . implode('', array_map(static fn(string $key): string => '<div><button type="button" data-blocks-engine-capture-disclosure-label="Sign up" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-haspopup="dialog">Sign up</button></div>', array_keys($repeatedPanels))) . '</main>'
    . implode('', array_map(static fn(string $key, string $product): string => $wiredPanel($key, '<div><form><input type="hidden" name="product" value="' . $product . '"><input name="email" aria-label="Email"></form><div role="button" data-blocks-engine-capture-dialog-close="' . $key . '">Back</div></div>'), array_keys($repeatedPanels), $repeatedPanels))
    . '</div></body></html>';

$scopeHtml = '<html><body><div class="data-blocks-engine-capture-desktop-document">' . $sharedBody . '</div><div class="data-blocks-engine-capture-mobile-document">' . $sharedBody . '</div></body></html>';

$dialogParent = static function (string $markup): string {
    $dom = new DOMDocument();
    @$dom->loadHTML($markup);
    $dialog = $dom->getElementsByTagName('dialog')->item(0);
    return $dialog instanceof DOMElement && $dialog->parentNode instanceof DOMElement ? $dialog->parentNode->tagName . '.' . $dialog->parentNode->getAttribute('class') : '';
};
$reportButton = '<header><button type="button" aria-haspopup="dialog">Menu</button></header>';
$reportState = $state(array('selector' => 'header > button', 'tag' => 'button', 'label' => 'Menu', 'ariaHaspopup' => 'dialog'));
$oneDocumentHtml = '<html><body><div class="data-blocks-engine-capture-desktop-document"><p>Wide</p></div><div class="data-blocks-engine-capture-mobile-document">' . $reportButton . '</div></body></html>';
$dropdownState = $reportState;
$dropdownState['dialog']['presentation'] = 'dropdown';

$menuBody = '<div><div><a href="/parent">Parent</a><div><a href="/first">First child</a><a href="/second">Second child</a></div></div><div><a href="/other">Other</a></div></div>';
$menuHtml = '<html><body><header><button type="button" aria-haspopup="menu" aria-controls="menu" data-blocks-engine-capture-dialog-trigger="menu" data-blocks-engine-capture-disclosure-label="Menu">Menu</button>' . $wiredPanel('menu', $menuBody) . '</header><main><h1>Page</h1></main></body></html>';
$menuFiles = $captureFiles(array('https://example.test/' => $menuHtml), array('https://example.test/' => array($state(array('selector' => 'body > header > button', 'tag' => 'button', 'label' => 'Menu', 'ariaHaspopup' => 'menu', 'dataBindings' => array())))));

// Rows: scenario, capture files, projection options, expected outcome.
$cases = array(
    array('declared document wiring', $scopedFiles, array(), static function (array $projection, array $files) use ($assert, $scopedHtml, $codes, $compiler): void {
        $assert(0 === $projection['projected_count'] && $scopedHtml === $projection['files'][0]['content'], 'report hydration retains an already wired declared document panel in its source scope');
        $assert(empty($projection['native_runtime_replacements']) && array() === $codes($projection), 'retained scoped wiring emits no native replacement claim or unmatched-trigger finding: ' . json_encode(array('replacements' => $projection['native_runtime_replacements'] ?? null, 'diagnostics' => $projection['diagnostics'])));
        $scopedArtifact = array('entrypoint' => 'website/index.html', 'files' => $files);
        $scopedShared = $compiler->prepareShared($scopedArtifact);
        $scopedResult = $compiler->compose($scopedShared, $compiler->compilePreparedPages($scopedShared, $compiler->preparePages($scopedArtifact, $scopedShared)))->toArray();
        $scopedPlan = $scopedResult['source_reports']['wordpress_site_plan'];
        $scopedMarkup = implode('', array_column($scopedPlan['pages'], 'canonical_block_markup'));
        $assert(str_contains($scopedMarkup, 'role="button"') && str_contains($scopedMarkup, 'data-blocks-engine-capture-dialog-trigger="scope-panel"') && str_contains($scopedMarkup, 'data-blocks-engine-capture-dialog-panel="scope-panel"'), 'real staged compiler retains native trigger and panel selectors after report hydration');
        $assert(!str_contains($scopedMarkup, '<!-- wp:html ') && 'pass' === ($scopedResult['source_reports']['runtime_dependency_parity']['status'] ?? ''), 'scoped report-bearing dialog wiring has native blocks and proven runtime bindings');
    }),
    array('declarative trigger binding', $bindingFiles, array(), static function (array $projection) use ($assert, $codes, &$binding): void {
        $binding = $projection;
        $assert(1 === ($projection['projected_count'] ?? 0), 'declarative bindings still project one dialog');
        $assert(! in_array('captured_dialog_trigger_unmatched', $codes($projection), true), 'declarative bindings do not emit unmatched diagnostics');
        $assert(str_contains((string) $projection['files'][0]['content'], 'data-blocks-engine-captured-dialog="true"'), 'declarative bindings inject a captured dialog');
    }),
    array('large valid receipt', $largeFiles, array(), static function (array $projection, array $files) use ($assert, &$binding): void {
        $assert(strlen($files[1]['content']) > 2 * 1024 * 1024, 'large receipt fixture exceeds the former 2 MiB cutoff');
        // The source-owned receipt is deliberately unchanged; compare all projected output.
        $projection['files'][1] = $binding['files'][1];
        $assert($binding === $projection, 'large and small receipt dialog projections are identical');
    }),
    array('malformed receipt', $rejectedFiles, array('project' => false), static function (array $projection, array $files) use ($assert, $compiler): void {
        $rejectedDiagnostics = CaptureReceiptReport::diagnostics($files);
        $assert(null === CaptureReceiptReport::read($files) && 'capture_receipt_rejected' === ($rejectedDiagnostics[0]['code'] ?? ''), 'invalid receipt is rejected explicitly');
        $assert(7 === ($rejectedDiagnostics[0]['context']['bytes'] ?? null) && str_contains($rejectedDiagnostics[0]['message'], 'capture-receipt.json'), 'rejection identifies receipt path and actual byte size');
        $rejectedResult = $compiler->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
        $receiptLosses = array_values(array_filter($rejectedResult['fallbacks'], static fn(array $finding): bool => 'capture_receipt_rejected' === ($finding['diagnostic_code'] ?? null)));
        $assert(1 === count($receiptLosses) && 'content_loss' === ($receiptLosses[0]['loss_class'] ?? ''), 'receipt rejection enters countable conversion loss findings');
        $hostRejected = $compiler->compile(array(
            'entrypoint' => 'website/index.html',
            'reports' => array('capture-receipt.json'),
            'limits' => array('max_report_file_bytes' => 1),
            'files' => $files,
        ))->toArray();
        $hostLosses = array_values(array_filter($hostRejected['fallbacks'], static fn(array $finding): bool => 'capture_receipt_rejected' === ($finding['diagnostic_code'] ?? null)));
        $assert(1 === count($hostLosses) && 7 === ($hostLosses[0]['context']['bytes'] ?? null), 'receipt rejected by a smaller host report budget remains a counted loss with byte size');
    }),
    array('oversized receipt', $oversizedFiles, array('project' => false), static function (array $projection, array $files) use ($assert): void {
        $assert('report_budget_exceeded' === (CaptureReceiptReport::diagnostics($files)[0]['context']['reason'] ?? ''), 'receipt reader uses the host report ceiling');
    }),
    array('unknown receipt schema', $invalidSchemaFiles, array('project' => false), static function (array $projection, array $files) use ($assert): void {
        $assert(null === CaptureReceiptReport::read($files), 'receipt reader rejects unknown schemas');
    }),
    array('overlay not claimed by navigation', $captureFiles(array('https://example.test/overlay' => $overlaySource), array('https://example.test/overlay' => array($overlayState))), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(1 === ($projection['projected_count'] ?? -1) && str_contains((string) $projection['files'][0]['content'], 'data-blocks-engine-captured-dialog="true"') && str_contains((string) $projection['files'][0]['content'], 'Contact'), 'captured menu content remains available when native navigation cannot claim it');
    }),
    array('captured form ownership', $captureFiles(array('https://example.test/runtime-form' => '<html><body><header><nav><a href="/">Home</a><a role="button" aria-haspopup="dialog" data-popupid="contact">Contact</a></nav></header></body></html>'), array('https://example.test/runtime-form' => array(array(
        'status' => 'captured',
        'trigger' => $bindingTrigger,
        'dialog' => array('html' => '<div><form action="https://provider.example/forms"><input name="name"><script>window.provider=true</script></form></div>', 'htmlBytes' => strlen('<div><form action="https://provider.example/forms"><input name="name"><script>window.provider=true</script></form></div>'), 'htmlTruncated' => false),
    )))), array(), static function (array $projection, array $files) use ($assert): void {
        $markup = (string) ($projection['files'][0]['content'] ?? '');
        $assert(str_contains($markup, 'data-blocks-engine-runtime-form-owner="captured"'), 'sanitized captured forms retain explicit runtime ownership');
        $assert(! str_contains($markup, 'provider.example') && ! str_contains($markup, 'window.provider'), 'runtime ownership survives endpoint and script sanitization');
    }),
    array('rewritten responsive triggers', $captureFiles(array('https://example.test/' => $responsiveHtml), array('https://example.test/' => array($state($menuTrigger)))), array(), static function (array $projection, array $files) use ($assert, $projector, $codes): void {
        $responsiveAgain = $projector->project($files); // Run twice to check determinism.
        $assert(1 === ($projection['projected_count'] ?? 0), 'responsive document scopes project one dialog for equivalent rewritten triggers');
        $assert(array() === $codes($projection), 'responsive document scopes emit no trigger diagnostics');
        $assert($projection === $responsiveAgain, 'responsive trigger matching and generated identities are deterministic');
        $assert(1 === preg_match('/data-blocks-engine-triggers="([^"]+)"/', (string) $projection['files'][0]['content'], $triggerIds), 'responsive matches expose trigger ids');
        $assert(2 === count(preg_split('/\s+/', trim($triggerIds[1] ?? '')) ?: array()), 'each responsive document contributes one trigger');
    }),
    array('site document wrappers', $captureFiles(array('https://example.test/variant' => $variantHtml), array('https://example.test/variant' => array($state($menuTrigger)))), array(), static function (array $projection, array $files) use ($assert, $codes): void {
        $assert(1 === ($projection['projected_count'] ?? 0) && array() === $codes($projection), 'site document variant wrappers match one trigger per scope');
    }),
    array('only captured route', $captureFiles(
        array('https://example.test/' => $homeHtml, 'https://example.test/about' => $aboutHtml),
        array('https://example.test/' => array($state($menuTrigger)))
    ), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(1 === ($projection['projected_count'] ?? 0), 'route scoped matching projects only the captured route');
        $assert(str_contains((string) $projection['files'][0]['content'], 'data-blocks-engine-captured-dialog="true"'), 'the captured route receives the dialog');
        $assert(! str_contains((string) $projection['files'][1]['content'], 'data-blocks-engine-captured-dialog'), 'an uncaptured route does not receive another route trigger');
    }),
    array('both routes captured', $captureFiles(
        array('https://example.test/' => $homeHtml, 'https://example.test/about' => $aboutHtml),
        array('https://example.test/' => array($state($menuTrigger)), 'https://example.test/about' => array($state($menuTrigger)))
    ), array(), static function (array $projection, array $files) use ($assert, $codes): void {
        $assert(2 === ($projection['projected_count'] ?? 0) && array() === $codes($projection), 'each captured route binds its own dialog');
    }),
    array('ambiguous trigger', $captureFiles(array('https://example.test/ambiguous' => $ambiguousHtml), array('https://example.test/ambiguous' => array($state($menuTrigger)))), array(), static function (array $projection, array $files) use ($assert, $codes, $ambiguousHtml): void {
        $assert(0 === ($projection['projected_count'] ?? -1), 'ambiguous matches fail closed');
        $assert(in_array('captured_dialog_trigger_ambiguous', $codes($projection), true), 'ambiguous matches emit a fail-closed diagnostic');
        $assert(! str_contains((string) $projection['files'][0]['content'], 'data-blocks-engine-captured-dialog'), 'ambiguous matches do not inject a dialog');
        $assert($ambiguousHtml === $projection['files'][0]['content'], 'ambiguous matching does not mutate the source document');
    }),
    array('missing trigger', $captureFiles(array('https://example.test/missing' => $missingHtml), array('https://example.test/missing' => array($state($menuTrigger)))), array(), static function (array $projection, array $files) use ($assert, $codes): void {
        $assert(0 === ($projection['projected_count'] ?? -1), 'missing matches fail closed');
        $assert(in_array('captured_dialog_trigger_unmatched', $codes($projection), true), 'missing matches emit unmatched diagnostics');
    }),
    array('conflicting trigger metadata', $captureFiles(array('https://example.test/conflict' => '<html><body><header><button aria-label="Search">Open</button></header></body></html>'), array(
        'https://example.test/conflict' => array($state(array('selector' => 'body > header > button', 'tag' => 'button', 'ariaHaspopup' => '', 'label' => 'Menu', 'dataBindings' => array()))),
    )), array(), static function (array $projection, array $files) use ($assert, $codes): void {
        $assert(0 === ($projection['projected_count'] ?? -1), 'conflicting captured metadata vetoes a structural match');
        $assert(in_array('captured_dialog_trigger_unmatched', $codes($projection), true), 'a vetoed structural match does not fall through to weaker evidence');
    }),
    array('wrapper-normalized positional selector', $captureFiles(array('https://example.test/selector' => $selectorHtml), array('https://example.test/selector' => array($state($selectorTrigger)))), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(1 === ($projection['projected_count'] ?? 0), 'wrapper-normalized positional selectors match inside a responsive document');
    }),
    array('published close helper runtime', $closeRows, array(), static function (array $projection, array $files) use ($assert): void {
        $closeMarkup = (string) ($projection['files'][0]['content'] ?? '');
        $assert(1 === ($projection['projected_count'] ?? 0) && str_contains($closeMarkup, 'data-blocks-engine-add-close="true"'), 'a dialog without an in-panel close still gets the native close control');
        $assert(!str_contains($closeMarkup, 'data-blocks-engine-capture-dialog-close') && !str_contains($closeMarkup, 'data-blocks-engine-capture-disclosure-runtime'), 'a matched capture close helper and its runtime are removed');
        $assert(array() === array_values(array_filter($projection['files'], static fn (array $file): bool => 'website/index.inline-4.js' === ($file['path'] ?? ''))), 'the extracted disclosure script is omitted');
        $assert('native_dialog_close_replaces_capture_close_helper' === ($projection['native_runtime_replacements'][0]['reason'] ?? ''), 'replacement proof names the native dialog close');
    }),
    array('altered close helper runtime', $captureFiles(array('https://example.test/' => str_replace($publishedRuntime, $alteredRuntime, $closeHtml)), array('https://example.test/' => array($state($closeTrigger)))), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(0 === ($projection['projected_count'] ?? -1) && $files[0]['content'] === ($projection['files'][0]['content'] ?? null) && array() === ($projection['native_runtime_replacements'] ?? array()), 'an unrecognized disclosure body keeps its runtime, close helper and wiring unprojected');
    }),
    array('unmatched sibling close helper', $captureFiles(array('https://example.test/' => $siblingHtml), array('https://example.test/' => array($state($closeTrigger)))), array(), static function (array $projection, array $files) use ($assert): void {
        $siblingMarkup = (string) ($projection['files'][0]['content'] ?? '');
        $assert(!str_contains($siblingMarkup, 'data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0"') && str_contains($siblingMarkup, 'data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-9"') && str_contains($siblingMarkup, 'data-blocks-engine-capture-disclosure-runtime'), 'an unmatched close helper stays with its runtime');
    }),
    array('in-panel close helper', $captureFiles(array('https://example.test/' => $closeHtml), array('https://example.test/' => array($panelState))), array(), static function (array $projection, array $files) use ($assert): void {
        $panelMarkup = (string) ($projection['files'][0]['content'] ?? '');
        $assert(1 === substr_count($panelMarkup, 'data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0"') && str_contains($panelMarkup, '<dialog') && str_contains($panelMarkup, 'data-blocks-engine-capture-disclosure-runtime'), 'a matching close helper inside the projected dialog stays with its runtime');
        $assert(!str_contains($panelMarkup, 'data-blocks-engine-add-close'), 'an in-panel close is not duplicated by a generated close control');
    }),
    array('published runtime with two wired panels', $wiredRows, array(), static function (array $projection, array $files) use ($assert, $codes): void {
        $wiredMarkup = (string) ($projection['files'][0]['content'] ?? '');
        $assert(2 === substr_count($wiredMarkup, '<dialog'), 'wired panels become exactly one native dialog each', $wiredMarkup);
        $assert(!str_contains($wiredMarkup, 'data-blocks-engine-capture-dialog-panel') && !str_contains($wiredMarkup, 'data-blocks-engine-capture-dialog-close'), 'the in-place panels and close helpers are consumed');
        $assert(str_contains($wiredMarkup, 'Record details') && str_contains($wiredMarkup, 'Alpha'), 'the panel content is preserved');
        $assert(!str_contains($wiredMarkup, 'data-blocks-engine-capture-disclosure-runtime'), 'the wiring runtime is retired once every trigger is bound');
        $assert(array() === $codes($projection), 'no unmatched-trigger diagnostics are raised for wired triggers', implode(',', $codes($projection)));
        $assert(array() === array_values(array_filter($projection['files'], static fn (array $file): bool => 'website/index.inline-5.js' === ($file['path'] ?? ''))), 'the extracted wiring script is omitted');
    }),
    array('wired panel carrying another device\'s layout', array_map(static fn(array $row): array => array_replace($row, array('content' => str_replace('Record details', 'Record details' . str_repeat(' more', 14000), $row['content']))), $wiredRows), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(2 === substr_count((string) ($projection['files'][0]['content'] ?? ''), '<dialog'), 'a panel over 64 KB still becomes a native dialog');
    }),
    array('altered runtime with wired panels', $captureFiles(array('https://example.test/' => $alteredWiredHtml), array('https://example.test/' => $wiredStates)), array(), static function (array $projection, array $files) use ($assert): void {
        $assert(0 === ($projection['projected_count'] ?? -1) && $files[0]['content'] === ($projection['files'][0]['content'] ?? null) && array() === ($projection['native_runtime_replacements'] ?? array()), 'wired panels driven by an unrecognized disclosure body stay with that runtime');
    }),
    array('shared panel', $captureFiles(array('https://example.test/' => '<html><body>' . $sharedBody . '</body></html>'), array('https://example.test/' => $sharedStates)), array(), static function (array $projection, array $files) use ($assert): void {
        $sharedMarkup = (string) $projection['files'][0]['content'];
        preg_match('/data-blocks-engine-triggers="([^"]+)"/', $sharedMarkup, $sharedIds);
        $assert(1 === substr_count($sharedMarkup, '<dialog') && 2 === count(explode(' ', $sharedIds[1] ?? '')), 'all controls sharing one wired panel bind to one native dialog');
    }),
    array('repeated panels', $captureFiles(array('https://example.test/' => $repeatedHtml), array('https://example.test/' => array($state(array('selector' => 'main > div:nth-of-type(1) > button', 'tag' => 'button', 'label' => 'Sign up', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()))))), array(), static function (array $projection, array $files) use ($assert): void {
        $dom = new DOMDocument();
        @$dom->loadHTML((string) $projection['files'][0]['content']);
        $opened = array();
        foreach ($dom->getElementsByTagName('button') as $button) {
            foreach ($dom->getElementsByTagName('dialog') as $dialog) {
                if ($button->getAttribute('aria-controls') === $dialog->getAttribute('id') && in_array($button->getAttribute('id'), explode(' ', $dialog->getAttribute('data-blocks-engine-triggers')), true)) $opened[] = $dialog->getElementsByTagName('input')->item(0)?->getAttribute('value');
            }
        }
        $assert(2 === $dom->getElementsByTagName('dialog')->length, 'copies of one panel become one dialog, and a panel that submits something else stays its own', (string) $projection['files'][0]['content']);
        $assert(!str_contains((string) $projection['files'][0]['content'], 'data-blocks-engine-add-close'), 'a panel whose own control closed it gets no second close button');
        $assert(array('any', 'any', 'other') === $opened, 'each button opens the dialog that submits what its own panel did', json_encode($opened));
    }),
    array('shared panel in responsive scopes', $captureFiles(array('https://example.test/' => $scopeHtml), array('https://example.test/' => $sharedStates)), array(), static function (array $projection, array $files) use ($assert): void {
        $scopedMarkup = (string) $projection['files'][0]['content'];
        preg_match_all('/data-blocks-engine-triggers="([^"]+)"/', $scopedMarkup, $scopedIds);
        $boundIds = explode(' ', implode(' ', $scopedIds[1] ?? array()));
        $assert(2 === substr_count($scopedMarkup, '<dialog') && 4 === count($boundIds) && 4 === count(array_unique($boundIds)), 'responsive panels bind every scoped trigger with globally unique ids');
        $assert(!str_contains($scopedMarkup, 'data-blocks-engine-capture-dialog-panel'), 'responsive panels are consumed in their own scopes');
        $scopedDom = new DOMDocument();
        @$scopedDom->loadHTML($scopedMarkup);
        $scopedMounts = array();
        foreach ($scopedDom->getElementsByTagName('dialog') as $scopedDialog) $scopedMounts[] = $scopedDialog->parentNode instanceof DOMElement ? $scopedDialog->parentNode->getAttribute('class') : '';
        $assert(array('data-blocks-engine-capture-desktop-document', 'data-blocks-engine-capture-mobile-document') === $scopedMounts, 'each modal dialog mounts inside its triggers\' responsive document, keeping variant-scoped author rules: ' . json_encode($scopedMounts));
    }),
    array('modal spans responsive scopes', $captureFiles(array('https://example.test/' => '<html><body><div class="data-blocks-engine-capture-desktop-document">' . $reportButton . '</div><div class="data-blocks-engine-capture-mobile-document">' . $reportButton . '</div></body></html>'), array('https://example.test/' => array($reportState))), array(), static function (array $projection, array $files) use ($assert, $dialogParent): void {
        $assert(1 === $projection['projected_count'] && 'body.' === $dialogParent((string) $projection['files'][0]['content']), 'a captured dialog whose triggers sit in several responsive documents mounts on the body');
    }),
    array('modal in one responsive scope', $captureFiles(array('https://example.test/' => $oneDocumentHtml), array('https://example.test/' => array($reportState))), array(), static function (array $projection, array $files) use ($assert, $dialogParent): void {
        $assert(1 === $projection['projected_count'] && 'header.' === $dialogParent((string) $projection['files'][0]['content']), 'a captured modal travels with its header inside the responsive document');
    }),
    array('dropdown in one responsive scope', $captureFiles(array('https://example.test/' => $oneDocumentHtml), array('https://example.test/' => array($dropdownState))), array(), static function (array $projection, array $files) use ($assert, $dialogParent): void {
        $assert(1 === $projection['projected_count'] && 'header.' === $dialogParent((string) $projection['files'][0]['content']), 'a captured dropdown travels with its shared header for template extraction');
    }),
    array('wired nested submenu', $menuFiles, array('project' => false), static function (array $projection, array $files) use ($assert, $compiler): void {
        $compiledMenu = $compiler->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
        $assert(str_contains((string) ($compiledMenu['serialized_blocks'] ?? ''), '<!-- wp:navigation-submenu'), 'wired menu adoption retains native nested submenu semantics through compilation');
    }),
);
foreach ($cases as [$case, $files, $options, $expect]) {
    $expect(($options['project'] ?? true) ? $projector->project($files) : array(), $files);
}

if (0 !== $failures) {
    exit(1);
}
echo "captured-dialog-projector: ok\n";
