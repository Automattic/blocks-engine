<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ScrollStateProjector;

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
    return (new ScrollStateProjector())->project($files);
};
$codes = static function (array $result): array {
    return array_values(array_filter(array_map(static fn(array $row): string => (string) ($row['code'] ?? ''), $result['diagnostics'] ?? array())));
};
$scrollStateConfig = static function (string $html): ?array {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (! $loaded) {
        return null;
    }
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && 'true' === $element->getAttribute('data-blocks-engine-scroll-state')) {
            $config = json_decode($element->getAttribute('data-blocks-engine-scroll-state-config'), true);
            return is_array($config) ? $config : null;
        }
    }
    return null;
};
$toggle = static function (array $target, array $overrides = array()): array {
    return array_merge(array(
        'status' => 'captured',
        'target' => $target,
        'thresholdPx' => 80,
        'classes' => array('add' => array('sticky-animate'), 'remove' => array()),
        'styleTargets' => array(),
    ), $overrides);
};
$files = static function (array $pages, array $togglesByUrl, array $documentScopeClasses = array()): array {
    $routes = array();
    $pageRows = array();
    $reportPages = array();
    foreach ($pages as $url => $html) {
        $path = 'website/' . trim(parse_url($url, PHP_URL_PATH) ?: '/', '/') . '/index.html';
        if ('website//index.html' === $path) {
            $path = 'website/index.html';
        }
        $routes[] = array('url' => $url, 'path' => $path);
        $pageRows[] = array('path' => $path, 'content' => $html);
        $reportPages[] = array('sourceUrl' => $url, 'toggles' => $togglesByUrl[$url] ?? array());
    }
    // Receipt identity is validated by the shared reader; scroll report
    // payloads continue to be consumed structurally.
    $receipt = array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes);
    if (array() !== $documentScopeClasses) {
        $receipt['document_scope_classes'] = $documentScopeClasses;
    }
    $pageRows[] = array('path' => 'capture-receipt.json', 'content' => json_encode($receipt, JSON_UNESCAPED_SLASHES));
    $pageRows[] = array('path' => 'scroll-states.json', 'content' => json_encode(array('schema' => 'example-capture-tool/captured-scroll-states/v1', 'pages' => $reportPages), JSON_UNESCAPED_SLASHES));
    return $pageRows;
};

// --- phone document --------------------------------------------------------

$two = '<html><body><div class="cap-desktop"><header id="h">A</header></div><div class="cap-phone"><header id="h">B</header><div id="up">^</div></div></body></html>';
$scoped = $project($files(array('https://example.test/' => $two), array('https://example.test/' => array(
    $toggle(array('selector' => '#h', 'tag' => 'header', 'documentScopeClass' => 'cap-phone'), array('classes' => array('add' => array('phone-stuck'), 'remove' => array()))),
    $toggle(array('selector' => '#h', 'tag' => 'header')),
    $toggle(array('selector' => '#up', 'tag' => 'div', 'documentScopeClass' => 'cap-phone'), array('activate' => 'scroll-top', 'hideAfterMs' => 2000)),
)), array('cap-desktop', 'cap-phone')));
// Read as a document: libxml versions quote an attribute holding JSON differently.
$document = new DOMDocument();
$document->loadHTML((string) $scoped['files'][0]['content'], LIBXML_NOERROR);
$marked = array();
$configs = array();
foreach ((new DOMXPath($document))->query('//*[@data-blocks-engine-scroll-state-config]') as $element) {
    $marked[] = $element->getAttribute('id');
    $configs[] = (array) json_decode($element->getAttribute('data-blocks-engine-scroll-state-config'), true);
}
$assert(array('h', 'h', 'up') === $marked, 'Each document keeps its own marked chrome. Got: ' . json_encode($marked));
$assert(array('sticky-animate') === ($configs[0]['addClasses'] ?? null), 'What the phone was seen doing does not reach the desktop document.');
$assert(array('phone-stuck') === ($configs[1]['addClasses'] ?? null), 'The phone document replays what was seen there, over the shared observation.');
$assert('scroll-top' === ($configs[2]['activate'] ?? null) && !isset($configs[0]['activate']), 'A control that returns to the top says so; no other one does.');
$assert(2000 === ($configs[2]['hideAfterMs'] ?? null) && !isset($configs[0]['hideAfterMs']), 'A control that hides itself says when; no other one does.');

