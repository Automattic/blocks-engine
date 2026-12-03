<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';
require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$case = '';
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$case): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, 'FAIL [' . $case . ']: ' . $message . ('' !== $detail ? "\n" . substr($detail, 0, 1600) : '') . PHP_EOL);
    }
};

$compiler = new ArtifactCompiler();
$transformer = new HtmlTransformer();
$paragraphs = '';

// Exercise the public transformer: the panel shell must not require a
// companion block, even when it owns state replay and a generated closer.
$coreDialog = '<body><button id="opener" aria-haspopup="dialog">Open</button>'
    . '<dialog id="panel" class="drawer" aria-label="Notes" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener" data-blocks-engine-add-close="true">'
    . '<h2>Notes</h2><p>Edit this content.</p></dialog></body>';

$walk = static function (array $blocks) use (&$walk): ?array {
    foreach ($blocks as $block) {
        if (isset($block['attrs']['metadata']['blocksEngineDialog'])) return $block;
        $found = $walk($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};

$hamburger = '<body><header><nav class="bar"><a href="#top" class="logo">Brand</a><div class="desk"><a href="#a">Alpha</a><a href="#b">Beta</a></div>'
    . '<button aria-label="Toggle menu" class="mob" aria-controls="panel-1" aria-expanded="false" aria-haspopup="menu" id="blocks-engine-dialog-trigger-abc"><svg viewBox="0 0 24 24" width="24" height="24"><line x1="4" x2="20" y1="12" y2="12"></line><line x1="4" x2="20" y1="6" y2="6"></line></svg></button></nav></header>'
    . '<main><p>Body</p></main>'
    . '<dialog id="blocks-engine-dialog-xyz" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="blocks-engine-dialog-trigger-abc" class="grid"><a href="#a">Alpha</a><a href="#b">Beta</a><a href="#c">Gamma</a></dialog></body>';

// Source wiring can remain in place instead of becoming a projected dialog.
$retained = <<<'HTML'
<html><head><style>
.panel{display:none}.panel:hover{display:block}
</style></head><body>
<button aria-controls="drawer" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="drawer">Open panel</button>
<div id="drawer" class="panel" hidden data-blocks-engine-capture-dialog-panel="drawer"
 data-blocks-engine-capture-existing-panel='{"resting":{"style":null,"class":"panel","hidden":true},"opened":{"style":"display:block","class":"panel"}}'><p>Panel content</p></div>
</body></html>
HTML;

$wiringOptions = array('runtime_dom_selectors' => array('[data-blocks-engine-capture-dialog-trigger]', '[data-blocks-engine-capture-dialog-panel]'));

$hasRevealRepair = static function (array $result): bool {
    $css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    return 1 === preg_match('/:root #drawer\{[^}]*display:revert!important/', $css);
};

$expectRevealRepair = static function (array $result) use ($assert, $hasRevealRepair): void {
    $assert($hasRevealRepair($result), 'a panel without matching retained wiring gets reveal repair');
};

$runtime = trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js'));
$trigger = static fn (string $key, string $label, string $class): string => '<button class="' . $class . '" data-blocks-engine-capture-disclosure-label="' . $label . '" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="dialog">' . $label . '</button>';
$panel = static fn (string $key, string $body): string => '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $body . '</div>';
$paragraphFiles = static function (string $header, string $byline) use ($runtime, $panel): array {
    $html = '<!doctype html><html><head><title>Neutral</title>'
        . '<style>.pill{background:#111;color:#fff;border:0;border-radius:99px;padding:8px 16px}.link{background:none;border:0;color:#1a8917;padding:0}</style>'
        . '<script data-blocks-engine-capture-disclosure-runtime="true">' . $runtime . '</script></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">'
        . '<header class="bar">' . $header . $panel('join-panel', '<h2>Join</h2><p>Create an account.</p>') . '</header>'
        . '<main><h1>Title</h1>' . $byline . $panel('follow-panel', '<p>Follow this writer.</p>') . '</main></div></body></html>';

    return array('index.html' => $html);
};

$triggerButtons = static function (string $markup): array {
    preg_match_all('/<button\b[^>]*data-blocks-engine-capture-dialog-trigger="([^"]+)"[^>]*>/', $markup, $matches);
    sort($matches[1]);
    return $matches[1];
};

// The reduced shape: a header CTA paragraph wrapping its trigger in a tracking
// span, and a byline paragraph holding a bare trigger.
$paragraphFilesWithTriggers = $paragraphFiles(
    '<p class="cta"><span data-track="nav">' . $trigger('join-panel', 'Sign up', 'pill') . '</span></p>',
    '<p class="byline">' . $trigger('follow-panel', 'Follow', 'link') . '</p>'
);

$textTriggerFiles = static function (array $ancestors) use ($runtime): array {
    $key = 'site-menu-panel';
    $binding = array() === $ancestors ? '' : ' data-blocks-engine-capture-dialog-ancestor-state="' . htmlspecialchars(json_encode($ancestors, JSON_THROW_ON_ERROR), ENT_QUOTES) . '"';
    $html = '<!doctype html><html><head><script data-blocks-engine-capture-disclosure-runtime="true">' . $runtime . '</script></head><body>'
        . '<div id="scope" class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">'
        . '<header id="site-header" class="dark header"><div class="menu-host">'
        . '<button type="button" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="menu"' . $binding . '>Menu</button>'
        . '<div id="' . $key . '" class="menu-panel data-blocks-engine-capture-dropdown" hidden data-blocks-engine-capture-dialog-panel="' . $key . '"><div><p>Visit</p><a href="#one">One</a></div></div>'
        . '</div></header><main><h2 id="one">One</h2></main></div></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'missing', 'label' => 'Menu', 'tag' => 'button', 'ariaHaspopup' => 'menu'),
        'dialog' => array('html' => '<div>Report snapshot</div>', 'htmlBytes' => strlen('<div>Report snapshot</div>'), 'htmlTruncated' => false, 'presentation' => 'dropdown'),
    );
    return array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))))),
    );
};

