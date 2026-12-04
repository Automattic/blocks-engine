<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';

/**
 * A nav whose phone range rests closed through a root-class-gated rule
 * (`.js .nav:not(.open){display:none}`, the `js` class set on `<html>` by a
 * startup script) lowers to core/navigation and is adopted in place as a
 * `resting: authored` dropdown. The direct navigation host lifts the author's
 * `.nav{display:flex}` above Core's flex layout; the closed rule must keep
 * outranking that lifted rule, so the nav stays closed until its Menu button
 * opens it. Otherwise every route shows the expanded menu at phone width.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$failures = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . substr($detail, 0, 1500) : '' ) . PHP_EOL);
    }
};

$html = (string) file_get_contents(__DIR__ . '/../fixtures/root-class-gated-resting-navigation/index.html');
// A second route shares the header, so its rules move to the shared-chrome
// stylesheet, which is enqueued after each route's own stylesheet.
$about = (string) file_get_contents(__DIR__ . '/../fixtures/root-class-gated-resting-navigation/about/index.html');
$panelHtml = '<nav aria-label="Main" class="nav open" id="navigation" style="display: flex !important; visibility: visible !important;"><a aria-current="page" href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav>';
$state = array(
    'status' => 'captured',
    'trigger' => array('selector' => 'body > header > div > button', 'tag' => 'button', 'ariaControls' => 'navigation', 'label' => 'Menu', 'dataBindings' => array()),
    'dialog' => array('selector' => '#navigation', 'tag' => 'nav', 'id' => 'navigation', 'role' => 'menu', 'presentation' => 'dropdown', 'html' => $panelHtml, 'htmlBytes' => strlen($panelHtml), 'htmlTruncated' => false),
);
$files = array(
    array('path' => 'website/index.html', 'content' => $html),
    array('path' => 'website/about/index.html', 'content' => $about),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'), array('url' => 'https://example.test/about/', 'path' => 'website/about/index.html'))), JSON_UNESCAPED_SLASHES)),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(
        array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))),
        array('sourceUrl' => 'https://example.test/about/', 'components' => captured_components(array($state))),
    )), JSON_UNESCAPED_SLASHES)),
);

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$markup = implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup')) . implode('', array_column($plan['template_parts'] ?? array(), 'canonical_block_markup'));
// Cascade order on the frontend: route stylesheets, then shared chrome.
$routeCss = $chromeCss = '';
foreach ($plan['assets'] ?? array() as $asset) {
    if ('css' !== ($asset['kind'] ?? '')) continue;
    if (str_contains((string) ($asset['path'] ?? ''), 'shared-chrome')) $chromeCss .= (string) ($asset['content'] ?? '');
    else $routeCss .= (string) ($asset['content'] ?? '');
}
$assert('' !== $chromeCss, 'the shared header rules ship in a shared-chrome stylesheet', json_encode(array_column($plan['assets'] ?? array(), 'path')));
$css = $routeCss . $chromeCss;

$assert(1 === preg_match('/"blocksEngineDialog":\{"adopt":true,"attributes":\{"id":"navigation".*?"data-blocks-engine-resting":"authored"/', $markup), 'the nav is adopted in place as an authored-resting dropdown', $markup);
$assert(str_contains($markup, '<!-- wp:navigation {"anchor":"navigation"'), 'the nav lowers to core/navigation', $markup);

$document = new DOMDocument();
@$document->loadHTML('<!doctype html><html class="js"><body>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup) . '</body></html>');
$nav = null;
foreach ($document->getElementsByTagName('nav') as $candidate) {
    if (str_contains(' ' . $candidate->getAttribute('class') . ' ', ' wp-block-navigation ')) $nav = $candidate;
}
$assert($nav instanceof DOMElement, 'the candidate renders the navigation root', $markup);

/**
 * The display that wins on the element in the phone range, by specificity
 * then source order, over emitted rules matching it.
 *
 * @return array{display:string,selector:string}
 */
$phoneDisplay = static function (DOMElement $element) use ($css): array {
    $winner = array('display' => '', 'selector' => '', 'weight' => array(-1, -1, -1), 'order' => -1);
    $order = 0;
    $visit = static function (string $sheet) use ($element, &$winner, &$order): void {
        $transformer = new CssStylesheetTransformer();
        $transformer->visitStyleRules($sheet, static function (string $selector, string $body) use ($element, &$winner, &$order): void {
            ++$order;
            if (1 !== preg_match('/(?:^|;|\{)\s*display\s*:\s*([^;!]+?)\s*(?:;|$)/', $body, $display)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                $parsed = CssSelectorMatcher::parse(trim($arm));
                if (!CssSelectorMatcher::matches($element, $parsed)['matches']) continue;
                $weight = array_values(CssSelectorMatcher::specificityCounts($parsed));
                if ($weight > $winner['weight'] || ($weight === $winner['weight'] && $order > $winner['order'])) {
                    $winner = array('display' => trim($display[1]), 'selector' => trim($arm), 'weight' => $weight, 'order' => $order);
                }
            }
        });
    };
    // Top-level rules plus those in a phone-width (`max-width` >= 390px) media block.
    $flat = (string) preg_replace_callback('/@media\s*([^{]*)\{((?:[^{}]|\{[^{}]*\})*)\}/', static function (array $media): string {
        if (1 === preg_match('/min-width\s*:\s*(\d+)px/', $media[1], $min) && (int) $min[1] > 390) return '';
        if (1 === preg_match('/max-width\s*:\s*(\d+)px/', $media[1], $max) && (int) $max[1] < 390) return '';
        if (str_contains($media[1], 'prefers-') || str_contains($media[1], 'print')) return '';
        return $media[2];
    }, $css);
    $visit($flat);
    return array('display' => $winner['display'], 'selector' => $winner['selector']);
};

if ($nav instanceof DOMElement) {
    $closed = $phoneDisplay($nav);
    $assert('none' === $closed['display'], 'the closed nav stays hidden at phone width, as the authored root-class-gated rule declares', json_encode($closed));
    // Opened, the dialog replays the source's opened class onto the nav.
    $nav->setAttribute('class', $nav->getAttribute('class') . ' open');
    $opened = $phoneDisplay($nav);
    $assert('none' !== $opened['display'], 'the nav shows once it takes the opened class', json_encode($opened));
}

if ( $failures > 0 ) {
    fwrite(STDERR, "Captured dialog root-class-gated resting navigation failed ({$failures})\n");
    exit(1);
}
fwrite(STDOUT, "Captured dialog root-class-gated resting navigation passed\n");