$phoneClass = 'data-blocks-engine-capture-mobile-document';
$renamed = $project($files(array('https://example.test/' => '<html><body><div class="data-blocks-engine-capture-desktop-document"><header id="h">A</header></div><div class="' . $phoneClass . '"><header id="h--data-blocks-engine-capture-mobile">B</header></div></body></html>'), array('https://example.test/' => array(
    $toggle(array('selector' => '#h', 'tag' => 'header', 'documentScopeClass' => $phoneClass)),
)), array('data-blocks-engine-capture-desktop-document', $phoneClass)));
$document = new DOMDocument();
$document->loadHTML((string) $renamed['files'][0]['content'], LIBXML_NOERROR);
$marked = (new DOMXPath($document))->query('//*[@data-blocks-engine-scroll-state-config]');
$assert(1 === $marked->length && 'h--data-blocks-engine-capture-mobile' === $marked->item(0)->getAttribute('id'), 'A phone element is found by its source id after the page renamed its copy.');

// --- id match -------------------------------------------------------------
$idHtml = '<html><body><header id="site-header" class="hdr"><img id="logo" style="max-height:100px" src="logo.png"></header></body></html>';
$idResult = $project($files(array('https://example.test/' => $idHtml), array('https://example.test/' => array(
    $toggle(array('selector' => '#site-header', 'tag' => 'header', 'id' => 'site-header'), array(
        'styleTargets' => array(array(
            'selector' => '#logo',
            'tag' => 'img',
            'id' => 'logo',
            'properties' => array('max-height' => array('rest' => '100px', 'scrolled' => '50px')),
        )),
    )),
))));
$assert(1 === ($idResult['projected_count'] ?? 0), 'an id-addressed target projects one scroll-state marker');
$markup = (string) ($idResult['files'][0]['content'] ?? '');
$assert(str_contains($markup, 'data-blocks-engine-scroll-state="true"'), 'the matched element receives the scroll-state marker');
$config = $scrollStateConfig($markup);
$assert(is_array($config)
    && array('sticky-animate') === ($config['addClasses'] ?? null)
    && array() === ($config['removeClasses'] ?? null)
    && array(array('selector' => '#logo', 'properties' => array('max-height' => array('rest' => '100px', 'scrolled' => '50px')))) === ($config['styleTargets'] ?? null), 'the projected config carries the exact captured classes and style diff');
$assert(array() === $codes($idResult), 'a clean id match emits no diagnostics');

// --- structural selector match (no id) -------------------------------------
$structuralHtml = '<html><body><header><div><div><nav></nav></div></div></header></body></html>';
$structuralResult = $project($files(array('https://example.test/structural' => $structuralHtml), array('https://example.test/structural' => array(
    $toggle(array('selector' => 'body > header', 'tag' => 'header')),
))));
$assert(1 === ($structuralResult['projected_count'] ?? 0), 'a structural body-rooted selector matches without an id');

// --- unmatched selector -----------------------------------------------------
$unmatched = $project($files(array('https://example.test/unmatched' => '<html><body><header id="a"></header></body></html>'), array('https://example.test/unmatched' => array(
    $toggle(array('selector' => '#missing', 'tag' => 'header', 'id' => 'missing')),
))));
$assert(0 === ($unmatched['projected_count'] ?? -1), 'an unmatched target projects nothing');
$assert(in_array('captured_scroll_state_target_unmatched', $codes($unmatched), true), 'an unmatched target is reported');

// --- responsive document scopes: the engine's own generic wrapper -----------
// ResponsiveDocumentVariants composes document-variant pairs under its own
// `site-document-variant-*` classes with no consumer configuration required.
$engineScopedHtml = '<html><body>'
    . '<div class="site-document-variant-default"><header id="d1"></header></div>'
    . '<div class="site-document-variant-mobile"><header id="d1"></header></div>'
    . '</body></html>';