$retired = static fn (array $result): bool => CaptureEvidence::DISCLOSURE_RUNTIME_SHA256 === (array_column($result['source_reports']['native_runtime_replacements'] ?? array(), 'body_hash', 'attribute')[CaptureEvidence::DISCLOSURE_RUNTIME] ?? null);

$ancestorRows = array(array('selector' => '#site-header', 'tag' => 'header', 'depth' => 2, 'closed' => array('class' => 'dark header'), 'opened' => array('class' => 'light header')));

// A modal's navigation and trailing copy are not document header/footer
// candidates. Exercise whole-site planning, not only fragment conversion.
$opaqueFiles = array();
foreach (array('index.html' => 'Home', 'about/index.html' => 'About') as $path => $title) {
    $opaqueFiles[] = array('path' => 'website/' . $path, 'content' => '<html><body><main><h1>' . $title . '</h1><p>Page content</p></main>'
        . '<dialog id="notes" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener">'
        . '<div><nav><a href="/">Home</a><a href="/about/">About</a></nav><div><p>Modal-only trailing copy</p></div></div></dialog></body></html>');
}

$dropdownHeaderArtifact = (static function (): array {
    $trigger = '<button type="button" aria-label="Toggle menu" data-blocks-engine-capture-disclosure-label="Toggle menu" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0" aria-expanded="false" aria-haspopup="menu">Menu</button>';
    $panel = '<div class="menu-panel data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" hidden id="data-blocks-engine-capture-dialog-0" data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0"><a href="/">Home</a><a href="/about/">About</a></div>';
    $header = '<header class="site-header"><a href="/">Shop</a><nav><a href="/">Home</a><a href="/about/">About</a></nav><div>' . $trigger . '</div>' . $panel . '</header>';
    $page = static fn(string $body): string => '<html><head><title>Shop</title></head><body>' . $header . '<main><h1>' . $body . '</h1><p>' . $body . ' copy.</p></main><footer class="site-footer"><p>Shop footer</p></footer></body></html>';
    $captured = '<a href="/">Home</a>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'body > header > div > button', 'tag' => 'button', 'ariaHaspopup' => 'menu', 'label' => 'Toggle menu', 'dataBindings' => array()),
        'dialog' => array('html' => $captured, 'htmlBytes' => strlen($captured), 'htmlTruncated' => false, 'presentation' => 'dropdown'),
    );
    $routes = array('https://example.test/' => 'website/index.html', 'https://example.test/about/' => 'website/about/index.html');
    $receipt = array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array());
    $interactions = array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array());
    foreach ($routes as $url => $path) {
        $receipt['routes'][] = array('url' => $url, 'path' => $path);
        $interactions['pages'][] = array('sourceUrl' => $url, 'components' => captured_components(array($state)));
    }

    return array(
        'entrypoint' => 'website/index.html',
        'files' => array(
            array('path' => 'website/index.html', 'content' => $page('Welcome')),
            array('path' => 'website/about/index.html', 'content' => $page('About us')),
            array('path' => 'capture-receipt.json', 'content' => (string) json_encode($receipt, JSON_UNESCAPED_SLASHES)),
            array('path' => 'interaction-states.json', 'content' => (string) json_encode($interactions, JSON_UNESCAPED_SLASHES)),
        ),
        'reports' => array('capture-receipt.json', 'interaction-states.json'),
    );
})();

