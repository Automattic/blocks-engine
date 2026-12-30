<?php
declare(strict_types=1);

/**
 * A single toggle plus the collapsed region it controls stays one native
 * `core/details` disclosure when the wrapper around them is an inline `<span>`.
 *
 * A positioned trigger/popover wrapper is commonly a `<span>` (for example a
 * relative inline-block holding a button and an absolutely positioned hidden
 * panel). The wrapper was lowered as a positioned inline carrier instead, so the
 * toggle became a dead button and the collapsed panel — its `hidden` state
 * dropped — rendered as an always-visible overlay.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
    }
};

$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html, array())->toArray();

$css = '<style>.anchor{position:relative;display:inline-block}.pop{position:absolute;bottom:100%;left:0;width:15rem;z-index:50}.row{display:flex;gap:1rem}</style>';
$widget = static fn (string $wrapperClass): string => '<section class="row"><p>Intro</p>'
    . '<span class="' . $wrapperClass . '"><button type="button" aria-expanded="false" aria-controls="note-1">Note</button>'
    . '<span id="note-1" class="pop" hidden role="region">Collapsed note text.<span>Signature</span></span></span></section>';

foreach ( array( 'plain wrapper' => '<section><p>Intro</p><span class="anchor"><button type="button" aria-expanded="false" aria-controls="note-1">Note</button><span id="note-1" class="pop" hidden role="region">Collapsed note text.<span>Signature</span></span></span></section>', 'css-owned wrapper' => $css . $widget('anchor') ) as $label => $html ) {
    $result = $transform($html);
    $blocks = (string) ( $result['serialized_blocks'] ?? '' );

    $assert(str_contains($blocks, '<!-- wp:details'), $label . ': the span wrapper becomes a native core/details', $blocks);
    $assert(1 === preg_match('/<summary>Note<\/summary>/', $blocks), $label . ': the toggle label becomes the summary', $blocks);
    $assert(! preg_match('/<details[^>]*\sopen[\s>]/', $blocks), $label . ': the disclosure stays closed', $blocks);
    $detailsEnd = strpos($blocks, '</details>');
    $text = strpos($blocks, 'Collapsed note text.');
    $assert(false !== $text && false !== $detailsEnd && $text < $detailsEnd, $label . ': the panel content stays inside the details', $blocks);
    $assert(! str_contains($blocks, 'aria-controls') && ! str_contains($blocks, '<button'), $label . ': no dead toggle button is left behind', $blocks);
    $assert(! str_contains($blocks, 'wp:buttons'), $label . ': the toggle is not lowered to a button block', $blocks);
    $assert(array() === ( $result['fallbacks'] ?? array() ), $label . ': no behavior-loss fallback is recorded', (string) json_encode($result['fallbacks'] ?? array()));
}

// A button's artwork and styling hooks replace, rather than supplement, the
// native summary chrome. A neighbouring native details keeps its own marker.
$leadingIcon = '<svg class="profile-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle></svg>';
$trailingIcon = '<svg class="chevron-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"></path></svg>';
$presentation = $transform('<div class="profile-menu"><button type="button" class="profile-trigger" aria-expanded="false" aria-controls="profile-panel">'
    . $leadingIcon . '<span class="profile-label">Profile</span>' . $trailingIcon
    . '</button><div id="profile-panel" role="menu" hidden><p>Account settings</p></div></div>'
    . '<details><summary>More</summary><p>Native content</p></details>');
$presentationBlocks = (string) ($presentation['serialized_blocks'] ?? '');
$presentationCss = implode('', array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $presentation['assets'] ?? array()));
preg_match('/<summary>(.*?)<\/summary>/s', $presentationBlocks, $summaryMatch);
$summaryHtml = $summaryMatch[1] ?? '';
$assert(false !== stripos($summaryHtml, $leadingIcon) && false !== stripos($summaryHtml, $trailingIcon), 'button presentation: both source icons survive inside the summary', $summaryHtml);
$assert(str_contains($summaryHtml, 'profile-trigger') && str_contains($summaryHtml, '<span class="profile-label">Profile</span>'), 'button presentation: the trigger class and label survive', $summaryHtml);
preg_match('/<details class="[^"]*(blocks-engine-disclosure-summary-[0-9a-f]{12})[^"]*"/', $presentationBlocks, $markerMatch);
$summarySelector = '.wp-block-details.' . ($markerMatch[1] ?? 'missing') . '>summary';
$assert(str_contains($presentationCss, $summarySelector . '{list-style:none}') && str_contains($presentationCss, $summarySelector . '::-webkit-details-marker{display:none}'), 'button presentation: both marker resets are scoped to its block', $presentationCss);
$assert(str_contains($presentationBlocks, '<details class="wp-block-details"><summary>More</summary>'), 'native details: the existing bare summary fixture is unchanged', $presentationBlocks);

// A text run ending in the same widget stays text plus a native disclosure,
// never an opaque core/html island.
$run = $transform('<footer><p>Copyright text <span class="anchor"><button type="button" aria-expanded="false" aria-controls="pn">Note</button><span id="pn" hidden role="region">Panel text</span></span></p></footer>');
$runBlocks = (string) ( $run['serialized_blocks'] ?? '' );
$assert(! str_contains($runBlocks, '<!-- wp:html'), 'paragraph run: no core/html island', $runBlocks);
$assert(str_contains($runBlocks, '<!-- wp:details') && str_contains($runBlocks, '<summary>Note</summary>'), 'paragraph run: the widget becomes core/details', $runBlocks);
$assert(str_contains($runBlocks, 'Copyright text'), 'paragraph run: the leading text is kept as a paragraph', $runBlocks);
$assert(! str_contains($runBlocks, '<button'), 'paragraph run: no dead toggle button', $runBlocks);

// Framework-hydrated text runs carry comment-node separators between text
// fragments; they must not defeat the lowering.
$hydrated = $transform('<footer><div class="row"><p>&copy; <!---->2026<!----> Text here. <span class="anchor"><button type="button" aria-label="Note" aria-expanded="false" aria-controls="pn">Note</button><span id="pn" class="pop" hidden role="region">Panel text.<span class="block">Signed</span></span></span></p><div><a href="/t">Terms</a></div></div></footer>');
$hydratedBlocks = (string) ( $hydrated['serialized_blocks'] ?? '' );
$assert(! str_contains($hydratedBlocks, '<!-- wp:html'), 'hydrated paragraph run: no core/html island', $hydratedBlocks);
$assert(str_contains($hydratedBlocks, '<!-- wp:details') && str_contains($hydratedBlocks, '2026'), 'hydrated paragraph run: text kept and widget is core/details', $hydratedBlocks);

// A capture-owned local-disclosure runtime addresses the panel by attribute.
// Once the widget is a native details block, that selector is superseded and
// the runtime dependency contract must not report a missing DOM target.
$runtimeScript = 'document.addEventListener("click",function(e){var t=e.target.closest("[aria-controls]");var p=t&&t.parentElement.querySelector("[data-blocks-engine-capture-local-disclosure]");if(p)p.hidden=!p.hidden;});';
$artifact = ( new ArtifactCompiler() )->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><script data-blocks-engine-capture-local-disclosure-runtime="true">' . $runtimeScript . '</script></head><body><footer><p>Copyright <span class="anchor"><button type="button" aria-expanded="false" aria-controls="pn">Note</button><span id="pn" hidden role="region" data-blocks-engine-capture-local-disclosure="true">Panel text</span></span></p></footer></body></html>'),
)))->toArray();
$parity = $artifact['source_reports']['runtime_dependency_parity'] ?? array();
$missing = array_values(array_filter($parity['findings'] ?? array(), static fn (array $finding): bool => 'runtime_dependency_target_missing' === ($finding['code'] ?? '') && ! isset($finding['disposition'])));
$assert(str_contains((string) ($artifact['serialized_blocks'] ?? ''), '<!-- wp:details'), 'artifact: the widget is a native details block', (string) ($artifact['serialized_blocks'] ?? ''));
$assert(array() === $missing, 'artifact: the capture runtime selector is superseded, not a missing target', (string) json_encode($missing));

// A collapse library given a custom button leaves its own trigger empty and
// undisplayed. That trigger still names the panel; the icon-only button after
// it is the control. Trigger and button visible together stay two controls.
$collapse = static fn (string $triggerStyle): string => '<div class="card"><h2>Starter</h2><div class="extras"><div class="collapse">'
    . '<span id="trigger-1" role="button" aria-expanded="false" aria-controls="content-1" style="' . $triggerStyle . '"></span>'
    . '<div id="content-1" role="region" aria-labelledby="trigger-1" style="height:0px;overflow:hidden"><ul><li>Order by mail</li></ul></div></div>'
    . '<div class="more"><button type="button" class="more-toggle" aria-label="Show extras" aria-expanded="false">' . $trailingIcon . '</button></div></div></div>';
$standInBlocks = (string) ($transform($collapse('display:none'))['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<details(?![^>]*\sopen[\s>=])[^>]*><summary>(.*?)<\/summary>(.*?)<\/details>/s', $standInBlocks, $standIn), 'undisplayed trigger: the section is a closed core/details', $standInBlocks);
$assert(str_contains($standIn[1] ?? '', 'chevron-icon') && str_contains($standIn[1] ?? '', '>Show extras</span>'), 'undisplayed trigger: the visible button is the summary, named by its label', $standInBlocks);
$assert(str_contains($standIn[2] ?? '', 'Order by mail') && 1 === substr_count($standInBlocks, 'Order by mail'), 'undisplayed trigger: the text is inside the details, once', $standInBlocks);
$assert(! str_contains($standInBlocks, '<button') && ! str_contains($standInBlocks, 'trigger-1'), 'undisplayed trigger: neither source control is left behind', $standInBlocks);
$assert(! str_contains((string) ($transform($collapse('display:block'))['serialized_blocks'] ?? ''), '<!-- wp:details'), 'displayed trigger: two visible controls are not one disclosure');

if ( $failures > 0 ) {
    exit(1);
}
echo "inline-wrapper-disclosure: ok\n";