$engineScoped = $project($files(array('https://example.test/engine-scoped' => $engineScopedHtml), array('https://example.test/engine-scoped' => array(
    $toggle(array('selector' => '#d1', 'tag' => 'header', 'id' => 'd1')),
))));
$assert(2 === ($engineScoped['projected_count'] ?? 0), 'a duplicate id across the engine\'s own site-document-variant scopes projects once per scope with no consumer configuration');

// --- responsive document scopes: a consumer-declared wrapper class ----------
// A capture tool that marks scope with its own (non-engine) class tokens
// declares those tokens itself via the receipt's document_scope_classes list.
// The engine never hardcodes any such tool-specific token.
$consumerScopedHtml = '<html><body>'
    . '<div class="example-capture-tool-desktop-document"><header id="d1"></header></div>'
    . '<div class="example-capture-tool-mobile-document"><header id="d1"></header></div>'
    . '</body></html>';
$declaredClasses = array('example-capture-tool-desktop-document', 'example-capture-tool-mobile-document');
$consumerScoped = $project($files(array('https://example.test/consumer-scoped' => $consumerScopedHtml), array('https://example.test/consumer-scoped' => array(
    $toggle(array('selector' => '#d1', 'tag' => 'header', 'id' => 'd1')),
)), $declaredClasses));
$assert(2 === ($consumerScoped['projected_count'] ?? 0), 'a duplicate id across consumer-declared document_scope_classes projects once per scope');
$again = $project($files(array('https://example.test/consumer-scoped' => $consumerScopedHtml), array('https://example.test/consumer-scoped' => array(
    $toggle(array('selector' => '#d1', 'tag' => 'header', 'id' => 'd1')),
)), $declaredClasses));
$assert($consumerScoped === $again, 'projection is deterministic');

// An undeclared, consumer-specific wrapper class is not recognized as a scope
// boundary, so the duplicate id becomes ambiguous within one shared scope.
$undeclaredScoped = $project($files(array('https://example.test/undeclared-scoped' => $consumerScopedHtml), array('https://example.test/undeclared-scoped' => array(
    $toggle(array('selector' => '#d1', 'tag' => 'header', 'id' => 'd1')),
))));
$assert(0 === ($undeclaredScoped['projected_count'] ?? -1), 'an undeclared consumer wrapper class is not treated as a document scope boundary');
$assert(in_array('captured_scroll_state_target_ambiguous', $codes($undeclaredScoped), true), 'a duplicate id with no declared scope is reported as ambiguous');

// --- invalid / missing sidecars are inert, not fatal -------------------------
$noSidecar = $project(array(array('path' => 'website/index.html', 'content' => '<html><body></body></html>')));
$assert(0 === ($noSidecar['projected_count'] ?? -1) && array() === $noSidecar['diagnostics'], 'no scroll-states.json is a silent no-op');

// The report is consumed structurally: an arbitrary/mismatched schema string
// does not block projection, because this projector never checks a vendor
// schema identity. Only the shape (pages) is required.
$anySchema = $project($files(array('https://example.test/any-schema' => $idHtml), array('https://example.test/any-schema' => array(
    $toggle(array('selector' => '#site-header', 'tag' => 'header', 'id' => 'site-header')),
))));
$assert(1 === ($anySchema['projected_count'] ?? 0), 'a scroll report with an unrecognized schema projects with a valid shared receipt');

$malformedShape = $project(array(
    array('path' => 'website/index.html', 'content' => '<html><body></body></html>'),
    array('path' => 'scroll-states.json', 'content' => json_encode(array('schema' => 'anything', 'pages' => 'not-an-array'))),
));
$assert(in_array('captured_scroll_states_invalid', $codes($malformedShape), true), 'a malformed pages shape is reported and ignored regardless of its schema value');