$overlayHeaderArtifact = (static function (): array {
    $key = 'data-blocks-engine-capture-dialog-0';
    $trigger = '<button type="button" class="menu-open" aria-label="Menu" aria-haspopup="dialog" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false">Menu</button>';
    $overlay = static fn(string $instance): string => '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '" aria-label="Site">'
        . '<div id="' . $instance . '_r_box" class="box ' . $instance . '_r_box"><div class="' . $instance . '_r_box-container">'
        . '<nav aria-label="Site"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></div></div></div>';
    $page = static fn(string $instance, string $body): string => '<html><head><title>Shop</title></head><body><header class="site-header"><a href="/">Shop</a>'
        . '<nav class="primary"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav>'
        . '<div class="menu">' . $trigger . $overlay($instance) . '</div></header>'
        . '<main><h1>' . $body . '</h1><p>' . $body . ' copy.</p></main><footer class="site-footer"><p>Shop footer</p></footer></body></html>';

    $captured = '<div class="opened"><nav aria-label="Site"><a href="/">Home</a><a href="/about/">About</a></nav></div>';
    $state = static fn(int $bytes): array => array(
        'status' => 'captured',
        'trigger' => array('selector' => 'body > header > div > button', 'tag' => 'button', 'ariaHaspopup' => 'dialog', 'label' => 'Menu', 'dataBindings' => array()),
        'dialog' => array('html' => $captured, 'htmlBytes' => $bytes, 'htmlTruncated' => false, 'presentation' => 'modal'),
    );
    // Only the entry route's evidence validates; the other declares other bytes.
    $routes = array(
        'https://example.test/' => array('website/index.html', 'comp-a1', strlen($captured)),
        'https://example.test/about/' => array('website/about/index.html', 'comp-b2', strlen($captured) + 7),
    );
    $receipt = array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array());
    $interactions = array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array());
    $files = array();
    foreach ($routes as $url => [$path, $instance, $bytes]) {
        $receipt['routes'][] = array('url' => $url, 'path' => $path);
        $interactions['pages'][] = array('sourceUrl' => $url, 'components' => captured_components(array($state($bytes))));
        $files[] = array('path' => $path, 'content' => $page($instance, basename(dirname($path))));
    }
    $files[] = array('path' => 'capture-receipt.json', 'content' => (string) json_encode($receipt, JSON_UNESCAPED_SLASHES));
    $files[] = array('path' => 'interaction-states.json', 'content' => (string) json_encode($interactions, JSON_UNESCAPED_SLASHES));

    return array(
        'entrypoint' => 'website/index.html',
        'files' => $files,
        'reports' => array('capture-receipt.json', 'interaction-states.json'),
    );
})();

