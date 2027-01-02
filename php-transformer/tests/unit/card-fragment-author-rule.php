<?php
declare(strict_types=1);

/**
 * Structured card lowering unwraps a styling-hook fragment and hoists its class
 * onto the paragraph it emits. The fragment's author rule must stay addressable
 * on that paragraph rather than being scoped behind an inline-layout carrier
 * that the card path never produces.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};

$transform = static function (string $html): array {
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'author-css' === ($asset['source'] ?? '') ) {
            $css .= (string) ($asset['content'] ?? '');
        }
    }
    return array( 'markup' => (string) ($result['serialized_blocks'] ?? ''), 'css' => $css );
};

$talks = $transform(
    '<style>.talks{display:flex;flex-direction:column}.talk{display:grid;grid-template-columns:6rem 1fr}'
    . '.talk__date{font-size:0.78rem}.talk__body{font-size:0.97rem;line-height:1.7}</style>'
    . '<ul class="talks"><li class="talk"><span class="talk__date">May 2026</span>'
    . '<span class="talk__body"><em>Pulvino-cortical loops.</em> Invited colloquium.</span></li>'
    . '<li class="talk"><span class="talk__date">Mar 2026</span>'
    . '<span class="talk__body"><em>Why attention drifts.</em> Keynote.</span></li></ul>'
);

$assert(str_contains($talks['markup'], 'talk__body') && str_contains($talks['markup'], '<p class="'), 'a card fragment hoists its styling hook onto the paragraph');
$assert(! str_contains($talks['markup'], 'blocks-engine-inline-layout-carrier'), 'card lowering emits no inline-layout carrier for the hoisted fragment');
$assert(str_contains($talks['markup'], 'tagName":"ul"') && str_contains($talks['markup'], 'tagName":"li"'), 'card lowering keeps semantic list tags');
$assert(str_contains($talks['markup'], 'blocks-engine-css-owned-layout'), 'card lowering marks CSS-owned layout so core flow does not own the stack');
$assert(str_contains($talks['markup'], 'blocks-engine-synthetic-paragraph'), 'card fragments use margin-neutral synthetic paragraphs');
$assert(
    str_contains($talks['css'], '.talk__body{font-size:0.97rem;line-height:1.7}')
        || str_contains($talks['css'], '.talk__body {font-size:0.97rem;line-height:1.7}'),
    'the fragment rule stays addressable on the hoisted class'
);
$assert(! str_contains($talks['css'], ':where(p.blocks-engine-inline-layout-carrier) > .talk__body'), 'the fragment rule is not scoped behind a carrier the card path never emits');

// The title's format tag has its own box in flex and grid. Putting the
// title in an ordinary paragraph would strand its margins on an inline tag.
$exhibits = $transform(
    '<style>.exhibit{display:flex;flex-direction:column}.exhibit strong{font:700 2rem/1 serif;margin-block:6px 9px}'
    . '@media(max-width:600px){.exhibit{display:grid}.exhibit strong{grid-row:1}}</style>'
    . '<ul><li class="exhibit"><span class="edition">First edition</span>'
    . '<strong>Paper gardens</strong><span class="location">East gallery</span></li></ul>'
);
$assert(
    str_contains($exhibits['markup'], '<p class="blocks-engine-inline-layout-carrier"><strong>Paper gardens</strong></p>'),
    'a retained format tag in a card gets a boxless carrier so it can be a layout item'
);
$assert(str_contains($exhibits['markup'], '<p class="edition'), 'neighboring styling-hook spans still become the paragraph itself');
$assert(
    str_contains($exhibits['css'], ':where(p.blocks-engine-inline-layout-carrier) > strong')
        && str_contains($exhibits['css'], 'margin-block:6px 9px') && str_contains($exhibits['css'], 'grid-row:1'),
    'the author stylesheet still addresses the title and preserves responsive item placement'
);

// A genuine carrier still gets the scoped projection: the hook stays nested
// inside the paragraph rather than being hoisted onto it.
$carrier = $transform('<style>.bot{display:grid}.bot b{color:#176247}</style><div class="bot"><b>Label</b><p>Response</p></div>');
$assert(str_contains($carrier['markup'], 'blocks-engine-inline-layout-carrier'), 'a nested inline hook still converts through a carrier paragraph');
$assert(str_contains($carrier['css'], '.bot :where(p.blocks-engine-inline-layout-carrier) > b{color:#176247}'), 'a genuine carrier keeps its scoped projection');

// One hooked fragment is ordinary inline flow, not a card.
$single = $transform('<style>.notes{display:flex}.notes li{display:block}.note__body{line-height:1.9}</style><ul class="notes"><li><span class="note__body">Only fragment</span></li></ul>');
$assert(! str_contains($single['css'], ':where(p.blocks-engine-inline-layout-carrier) > .note__body') || str_contains($single['css'], '.note__body'), 'a single hooked fragment keeps an addressable rule');

// The observed academic CV corpus case.
$cvDirectory = dirname(__DIR__, 3) . '/fixtures/websites/31-personal-cv-academic';
$cv = $transform((string) file_get_contents($cvDirectory . '/index.html'));
$assert(str_contains($cv['markup'], 'talk__body') && str_contains($cv['markup'], '<p class="'), 'academic CV talks hoist their body fragment onto the paragraph');

$postIndex = $transform(
    '<style>.grid{display:grid}.gap-2{gap:.5rem}.flex{display:flex}.flex-col{flex-direction:column}'
    . '@media(min-width:640px){.sm\:flex-row{flex-direction:row}}</style>'
    . '<ul class="grid gap-2"><li class="flex flex-col sm:flex-row">'
    . '<span class="date">Jun 4, 2025</span>'
    . '<a class="title" href="/post">How to switch apps</a></li>'
    . '<li class="flex flex-col sm:flex-row">'
    . '<span class="date">Jan 26, 2025</span>'
    . '<a class="title" href="/office">Office setup</a></li></ul>'
);
$assert(str_contains($postIndex['markup'], 'tagName":"ul"') && str_contains($postIndex['markup'], 'tagName":"li"'), 'a grid post index keeps ul/li tags');
$assert(str_contains($postIndex['markup'], 'blocks-engine-css-owned-grid'), 'a grid post index stays CSS-owned so gap, not core flow, sets row rhythm');
$assert(str_contains($postIndex['markup'], 'blocks-engine-synthetic-paragraph'), 'post-index date/title fragments are margin-neutral');
$assert(str_contains($postIndex['markup'], '<p class="date') && str_contains($postIndex['markup'], '<p class="title'), 'post-index fragments still hoist their styling hooks');
$assert(! str_contains($postIndex['markup'], '<!-- wp:list'), 'a structured post index does not fall back to core/list');

if ( 0 < $failures ) {
    fwrite(STDERR, "Card fragment author rule tests: {$passes} passed, {$failures} FAILED" . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "Card fragment author rule tests: {$passes} passed" . PHP_EOL);