$scopeHtml = '<html><body><div id="topBar" class="topbar"></div></body></html>';
$scopeResult = $project($files(array('https://example.test/scope' => $scopeHtml), array('https://example.test/scope' => array(
    $toggle(array('selector' => '#topBar', 'tag' => 'div', 'id' => 'topBar'), array(
        'classes' => array('add' => array(), 'remove' => array()),
        'styleTargets' => array(array(
            'selector' => ':scope',
            'tag' => 'div',
            'id' => 'topBar',
            'properties' => array(
                'background-color' => array('rest' => 'rgba(0, 0, 0, 0)', 'scrolled' => 'rgb(43, 43, 43)'),
                'position' => array('rest' => 'absolute', 'scrolled' => 'fixed'),
            ),
        )),
    )),
))));
$assert(1 === ($scopeResult['projected_count'] ?? 0), 'a :scope computed-style target still projects onto the header bar');
$scopeConfig = $scrollStateConfig((string) ($scopeResult['files'][0]['content'] ?? ''));
$assert(is_array($scopeConfig)
    && array(array('selector' => ':scope', 'properties' => array(
        'background-color' => array('rest' => 'rgba(0, 0, 0, 0)', 'scrolled' => 'rgb(43, 43, 43)'),
        'position' => array('rest' => 'absolute', 'scrolled' => 'fixed'),
    ))) === ($scopeConfig['styleTargets'] ?? null), 'the projected config keeps the exact :scope computed rest/scrolled styles');