$links = '<ul><li><a href="/">Home</a></li><li><a href="/about.html">About</a></li><li><a href="/contact.html">Contact</a></li></ul>';
$header = static fn(int $n, string $dialogLinks): string => '<header><a href="/">Acme</a><nav aria-label="Site">' . $links . '</nav>' . "\n"
    . '<button type="button" class="menu-btn" aria-expanded="false" aria-haspopup="dialog" aria-label="Menu" aria-controls="data-blocks-engine-capture-dialog-' . $n . '">☰</button>' . "\n"
    . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="data-blocks-engine-capture-dialog-' . $n . '" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-' . $n . '" aria-label="Site navigation">' . $dialogLinks . '</div></header>';

$ordinalFiles = static function (callable $dialogFor) use ($header): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $path => $title) {
        $n = count($files);
        $files[] = array('path' => $path, 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $header($n, $dialogFor($n)) . '<main><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main><footer><p>© Acme</p></footer></body></html>');
    }
    return $files;
};
$parts = static fn(array $plan, string $area): array => array_values(array_filter($plan['template_parts'] ?? array(), static fn(array $part): bool => $area === ($part['area'] ?? null)));
$template = static function (array $plan, string $slug): string {
    foreach ($plan['templates'] ?? array() as $template) {
        if ($slug === ($template['slug'] ?? null)) return (string) ($template['content'] ?? $template['canonical_block_markup'] ?? '');
    }
    return '';
};

