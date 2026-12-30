<?php
declare(strict_types=1);

/**
 * A captured reveal must never leave content less visible than its end state.
 *
 * Wix pauses an entrance animation (`animation: motion-fadeIn … backwards paused`)
 * behind a runtime attribute. That runtime driver is absent after import, so
 * `animation-fill-mode: backwards` pins the element to `opacity:0`. A running
 * scroll timeline remains browser-driven and must stay authored.
 *
 * The repair replaces an animation that cannot progress with the resolved state
 * it was travelling towards. An animation that can still run, and one whose start
 * keyframe is no less visible than its end, are left exactly as authored.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RevealAnimationSettler;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$settler = new RevealAnimationSettler();
$fadeIn = '@keyframes motion-fadeIn{0%{opacity:0}100%{opacity:var(--comp-opacity, 1)}}';

// The two shapes observed on the imported site, verbatim.
$paused = $fadeIn . '@media (prefers-reduced-motion: no-preference){#comp-k3nod418:not(.blocks-engine-attribute-state-c78e1e3229d6-119){animation:motion-fadeIn 1200ms 1ms cubic-bezier(0.445, 0.05, 0.55, 0.95) backwards 1 paused;animation-composition:replace}}';
$assert(
    array( ':root #comp-k3nod418:not(.blocks-engine-attribute-state-c78e1e3229d6-119){animation:none!important;opacity:var(--comp-opacity, 1)!important}' ) === $settler->settleRules($paused),
    'a paused entrance animation settles at its end keyframe on the selector that applied it',
    implode(' | ', $settler->settleRules($paused))
);

$scrollDriven = $fadeIn . '@supports (animation-timeline: view()){#comp-k3o4lijt{animation:motion-fadeIn 1200ms 1100ms cubic-bezier(0.445, 0.05, 0.55, 0.95) backwards 1;animation-composition:replace;animation-play-state:running;animation-timeline:view();animation-range:entry 0% cover 40%}}';
$assert(
    array() === $settler->settleRules($scrollDriven),
    'a running scroll-driven entrance animation keeps its browser-native timeline',
    implode(' | ', $settler->settleRules($scrollDriven))
);

// Reveals expressed with the longhands, and with visibility rather than opacity.
$revealFrames = '@keyframes reveal{from{opacity:0;visibility:hidden;transform:translateY(40px)}to{opacity:1;visibility:visible;transform:none}}';
$longhand = $revealFrames . '.reveal{animation-name:reveal;animation-duration:.6s;animation-fill-mode:backwards;animation-play-state:paused}';
$assert(
    array( ':root .reveal{animation:none!important;opacity:1!important;visibility:visible!important}' ) === $settler->settleRules($longhand),
    'longhand reveals settle at the visibility their end keyframe reached',
    implode(' | ', $settler->settleRules($longhand))
);
// Only a fill mode that retains the end frame leaves its geometry applied. Under
// any other, the element goes back to its own transform when the reveal finishes,
// and restating the keyframe's would move it instead.
$assert(
    array( ':root .reveal{animation:none!important;opacity:1!important;transform:none!important;visibility:visible!important}' ) === $settler->settleRules($revealFrames . '.reveal{animation:reveal .6s both paused}'),
    'a retaining fill mode also settles the geometry the end keyframe holds',
    implode(' | ', $settler->settleRules($revealFrames . '.reveal{animation:reveal .6s both paused}'))
);

// A stalled animation with no fill still shows its start frame when the delay
// leaves it inside the active phase at time zero.
$noFillNoDelay = $fadeIn . '.hero{animation:motion-fadeIn 1s;animation-play-state:paused}';
$assert(
    array() !== $settler->settleRules($noFillNoDelay),
    'a paused animation with no delay settles even without a backwards fill mode'
);
$assert(
    array() === $settler->settleRules($fadeIn . '.hero{animation:motion-fadeIn 1s 2s;animation-play-state:paused}'),
    'a paused animation that only its fill mode could paint is left alone when it has none',
    implode(' | ', $settler->settleRules($fadeIn . '.hero{animation:motion-fadeIn 1s 2s;animation-play-state:paused}'))
);

// Everything that is not a stalled reveal stays exactly as authored.
foreach ( array(
    'a runnable entrance animation on the document timeline' => $fadeIn . '.hero{animation:motion-fadeIn 1.2s backwards 1}',
    'a paused cyclical animation, whose last frame is not a resting state' => '@keyframes spin{from{transform:rotate(0)}to{transform:rotate(360deg)}}.spinner{animation:spin 1s linear infinite paused}',
    'a paused marquee that only moves' => '@keyframes slide{from{transform:translateX(0)}to{transform:translateX(-100%)}}.track{animation:slide 8s linear infinite paused}',
    'a scroll-driven animation that only ever adds visibility' => '@keyframes fadeOutIn{0%{opacity:1}100%{opacity:1}}.bar{animation:fadeOutIn 1s backwards;animation-timeline:scroll()}',
    'an animation whose keyframes are not in the stylesheet' => '.hero{animation:elsewhere 1s backwards paused}',
    'a stylesheet with no animations at all' => '.hero{opacity:1}',
) as $description => $css ) {
    $assert(array() === $settler->settleRules($css), 'leaves alone: ' . $description, implode(' | ', $settler->settleRules($css)));
}

// Pseudo-elements are decoration, not the imported content the repair protects.
$assert(
    array() === $settler->settleRules($fadeIn . '.hero::after{animation:motion-fadeIn 1s backwards paused}'),
    'pseudo-element animations are not restated'
);

// Keyframes are found wherever they are declared, including inside conditions.
$nested = '@media screen{@keyframes motion-fadeIn{0%{opacity:0}to{opacity:1}}}.hero{animation:motion-fadeIn 1s backwards paused}';
$assert(
    array( ':root .hero{animation:none!important;opacity:1!important}' ) === $settler->settleRules($nested),
    'keyframes nested in a condition are still read',
    implode(' | ', $settler->settleRules($nested))
);

$names = array();
( new CssStylesheetTransformer() )->visitKeyframeRules('@-webkit-keyframes "quoted"{from{opacity:0}}@media screen{@keyframes nested{to{opacity:1}}}@font-face{font-family:x}', static function (string $name) use (&$names): void {
    $names[] = $name;
});
$assert(array( 'quoted', 'nested' ) === $names, 'keyframes visiting reports prefixed, quoted, and nested rules only', implode(',', $names));

// End to end: the hidden content paints, in the theme CSS and in the editor.
$html = <<<'HTML'
<div id="page">
  <h2 id="comp-k3nod418">We have the freedom to choose, so we chose to be good.</h2>
  <p id="comp-k3jrzme8">Our mission is a kinder salon.</p>
</div>
HTML;
$css = '@keyframes motion-fadeIn{0%{opacity:0}100%{opacity:var(--comp-opacity, 1)}}'
    . '@media (prefers-reduced-motion: no-preference){#comp-k3nod418{animation:motion-fadeIn 1200ms 1ms ease backwards 1 paused;animation-composition:replace}}'
    . '@supports (animation-timeline: view()){#comp-k3jrzme8{animation:motion-fadeIn 1200ms 1ms ease backwards 1;animation-play-state:running;animation-timeline:view();animation-range:entry 0% cover 40%}}';

$result = ( new HtmlTransformer() )->transform($html, array( 'static_css' => $css ))->toArray();
$assets = is_array($result['assets'] ?? null) ? $result['assets'] : array();
$collect = static function (array $assets, callable $keep): string {
    $chunks = array();
    foreach ( $assets as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') && $keep($asset) ) {
            $chunks[] = (string) ($asset['content'] ?? '');
        }
    }

    return implode("\n", $chunks);
};

$afterAuthor = $collect($assets, static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? ''));
$assert(str_contains($afterAuthor, ':root #comp-k3nod418{animation:none!important;opacity:var(--comp-opacity, 1)!important}'), 'the theme stylesheet settles the paused reveal after author CSS', $afterAuthor);
$assert(! str_contains($afterAuthor, ':root #comp-k3jrzme8{animation:none!important'), 'the theme stylesheet preserves the running scroll-timeline reveal', $afterAuthor);

// The artifact pipeline materializes the author stylesheets itself and hands the
// transform the projected copies, so the repair has to read those rather than the
// author CSS this method would otherwise inline.
$pipelineResult = ( new HtmlTransformer() )->transform($html, array(
    'skip_author_stylesheet_materialization' => true,
    'author_stylesheet_assets' => array( array( 'path' => 'assets/css/capture.css', 'content' => $css ) ),
))->toArray();
$pipelineAfterAuthor = $collect(
    is_array($pipelineResult['assets'] ?? null) ? $pipelineResult['assets'] : array(),
    static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? '')
);
$assert(str_contains($pipelineAfterAuthor, ':root #comp-k3nod418{animation:none!important;opacity:var(--comp-opacity, 1)!important}'), 'a pipeline transform settles the paused reveal from its materialized author stylesheet', $pipelineAfterAuthor);
$assert(! str_contains($pipelineAfterAuthor, ':root #comp-k3jrzme8{animation:none!important'), 'a pipeline transform preserves the running scroll timeline from its materialized author stylesheet', $pipelineAfterAuthor);

$editorStaticState = $collect($assets, static fn (array $asset): bool => 'editor-static-state' === ($asset['source'] ?? ''));
$assert(
    str_contains($editorStaticState, 'animation-play-state:running!important') && str_contains($editorStaticState, 'animation-timeline:auto!important'),
    'the editor static state overrides the play state and timeline it winds animations past',
    $editorStaticState
);

// Replay ownership belongs to the element, even when a paused rule is shared.
$replayHtml = <<<'HTML'
<div>
  <h2 id="driven" class="entrance" data-blocks-engine-capture-viewport-entrance='{"attributes":{"data-entered":{"before":null,"after":"done"}},"threshold":[0.1],"cssAnimations":[{"name":"reveal"}]}'>Welcome</h2>
  <p id="undriven" class="entrance">More information</p>
  <p id="other-binding" class="entrance" data-blocks-engine-capture-viewport-entrance='{"attributes":{},"threshold":[0.1],"cssAnimations":[{"name":"other"}]}'>Another binding</p>
  <p id="attribute-only" class="entrance" data-blocks-engine-capture-viewport-entrance='{"attributes":{"class":{"before":"entrance","after":"entrance visible"}},"threshold":[0.1]}'>Attribute entrance</p>
</div>
HTML;
$replayCss = $revealFrames . '.entrance{animation:reveal 1s backwards paused}';
foreach ( array(false, true) as $materialized ) {
    $options = $materialized
        ? array('skip_author_stylesheet_materialization' => true, 'author_stylesheet_assets' => array(array('path' => 'assets/css/entrance.css', 'content' => $replayCss)))
        : array('static_css' => $replayCss);
    $replayResult = ( new HtmlTransformer() )->transform($replayHtml, $options)->toArray();
    $support = $collect($replayResult['assets'], static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? ''));
    $document = new DOMDocument();
    $document->loadHTML($replayHtml);
    $settledIds = array();
    ( new CssStylesheetTransformer() )->visitStyleRules($support, static function (string $selector, string $body) use ($document, &$settledIds): void {
        if ( ! str_contains($body, 'animation:none!important') ) {
            return;
        }
        foreach ( array('driven', 'undriven', 'other-binding', 'attribute-only') as $id ) {
            $parsed = CssSelectorMatcher::parse($selector);
            $match = CssSelectorMatcher::matches($document->getElementById($id), $parsed);
            if ( $match['matches'] ?? false ) {
                $settledIds[$id] = true;
            }
        }
    });
    $assert(! isset($settledIds['driven']), 'replay-owned paused entrances have no applicable settle rule');
    $assert(isset($settledIds['undriven']), 'undriven paused entrances sharing the same rule still settle');
    $assert(isset($settledIds['other-binding']), 'replay ownership of another animation does not exempt this paused reveal');
    $assert(isset($settledIds['attribute-only']), 'attribute-only replay does not exempt an unbound paused reveal');
}

// The exclusion names the animation, not the record: its size must not follow
// the entrance count or the record length, and it must own the same elements.
$entranceName = 'révéal/in';
$entranceRecord = static fn (string $name, int $index): array => array(
    'attributes' => array('data-entered' => array('before' => null, 'after' => 'done')),
    'threshold' => array(0.1),
    'cssAnimations' => array(
        array('name' => 'other', 'frames' => array()),
        array('name' => $name, 'timing' => array('delay' => $index), 'frames' => array_fill(0, 40, array('opacity' => '0', 'transform' => "translateY({$index}px)"))),
    ),
);
$literal = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$entrancePage = static function (int $count) use ($entranceRecord, $entranceName, $literal): array {
    $records = array('undriven' => null);
    for ( $index = 0; $index < $count; ++$index ) {
        $records['driven-' . $index] = json_encode($entranceRecord($entranceName, $index), $literal);
    }
    $quoted = $entranceRecord('other', 0);
    $quoted['attributes']['aria-label'] = array('before' => null, 'after' => '"name":"' . $entranceName . '"');
    $records['undriven-longer-name'] = json_encode($entranceRecord($entranceName . '-up', 0), $literal);
    $records['undriven-quoted-name'] = json_encode($quoted, $literal);
    $records['undriven-rejected-record'] = json_encode(array_diff_key($entranceRecord($entranceName, 0), array('threshold' => true)), $literal);
    $html = '';
    foreach ( $records as $id => $record ) {
        $html .= '<p id="' . $id . '" class="entrance"' . ( null === $record ? '' : ' data-blocks-engine-capture-viewport-entrance="' . htmlspecialchars($record, ENT_QUOTES) . '"' ) . '>Text</p>';
    }

    return array($html, array_keys($records));
};
$entranceCss = '@keyframes ' . $entranceName . '{from{opacity:0}to{opacity:1}}.entrance{animation:' . $entranceName . ' 1s backwards paused}';
[ $fewHtml ] = $entrancePage(1);
[ $manyHtml, $manyIds ] = $entrancePage(60);
$manyRules = $settler->settleRules($entranceCss, '', $manyHtml);
$assert(1 === count($manyRules) && $settler->settleRules($entranceCss, '', $fewHtml) === $manyRules, 'the exclusion stays constant as entrances are added', strlen(implode('', $manyRules)) . ' bytes');
$manyDocument = new DOMDocument();
// The render filter may serve a record re-encoded with PHP's JSON escapes.
$manyDocument->loadHTML('<?xml encoding="UTF-8">' . $manyHtml
    . '<p id="driven-re-encoded" class="entrance" data-blocks-engine-capture-viewport-entrance="' . htmlspecialchars((string) json_encode($entranceRecord($entranceName, 0)), ENT_QUOTES) . '">Text</p>');
$manySelector = CssSelectorMatcher::parse(substr($manyRules[0] ?? '', 0, (int) strrpos($manyRules[0] ?? '', '{')));
foreach ( array_merge($manyIds, array('driven-re-encoded')) as $id ) {
    $settles = (bool) ( CssSelectorMatcher::matches($manyDocument->getElementById($id), $manySelector)['matches'] ?? false );
    $assert(str_starts_with($id, 'undriven') === $settles, 'only entrances the replay does not drive settle', $id);
}

// A phone sheet can name another entrance than the desktop sheet for one
// element. Its repair must not cancel the desktop entrance the replay drives.
$otherDeviceCss = $revealFrames . '#card:not([data-entered="done"]){animation:reveal 1s backwards paused}';
$otherDeviceCard = static fn (string $after): string => '<div id="card" data-blocks-engine-capture-viewport-entrance="'
    . htmlspecialchars((string) json_encode(array('attributes' => array('data-entered' => array('before' => null, 'after' => $after)), 'threshold' => array(0.1), 'cssAnimations' => array(array('name' => 'fade')))), ENT_QUOTES) . '">Card</div>';
foreach ( array(
    'a replayed entrance keeps its animation when another device names a different one' => array($otherDeviceCard('done'), false),
    'a rule the final pose does not release still settles' => array($otherDeviceCard('seen'), true),
    'an element without replay still settles' => array('<div id="card">Card</div>' . str_replace('id="card"', 'id="other"', $otherDeviceCard('done')), true),
) as $label => [ $cardHtml, $settles ] ) {
    $rules = $settler->settleRules($otherDeviceCss, '', $cardHtml);
    $cardDocument = new DOMDocument();
    $cardDocument->loadHTML($cardHtml);
    $selector = CssSelectorMatcher::parse(substr($rules[0] ?? '', 0, (int) strrpos($rules[0] ?? '', '{')));
    $assert(1 === count($rules) && $settles === (bool) ( CssSelectorMatcher::matches($cardDocument->getElementById('card'), $selector)['matches'] ?? false ), $label, implode('', $rules));
}

// A different device's rule may be released by several recorded bindings.
// The container tests should not be repeated for every animation name.
$sharedGuardHtml = '';
$sharedGuardIds = array('slide', 'glow', 'lift', 'unrelated');
foreach ( $sharedGuardIds as $binding ) {
    $record = array(
        'attributes' => array('data-entered' => array('before' => null, 'after' => 'unrelated' === $binding ? 'seen' : 'done')),
        'threshold' => array(0.1),
        'cssAnimations' => array(array('name' => $binding)),
    );
    $sharedGuardHtml .= '<p id="' . $binding . '" class="tile" data-blocks-engine-capture-viewport-entrance="'
        . htmlspecialchars((string) json_encode($record), ENT_QUOTES) . '">Replay tile</p>';
}
$sharedGuardResult = ( new HtmlTransformer() )->transform($sharedGuardHtml, array(
    'static_css' => $revealFrames . '.tile:not([data-entered="done"]){animation:reveal 1s backwards paused}',
))->toArray();
$sharedGuardCss = $collect($sharedGuardResult['assets'], static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? ''));
$assert(1 === substr_count($sharedGuardCss, '"cssAnimations":'), 'the repair shares the container tests across differently named bindings');
$sharedGuardDocument = new DOMDocument();
$sharedGuardDocument->loadHTML($sharedGuardHtml);
$sharedGuardMatches = array();
( new CssStylesheetTransformer() )->visitStyleRules($sharedGuardCss, static function (string $selector, string $body) use ($sharedGuardDocument, $sharedGuardIds, &$sharedGuardMatches): void {
    if ( ! str_contains($body, 'animation:none!important') || ! str_contains($selector, '"cssAnimations":') ) {
        return;
    }
    $parsed = CssSelectorMatcher::parse($selector);
    foreach ( $sharedGuardIds as $id ) {
        if ( CssSelectorMatcher::matches($sharedGuardDocument->getElementById($id), $parsed)['matches'] ?? false ) {
            $sharedGuardMatches[] = $id;
        }
    }
});
$assert(array('unrelated') === $sharedGuardMatches, 'the compact guard still excludes all and only the replayed bindings', implode(', ', $sharedGuardMatches));

if ( $failures > 0 ) {
    fwrite(STDERR, "reveal animation settling: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "reveal animation settling: {$passes} passed\n");