// --- relative child-path style target ---------------------------------------
// A captured style-target selector is a child path from the toggle target.
// The runtime resolves it with querySelector(), which searches all
// descendants, so the projected config must anchor it to direct children:
// here an unanchored `div:nth-of-type(2)` would first hit the second div
// inside the brand link instead of the header's own progress bar.
$pathHtml = '<html><body><header><div class="bar"><a class="brand"><div class="mark"></div><div class="wordmark">Brand</div></a></div><div class="progress" style="width:0%"></div></header></body></html>';
$pathResult = $project($files(array('https://example.test/path' => $pathHtml), array('https://example.test/path' => array(
    $toggle(array('selector' => 'body > header', 'tag' => 'header'), array(
        'classes' => array('add' => array(), 'remove' => array()),
        'styleTargets' => array(
            array('selector' => 'div:nth-of-type(2)', 'tag' => 'div', 'properties' => array('width' => array('rest' => '0%', 'scrolled' => '12%'))),
            array('selector' => 'div > a', 'tag' => 'a', 'properties' => array('opacity' => array('rest' => '1', 'scrolled' => '0.8'))),
            array('selector' => '.not-a-child-path', 'tag' => 'div', 'properties' => array('opacity' => array('rest' => '1', 'scrolled' => '0'))),
        ),
    )),
))));
$pathConfig = $scrollStateConfig((string) ($pathResult['files'][0]['content'] ?? ''));
$pathSelectors = array_map(static fn (array $target): string => (string) ($target['selector'] ?? ''), is_array($pathConfig['styleTargets'] ?? null) ? $pathConfig['styleTargets'] : array());
$assert(array(':scope > div:nth-of-type(2)', ':scope > div > a', '.not-a-child-path') === $pathSelectors, 'relative child-path style targets are anchored to the toggle target; other selectors are left unchanged');
$pathDocument = new DOMDocument();
@$pathDocument->loadHTML($pathHtml, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
$pathHeader = $pathDocument->getElementsByTagName('header')->item(0);
$directDivs = array_values(array_filter(iterator_to_array($pathHeader->childNodes), static fn ($node): bool => $node instanceof DOMElement && 'div' === $node->tagName));
$assert('progress' === ($directDivs[1] ?? null)?->getAttribute('class'), 'the anchored path names the header\'s own second div (the progress bar), not the nested wordmark');

// A toggle is behavior of the element it targets. Capture may record it on
// only some routes; every route rendering the identical target (shared
// chrome) receives it too, so the shared header compiles the same way on
// every route. A route whose target differs, and duplicate records, add
// nothing.
$chrome = static fn (string $nav): string => '<html><body><header><div class="bg"><div class="fill"></div></div><nav>' . $nav . '</nav></header><main>page</main></body></html>';
$sharedResult = $project($files(
    array('https://example.test/' => $chrome('Home'), 'https://example.test/about' => $chrome('Home'), 'https://example.test/other' => str_replace('class="fill"', 'class="fill alt"', $chrome('Home'))),
    array('https://example.test/' => array($toggle(array('selector' => 'body > header > div:nth-of-type(1)', 'tag' => 'div')), $toggle(array('selector' => 'body > header > div:nth-of-type(1)', 'tag' => 'div'))))
));
$sharedMarkers = array_map(static fn (array $file): int => substr_count((string) ($file['content'] ?? ''), 'data-blocks-engine-scroll-state="true"'), array_slice($sharedResult['files'], 0, 3));
$assert(array(1, 1, 0) === $sharedMarkers, 'a toggle captured on one route projects once onto every route with the identical target and not onto a route whose target differs: ' . json_encode($sharedMarkers));

// Capture numbers a page's nodes and samples its scroll in steps, so one
// shared control carries another node id, and is read at a slightly other
// offset, on each route. All its routes replay the most common reading.
// Another behavior of the identical element, and one that starts elsewhere
// on its route, stay what they were seen to be.
$control = array('selector' => 'body > header > div:nth-of-type(1)', 'tag' => 'div');
$readings = array(
    'a' => array('thresholdPx' => 500, 'activate' => 'scroll-top', 'hideAfterMs' => 2100), 'b' => array('thresholdPx' => 500), 'c' => array('thresholdPx' => 600, 'hideAfterMs' => 1950), 'd' => array('thresholdPx' => 456),
    'unseen' => null,
    'later' => array('thresholdPx' => 900), 'other' => array('thresholdPx' => 500, 'classes' => array('add' => array('other'), 'remove' => array())),
);
$pages = $seen = array();
foreach (array_keys($readings) as $index => $name) {
    $pages['https://example.test/' . $name] = str_replace(array('class="bg"', 'class="fill"'), array('class="bg" data-blocks-engine-node-id="n' . (10 * $index) . '"', 'class="fill" data-blocks-engine-node-id="n' . (10 * $index + 1) . '"'), $chrome('Home'));
    if (null !== $readings[$name]) $seen['https://example.test/' . $name] = array($toggle($control, $readings[$name]));
}
$replayed = array();
foreach (array_slice($project($files($pages, $seen))['files'], 0, count($pages)) as $index => $file) {
    $config = $scrollStateConfig((string) $file['content']);
    $replayed[array_keys($readings)[$index]] = array($config['thresholdPx'] ?? null, $config['addClasses'][0] ?? null, $config['activate'] ?? null, $config['hideAfterMs'] ?? null);
}
$common = array(500, 'sticky-animate', 'scroll-top', 2100);
$assert(array('a' => $common, 'b' => $common, 'c' => $common, 'd' => $common, 'unseen' => $common, 'later' => array(900, 'sticky-animate', null, null), 'other' => array(500, 'other', null, null)) === $replayed, 'routes replay one reading of a shared control: ' . json_encode($replayed));

$largeChrome = $chrome(str_repeat('Label ', 45000));
$targetToggle = $toggle(array('selector' => 'body > header', 'tag' => 'header'));
$largeResult = $project($files(
    array('https://example.test/' => $largeChrome, 'https://example.test/about' => $largeChrome),
    array('https://example.test/' => array($targetToggle))
));
$assert(1 === $largeResult['projected_count'], 'oversized targets are projected locally but not shared by identity');

$duplicateRoute = $files(array('https://example.test/' => $chrome('Home')), array('https://example.test/' => array_fill(0, 8, $targetToggle)));
$reportIndex = array_key_last($duplicateRoute);
$report = json_decode($duplicateRoute[$reportIndex]['content'], true);
$report['pages'][] = $report['pages'][0];
$duplicateRoute[$reportIndex]['content'] = json_encode($report);
$assert(in_array('captured_scroll_state_limit_exceeded', $codes($project($duplicateRoute)), true), 'entries for the same route share one toggle budget');

if (0 !== $failures) {
    fwrite(STDERR, "scroll-state-projector failed: {$failures} failure(s), {$passes} pass(es)\n");
    exit(1);
}
echo "OK: scroll-state-projector passed ({$passes} assertions)\n";