// Rows: scenario, input (HTML or artifact files), options, expected outcome.
$cases = array(
    array('editable core Group', $coreDialog, array('transform' => array()), static function (array $result) use ($assert, $walk): void {
        $panel = $walk($result['blocks'] ?? array());
        $shell = $panel['attrs']['metadata']['blocksEngineDialog'] ?? array();
        $assert('core/group' === ($panel['blockName'] ?? null), 'captured panels are editable core Groups, not companion blocks');
        $assert('dialog' === ($shell['tagName'] ?? null) && 'opener' === ($shell['attributes']['data-blocks-engine-triggers'] ?? null)
            && 'Notes' === ($shell['attributes']['aria-label'] ?? null) && !empty($shell['addCloseButton'])
            && array('core/heading', 'core/paragraph') === array_column($panel['innerBlocks'] ?? array(), 'blockName')
            && !str_contains($result['serialized_blocks'], '/captured-dialog'), 'the core Group retains editable children and its native dialog binding');
    }),
    array('nested dialog Group', '<div data-blocks-engine-captured-dialog="true" id="nested-panel" data-blocks-engine-triggers="opener"><div class="content"><h2>Editable title</h2><p>Editable body</p></div></div>', array('transform' => array()), static function (array $result) use ($assert, $walk): void {
        $panel = $walk($result['blocks'] ?? array());
        $assert(null !== $panel && 'nested-panel' === ($panel['attrs']['metadata']['blocksEngineDialog']['attributes']['id'] ?? null), 'wrapper coalescing retains the core Group dialog owner');
    }),
    array('bound hamburger', $hamburger, array('transform' => array()), static function (array $result) use ($assert): void {
        $blocks = (string) ($result['serialized_blocks'] ?? '');
        $assert(str_contains($blocks, 'id="blocks-engine-dialog-trigger-abc"'), 'the dialog trigger keeps the id the dialog binds to', $blocks);
        $assert(str_contains($blocks, '"data-blocks-engine-triggers":"blocks-engine-dialog-trigger-abc"'), 'the dialog still names its trigger', $blocks);
        $assert(1 === preg_match('/<button[^>]*>/', $blocks) && str_contains($blocks, 'Toggle menu'), 'the trigger converts to an operable button that keeps its label', $blocks);
    }),
    array('unbound hamburger', str_replace(array(' id="blocks-engine-dialog-trigger-abc"', ' data-blocks-engine-captured-dialog="true"'), '', $hamburger), array('transform' => array()), static function (array $result) use ($assert): void {
        $assert(!str_contains((string) ($result['serialized_blocks'] ?? ''), 'Toggle menu'), 'an unbound hamburger is still dropped as redundant chrome');
    }),
    array('retained wiring', $retained, array('transform' => $wiringOptions), static function (array $result) use ($assert, $hasRevealRepair): void {
        $assert(!$hasRevealRepair($result), 'matching retained wiring is exempt from reveal repair');
        $markup = (string) ($result['serialized_blocks'] ?? '');
        $assert(str_contains($markup, 'aria-controls="drawer"') && str_contains($markup, 'data-blocks-engine-capture-dialog-trigger="drawer"'), 'the trigger retains its panel binding');
        $document = new DOMDocument();
        @$document->loadHTML($markup);
        $panel = $document->getElementById('drawer');
        $assert($panel instanceof DOMElement && $panel->hasAttribute('hidden'), 'the panel keeps its authored hidden state');
    }),
    array('orphaned panel', preg_replace('/<button\b.*?<\/button>/s', '', $retained), array('transform' => $wiringOptions), $expectRevealRepair),
    array('mismatched panel', str_replace('aria-controls="drawer"', 'aria-controls="other"', $retained), array('transform' => $wiringOptions), $expectRevealRepair),
    array('paragraphs with wrapped and bare triggers', $paragraphFilesWithTriggers, array('entrypoint' => 'index.html'), static function (array $result) use ($assert, $triggerButtons, &$paragraphs): void {
        $paragraphs = (string) ($result['serialized_blocks'] ?? '');
        $assert(0 === substr_count($paragraphs, '<!-- wp:html'), 'a paragraph holding only a dialog trigger emits no core/html', $paragraphs);
        $assert(array('follow-panel', 'join-panel') === $triggerButtons($paragraphs), 'both triggers stay operable buttons bound to their dialogs', $paragraphs);
        $assert(str_contains($paragraphs, 'wp-block-group cta') && str_contains($paragraphs, 'wp-block-group byline'), 'each paragraph keeps its box as a group carrying its classes', $paragraphs);
        $assert(str_contains($paragraphs, '>Sign up</button>') && str_contains($paragraphs, '>Follow</button>'), 'the trigger labels are kept', $paragraphs);
    }),
    array('equivalent div trigger', $paragraphFiles('', '<div class="byline">' . $trigger('follow-panel', 'Follow', 'link') . '</div>'), array('entrypoint' => 'index.html'), static function (array $result) use ($assert, &$paragraphs): void {
        $divs = (string) ($result['serialized_blocks'] ?? '');
        preg_match('/<button\b[^>]*follow-panel[^>]*>/', $divs, $divButton);
        preg_match('/<button\b[^>]*follow-panel[^>]*>/', $paragraphs, $paragraphButton);
        $assert(isset($divButton[0], $paragraphButton[0]) && $divButton[0] === $paragraphButton[0], 'the paragraph trigger matches the div trigger', ($divButton[0] ?? '') . "\n" . ($paragraphButton[0] ?? ''));
    }),
    array('paragraph with adjacent text', '<p>Read more <button type="button" aria-controls="x" aria-expanded="false">here</button></p><div id="x" hidden>More</div>', array('transform' => array()), static function (array $result) use ($assert): void {
        $assert(str_contains((string) ($result['serialized_blocks'] ?? ''), '<!-- wp:html'), 'text beside a behavior button is not split out of its paragraph');
    }),
    array('paragraph with styled span', '<p><span class="badge"><button type="button" aria-controls="x" aria-expanded="false">Open</button></span></p><div id="x" hidden>More</div>', array('transform' => array()), static function (array $result) use ($assert): void {
        $assert(str_contains((string) ($result['serialized_blocks'] ?? ''), '<!-- wp:html'), 'a styled inline wrapper is not dropped');
    }),
    array('text trigger with recorded ancestor', $textTriggerFiles($ancestorRows), array('entrypoint' => 'website/index.html'), static function (array $result) use ($assert, $retired): void {
        $boundMarkup = (string) ($result['serialized_blocks'] ?? '');
        $assert($retired($result), 'the published runtime is retired', json_encode($result['source_reports']['native_runtime_replacements'] ?? null));
        $assert(!str_contains($boundMarkup, '<!-- wp:details') && 1 === substr_count($boundMarkup, '"blocksEngineDialog"'), 'a text trigger with ancestor bindings keeps its native dialog instead of core/details', $boundMarkup);
        $assert(str_contains(html_entity_decode(render_core_dialogs($boundMarkup), ENT_QUOTES), 'data-blocks-engine-ancestor-state="[{"tag":"header","closed":{"class":"dark header"},"opened":{"class":"light header"}}]"'), 'the ancestor binding travels to the native dialog', $boundMarkup);
        $assert(0 === ($result['metrics']['fallback_count'] ?? -1), 'the page lowers without fallback blocks');
    }),
    array('text trigger without recorded ancestor', $textTriggerFiles(array()), array('entrypoint' => 'website/index.html'), static function (array $result) use ($assert, $retired): void {
        $plainMarkup = (string) ($result['serialized_blocks'] ?? '');
        $assert($retired($result) && !str_contains($plainMarkup, '<!-- wp:details') && 1 === substr_count($plainMarkup, '"blocksEngineDialog"'), 'a text trigger without ancestor bindings keeps its native dialog too', $plainMarkup);
        $assert(0 === ($result['metrics']['fallback_count'] ?? -1), 'the page lowers without fallback blocks');
    }),
    array('uncaptured ARIA disclosure', '<div><button aria-expanded="false" aria-controls="answer-1">What is your refund policy?</button><div id="answer-1" hidden><p>Full refund within 30 days.</p></div></div>', array('transform' => array()), static function (array $result) use ($assert): void {
        $assert('core/details' === ($result['blocks'][0]['blockName'] ?? null), 'an uncaptured aria disclosure still becomes core/details');
    }),
    array('modal is opaque to chrome extraction', $opaqueFiles, array('site_plan' => true, 'entrypoint' => 'website/index.html'), static function (array $result) use ($assert): void {
        $plan = $result['wordpress_site_plan'];
        foreach ($plan['template_parts'] as $part) {
            $assert(!str_contains($part['canonical_block_markup'], 'Modal-only trailing copy'), 'dialog content must not be extracted as document chrome', $part['canonical_block_markup']);
        }
        $markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
        $assert(str_contains($markup, 'blocksEngineDialog') && !str_contains($markup, '/captured-dialog'), 'keep the editable modal Group in page content');
    }),
    array('shared header', $dropdownHeaderArtifact['files'], array('site_plan' => true) + array_diff_key($dropdownHeaderArtifact, array('files' => true)), static function (array $result) use ($assert): void {
        $plan = $result['wordpress_site_plan'] ?? array();
        $pages = $plan['pages'] ?? array();
        $pageMarkup = implode("\n", array_map(static fn(array $page): string => (string) ($page['canonical_block_markup'] ?? ''), $pages));
        $assert(2 === count($pages), 'both routes compile to pages', (string) json_encode(array_column($pages, 'source_path')));

        $headerParts = array_values(array_filter($plan['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
        $assert(1 === count($headerParts), 'the header with a captured dialog menu becomes one template part', (string) json_encode(array_column($plan['template_parts'] ?? array(), 'area')));
        $headerMarkup = (string) ($headerParts[0]['canonical_block_markup'] ?? $headerParts[0]['content'] ?? '');
        $assert(1 === substr_count($headerMarkup, '"blocksEngineDialog"'), 'the header part carries the captured dialog once', $headerMarkup);
        $assert(!str_contains($pageMarkup, '"blocksEngineDialog"') && !str_contains($pageMarkup, 'site-header'), 'no page keeps an inline copy of the header or its dialog', $pageMarkup);
    }),
    array('navigation overlay shared header', $overlayHeaderArtifact['files'], array('site_plan' => true) + array_diff_key($overlayHeaderArtifact, array('files' => true)), static function (array $result) use ($assert): void {
        $plan = $result['wordpress_site_plan'] ?? array();
        $pages = $plan['pages'] ?? array();
        $assert(2 === count($pages), 'both routes compile to pages', (string) json_encode(array_column($pages, 'source_path')));
        $headerParts = array_values(array_filter($plan['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
        $assert(1 === count($headerParts), 'the header with a navigation overlay becomes one template part', (string) json_encode(array_column($headerParts, 'slug')));
        $pageMarkup = implode("\n", array_map(static fn(array $page): string => (string) ($page['canonical_block_markup'] ?? ''), $pages));
        $assert(!str_contains($pageMarkup, 'site-header'), 'no page keeps an inline copy of the header', $pageMarkup);
    }),
    array('shared header with route-local capture ordinals', $ordinalFiles(static fn(int $n): string => $links), array('site_plan' => true, 'entrypoint' => 'index.html'), static function (array $result) use ($assert, $parts, $template): void {
        $plan = $result['wordpress_site_plan'] ?? array();
        $diagnostic = (string) json_encode(array_map(static fn(array $part): array => array('area' => $part['area'] ?? null, 'slug' => $part['slug'] ?? null), $plan['template_parts'] ?? array()));
        $assert(3 === count($plan['pages'] ?? array()), 'all three routes compile to pages', (string) json_encode(array_column($plan['pages'] ?? array(), 'source_path')));
        $assert(1 === count($parts($plan, 'header')), 'the header differing only by dialog ordinal becomes one template part', $diagnostic);
        $assert(1 === count($parts($plan, 'footer')), 'the footer becomes one template part', $diagnostic);
        foreach (array('page', 'front-page') as $slug) {
            $markup = $template($plan, $slug);
            if ('' === $markup) continue;
            $assert(str_contains($markup, '"area":"header"') || str_contains($markup, '"slug":"header'), $slug . ' includes the header part', $markup);
            $assert(str_contains($markup, '"area":"footer"') || str_contains($markup, '"slug":"footer'), $slug . ' includes the footer part', $markup);
        }
    }),
    array('unshared header with distinct dialog content', $ordinalFiles(static fn(int $n): string => '<ul><li><a href="/">Home</a></li><li><a href="/page-' . $n . '.html">Page ' . $n . '</a></li></ul>'), array('site_plan' => true, 'entrypoint' => 'index.html'), static function (array $result) use ($assert, $parts): void {
        $control = $result['wordpress_site_plan'] ?? array();
        $assert(0 === count($parts($control, 'header')), 'headers whose dialogs differ in content stay unshared', (string) json_encode(array_column($control['template_parts'] ?? array(), 'area')));
        $assert(1 === count($parts($control, 'footer')), 'the control footer is still shared', (string) json_encode(array_column($control['template_parts'] ?? array(), 'area')));
    }),
);
foreach ($cases as [$case, $input, $options, $expect]) {
    if (isset($options['transform'])) {
        $result = $transformer->transform($input, $options['transform'])->toArray();
    } else {
        $compiled = $compiler->compile(array_diff_key($options, array('site_plan' => true)) + array('files' => $input));
        $result = ($options['site_plan'] ?? false) ? $compiled->toWordPressSitePlanView() : $compiled->toArray();
    }
    $expect($result);
}

if (0 !== $failures) {
    exit(1);
}
echo "captured-dialog-lowering: ok\n";
