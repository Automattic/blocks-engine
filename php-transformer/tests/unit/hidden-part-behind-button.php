<?php
declare(strict_types=1);

/** A part of the page that only a button's dropped script shows opens as a block, or stays readable. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$pair = static fn (int $n): string => '<h2><button type="button" aria-expanded="false" aria-controls="a' . $n . '">Question ' . $n . '</button></h2><div id="a' . $n . '" hidden><p>Answer ' . $n . '.</p></div>';
$button = '<button type="button" aria-expanded="false" aria-controls="m">More</button>';
$part = '<div id="m" hidden><p>More text.</p></div>';

$unnamed = static fn (int $n): string => str_replace(array( ' aria-controls="a' . $n . '"', ' id="a' . $n . '"' ), '', $pair($n));
$more = '<button aria-expanded="false">More</button>';
$note = '<div hidden><p>More text.</p></div>';
$popup = '<button aria-haspopup="dialog">Red bag</button>';
$card = '<article>' . $popup . '<p hidden>Made of leather.</p></article>';
$dialog = '<dialog><p></p></dialog><script>document.querySelectorAll(\'article button\').forEach(b=>b.onclick=()=>{const d=document.querySelector(\'dialog\');d.querySelector(\'p\').textContent=b.parentElement.querySelector(\'[hidden]\').textContent;d.showModal()});</script>';

$failures = 0;
foreach ( array(
    // Page body, number of opening blocks, whether content outside them stays hidden, and optional required text.
    'question in main'         => array( '<main><h1>Cafe</h1>' . $pair(1) . '<p>After</p></main>', 1, false ),
    'two questions in main'    => array( '<main><h1>Cafe</h1>' . $pair(1) . $pair(2) . '</main>', 2, false ),
    'two questions in section' => array( '<main><section>' . $pair(1) . $pair(2) . '</section></main>', 2, false ),
    'read more'                => array( '<main><p>Open daily.</p>' . $button . $part . '<p>After</p></main>', 1, false ),
    'part further down'        => array( '<main><div>' . $button . '</div><p>One.</p>' . $part . '</main>', 0, false ),
    'rule reads the place'     => array( '<style>main>h2{color:#c00}</style><main><h1>Cafe</h1>' . $pair(1) . '</main>', 0, false ),
    'menu in the header'       => array( '<header>' . $button . '<div id="m" hidden><a href="/a">A</a> <a href="/b">B</a></div></header><main><p>Text</p></main>', 0, true ),
    'hidden without a button'  => array( '<main><p>One.</p>' . $part . '</main>', 0, true ),
    'dialog'                   => array( '<main><p>One.</p>' . $button . '<div id="m" role="dialog" hidden><p>More text.</p></div></main>', 0, true ),
    'unnamed question in main'    => array( '<main><h1>Cafe</h1>' . str_replace(' aria-controls="a1"', '', $pair(1)) . '</main>', 1, false, array( 'Answer 1.' ) ),
    'unnamed questions in main'   => array( '<main><h1>Cafe</h1>' . $unnamed(1) . $unnamed(2) . '</main>', 2, false, array( 'Answer 1.', 'Answer 2.' ) ),
    'unnamed questions in section' => array( '<main><section>' . $unnamed(1) . $unnamed(2) . '</section></main>', 2, false, array( 'Answer 1.', 'Answer 2.' ) ),
    'unnamed read more'            => array( '<main><p>Open daily.</p>' . $more . $note . '</main>', 1, false, array( 'More text.' ) ),
    'unnamed selector fallback'   => array( '<style>main>h2{color:#c00}</style><main><h1>Cafe</h1>' . $unnamed(1) . '</main>', 0, false, array( 'Answer 1.' ) ),
    'one card'                    => array( $card . $dialog, 0, false, array( 'Made of leather.' ) ),
    'cards in main'               => array( '<main>' . $card . str_replace('leather', 'canvas', $card) . '</main>' . $dialog, 0, false, array( 'Made of leather.', 'Made of canvas.' ) ),
    'cards in a grid'             => array( '<main><section style="display:grid">' . $card . str_replace($popup, '<div>' . $popup . '</div><p>In stock.</p>', str_replace('leather', 'canvas', $card)) . '</section></main>' . $dialog, 0, false, array( 'Made of leather.', 'Made of canvas.' ) ),
    'unnamed menu'                => array( '<main><button aria-expanded="false" aria-haspopup="menu">Menu</button><div role="menu" hidden><a role="menuitem" href="/a">A</a></div></main>', 0, true ),
    'controls another element'    => array( '<main>' . $button . $note . '<p id="m">Visible target.</p></main>', 0, true ),
    'dialog controls another'     => array( '<main>' . str_replace('<button', '<button aria-controls="target"', $popup) . $note . '</main><dialog id="target"></dialog>', 0, true ),
    'tabs'                        => array( '<main><div role="tablist"><button role="tab" aria-expanded="false" aria-selected="false">Tab</button></div><div role="tabpanel" hidden><p>Tab content.</p></div></main>', 0, true ),
    'success message'             => array( '<main><button>Save</button><div hidden><p>Saved.</p></div></main>', 0, true ),
    'error message'               => array( '<main><div hidden><p>Could not save.</p></div></main>', 0, true ),
    'hidden script template'      => array( '<main><button>Add row</button><div id="sample" hidden><p>Sample row.</p></div></main>', 0, true ),
    'unrelated hidden part'       => array( '<main><article>' . $popup . '</article><section>' . $note . '</section></main>', 0, true ),
    'two possible parts'          => array( '<main><article><div>' . $popup . '</div>' . $note . '<p hidden>Other text.</p></article></main>', 0, true ),
    'two possible buttons'        => array( '<main><article>' . $popup . $popup . '<p>In stock.</p>' . $note . '</article></main>', 0, true ),
) as $case => $row ) {
    [$body, $opens, $hidden] = $row;
    $markup = ( new HtmlTransformer() )->transform('<!doctype html><html lang="en"><head><title>T</title></head><body>' . $body . '</body></html>')->toArray()['serialized_blocks'];
    $actual = array( preg_match_all('/<!-- wp:(?:details|accordion-item)\b/', $markup), 1 === preg_match('/<!-- wp:(?!accordion-panel)[^>]*"hidden":/', $markup) );
    $missing = array_filter($row[3] ?? array(), static fn (string $text): bool => ! str_contains($markup, $text));
    if ( array( $opens, $hidden ) !== $actual || array() !== $missing ) {
        fwrite(STDERR, 'FAIL ' . $case . ': ' . json_encode($actual) . ', missing text: ' . json_encode($missing) . "\n" . $markup . PHP_EOL);
        ++$failures;
    }
}
if ( 0 < $failures ) {
    exit(1);
}
// In a static upload the script is absent. The only card copy stays
// editable in a closed dialog, not visible below its thumbnail at rest.
$markup = (new HtmlTransformer())->transform(
    '<style>.cards{display:grid;grid-template-columns:1fr 1fr}.tile img{width:100%}</style>'
    . '<main><div class="cards"><article>'
    . '<button id="tile-opener" class="tile" aria-haspopup="dialog"><img src="/pear.jpg" alt="">Orchard tour</button>'
    . '<p hidden>Meet at the east gate.</p></article></div></main>'
)->toArray()['serialized_blocks'];
if (!preg_match('/"blocksEngineDialog":\{"tagName":"dialog","attributes":\{"id":"([^"]+)"[^}]*"data-blocks-engine-triggers":"tile-opener"[^}]*\},"addCloseButton":true\}\}[^>]*--><div[^>]*>(?:(?!<!-- \/wp:group -->).)*Meet at the east gate\./s', $markup, $dialogMatch)
    || !str_contains($markup, '"aria-controls":"' . $dialogMatch[1] . '"')
    || 1 !== substr_count($markup, 'Meet at the east gate.')) {
    throw new RuntimeException('The thumbnail must open a closed dialog containing the single editable copy.');
}

echo "hidden part behind a button: passed\n";
