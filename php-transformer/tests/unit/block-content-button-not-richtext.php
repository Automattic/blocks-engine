<?php
declare(strict_types=1);

/**
 * A <button> (or button-signaled <a>) whose subtree is branching flow content
 * is not a core/button candidate. Flattening it into RichText destroys headings
 * and concatenates distinct blocks into one uneditable text run.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$blockNames = static function (array $blocks) use (&$blockNames): array {
    $names = array();
    foreach ( $blocks as $block ) {
        if ( ! empty($block['blockName']) ) {
            $names[] = $block['blockName'];
        }
        if ( ! empty($block['innerBlocks']) ) {
            $names = array_merge($names, $blockNames($block['innerBlocks']));
        }
    }

    return $names;
};

$flattenButtonTexts = static function (array $blocks) use (&$flattenButtonTexts): array {
    $texts = array();
    foreach ( $blocks as $block ) {
        if ( 'core/button' === ( $block['blockName'] ?? '' ) ) {
            $texts[] = (string) ( $block['attrs']['text'] ?? '' );
        }
        if ( ! empty($block['innerBlocks']) ) {
            $texts = array_merge($texts, $flattenButtonTexts($block['innerBlocks']));
        }
    }

    return $texts;
};

$cardButton = ( new HtmlTransformer() )->transform(
    '<main><button type="button">'
    . '<div><h3>Orangutan TT\'s</h3><p>70% Indica / 30% Sativa</p></div>'
    . '<div><p>Offers significant analgesic and anxiolytic effects.</p></div>'
    . '</button></main>'
)->toArray();
$cardNames = $blockNames($cardButton['blocks'] ?? array());
$cardMarkup = (string) ( $cardButton['serialized_blocks'] ?? '' );
$cardButtonTexts = $flattenButtonTexts($cardButton['blocks'] ?? array());

$assert(
    in_array('core/heading', $cardNames, true) && in_array('core/paragraph', $cardNames, true),
    'a button wrapping a heading plus flow content keeps core/heading and core/paragraph',
    $cardMarkup
);
$assert(
    ! in_array('core/button', $cardNames, true),
    'a button wrapping a heading plus flow content does not become core/button',
    $cardMarkup
);
$assert(
    str_contains($cardMarkup, 'Orangutan TT') && str_contains($cardMarkup, 'Offers significant analgesic'),
    'the heading title and description remain distinct visible content',
    $cardMarkup
);
foreach ( $cardButtonTexts as $text ) {
    $assert(
        ! str_contains($text, 'Orangutan TT') || ! str_contains($text, 'Offers significant analgesic'),
        'heading and description are not concatenated into one button text attribute',
        $text
    );
}

$direct = ( new HtmlTransformer() )->transform(
    '<main><button type="button"><h3>Cultivar name</h3><p>Lineage text</p></button></main>'
)->toArray();
$directNames = $blockNames($direct['blocks'] ?? array());
$directMarkup = (string) ( $direct['serialized_blocks'] ?? '' );
$assert(
    in_array('core/heading', $directNames, true) && in_array('core/paragraph', $directNames, true) && ! in_array('core/button', $directNames, true),
    'a button whose direct children are a heading and a paragraph keeps those as inner blocks',
    $directMarkup
);

$cardAnchor = ( new HtmlTransformer() )->transform(
    '<main><a href="/strain" style="padding:16px;background:#fff;border-radius:4px;display:flex">'
    . '<h3>Cultivar name</h3><p>Lineage text</p></a></main>'
)->toArray();
$anchorNames = $blockNames($cardAnchor['blocks'] ?? array());
$anchorMarkup = (string) ( $cardAnchor['serialized_blocks'] ?? '' );
$assert(
    in_array('core/heading', $anchorNames, true) && in_array('core/paragraph', $anchorNames, true),
    'a button-signaled anchor wrapping a heading plus a paragraph keeps those as inner blocks',
    $anchorMarkup
);
$assert(
    ! in_array('core/button', $anchorNames, true),
    'a button-signaled card anchor does not flatten into core/button RichText',
    $anchorMarkup
);

$ctaLabel = ( new HtmlTransformer() )->transform(
    '<main><a class="primary-button" href="/book" style="padding:10px 16px;background:#135e96"><h3>Reserve now</h3><span aria-hidden="true"></span></a></main>'
)->toArray();
$ctaNames = $blockNames($ctaLabel['blocks'] ?? array());
$ctaMarkup = (string) ( $ctaLabel['serialized_blocks'] ?? '' );
$assert(
    in_array('core/button', $ctaNames, true) && ! in_array('core/heading', $ctaNames, true),
    'an anchor painting its own chrome keeps a sole direct heading label as a native button',
    $ctaMarkup
);

// Sibling share controls of one source shape lower to one core structure,
// however deep their icon sits: an <img> icon must not drop the button to a
// plain group, and an inline SVG two wrappers deep must not keep a generated
// layout-shell (#7952). Both become the native-control core/group the photo
// button path publishes as a <button>, around their editable icon and label.
$shareItems = ( new HtmlTransformer() )->transform(
    '<ul>'
    . '<li><button class="w-full py-2.5 px-4"><div class="flex flex-col items-center gap-1"><img src="whatsapp.svg" width="34" height="34" alt=""><p>WhatsApp</p></div></button></li>'
    . '<li><button class="w-full py-2.5 px-4"><div class="flex flex-col items-center gap-1"><div class="rounded-full border-1.5 p-1"><div class="r-icon flex"><svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></div></div><p>Copiar enlace</p></div></button></li>'
    . '</ul>'
)->toArray();
$shareMarkup = (string) ( $shareItems['serialized_blocks'] ?? '' );
$controlShapes = array();
$collectControls = static function (array $blocks) use (&$collectControls, &$controlShapes, $blockNames): void {
    foreach ( $blocks as $block ) {
        if ( 'core/group' === ( $block['blockName'] ?? '' ) && 'button' === ( $block['attrs']['metadata']['blocksEngineControlTagName'] ?? null ) ) {
            $controlShapes[] = array(
                'class' => (string) ( $block['attrs']['metadata']['blocksEngineControlBox']['class'] ?? '' ),
                'names' => $blockNames($block['innerBlocks'] ?? array()),
            );
            continue;
        }
        $collectControls($block['innerBlocks'] ?? array());
    }
};
$collectControls($shareItems['blocks'] ?? array());
$assert(! str_contains($shareMarkup, '/layout-shell'), 'a block-content share button does not keep a generated layout-shell', $shareMarkup);
$assert(2 === count($controlShapes), 'both share buttons keep their button semantics as a native-control core/group', $shareMarkup);
$assert(
    2 === count($controlShapes) && $controlShapes[0] === $controlShapes[1],
    'sibling share buttons lower to the same core structure and source box',
    json_encode($controlShapes) . ' ' . $shareMarkup
);
$assert(
    2 === count($controlShapes) && 'w-full py-2.5 px-4' === $controlShapes[0]['class'] && in_array('core/image', $controlShapes[0]['names'], true) && in_array('core/paragraph', $controlShapes[0]['names'], true),
    'each share button keeps its source classes around an editable icon and label',
    json_encode($controlShapes)
);
$assert(2 === substr_count($shareMarkup, '"tagName":"li"'), 'each share button stays inside its own list item', $shareMarkup);
$assert('pass' === ( $shareItems['source_reports']['wp_block_validity']['status'] ?? null ), 'the share buttons keep canonical block validity', $shareMarkup);

// A filled icon tile above the label is a second painted box. core/button's
// phrasing label unwraps every div, so the tile and its size would vanish and
// the card would render shorter than the source. Keep the native-control
// group so the tile stays a block of its own.
$tileCards = ( new HtmlTransformer() )->transform(
    '<style>.card{display:flex;flex-direction:column;align-items:center;padding:16px}'
    . '.tile{width:48px;height:48px;border-radius:12px;background:#0b1f3a;display:flex;align-items:center;justify-content:center;margin-bottom:12px}'
    . '.num{font-size:11px;font-weight:700}.label{font-size:14px;font-weight:700}</style>'
    . '<main><div style="display:grid;grid-template-columns:repeat(2,1fr)">'
    . '<button class="card"><div class="tile"><i class="icon"></i></div><span class="num">01</span><span class="label">First service</span></button>'
    . '<button class="card"><div class="tile"><i class="icon"></i></div><span class="num">02</span><span class="label">Second service</span></button>'
    . '</div></main>'
)->toArray();
$tileMarkup = (string) ( $tileCards['serialized_blocks'] ?? '' );
$controlShapes = array();
$collectControls($tileCards['blocks'] ?? array());
$assert(! in_array('core/button', $blockNames($tileCards['blocks'] ?? array()), true), 'a button holding a painted icon tile does not flatten into core/button RichText', $tileMarkup);
$assert(2 === count($controlShapes), 'both tile cards keep their button semantics as a native-control core/group', $tileMarkup);
$assert(2 === substr_count($tileMarkup, 'class="wp-block-group tile'), 'each card keeps its painted icon tile as its own block', $tileMarkup);
$assert(str_contains($tileMarkup, '>01<') && str_contains($tileMarkup, '>First service<'), 'the card number and label stay visible text', $tileMarkup);
$assert('pass' === ( $tileCards['source_reports']['wp_block_validity']['status'] ?? null ), 'the tile cards keep canonical block validity', $tileMarkup);

// The painted tile can be the whole control: a picture placeholder draws a
// filled box around one centred icon and has no label. The tile sets the size
// and colour of the picture, so without it only the bare icon would be left.
$pictureButton = static fn (string $background): array => ( new HtmlTransformer() )->transform(
    '<style>.stage{width:240px}.open{display:block;width:100%;padding:0;border:0;background:none}'
    . '.tile{display:flex;align-items:center;justify-content:center;width:100%;height:240px;' . $background . '}</style>'
    . '<main><div class="stage"><button type="button" class="open"><div><div class="tile">'
    . '<svg viewBox="0 0 100 100" width="100" height="100" fill="currentColor" style="width:60%;max-width:100px"><path d="M0 0h100v100H0z"/></svg>'
    . '</div></div></button></div></main>'
)->toArray();
$picture = $pictureButton('background-color:#e8e6e6');
$pictureMarkup = (string) ( $picture['serialized_blocks'] ?? '' );
$controlShapes = array();
$collectControls($picture['blocks'] ?? array());
$assert(1 === preg_match('/class="wp-block-group[^"]*\btile\b/', $pictureMarkup), 'an unlabelled button keeps the painted tile around its picture', $pictureMarkup);
$assert(1 === count($controlShapes) && 'open' === $controlShapes[0]['class'] && in_array('core/image', $controlShapes[0]['names'], true), 'the picture stays an editable image inside one native control', $pictureMarkup);
$assert('pass' === ( $picture['source_reports']['wp_block_validity']['status'] ?? null ), 'the picture button keeps canonical block validity', $pictureMarkup);
// Without paint there is no box to lose: the icon button lowers as before.
$plain = $pictureButton('');
$assert(in_array('core/button', $blockNames($plain['blocks'] ?? array()), true), 'an unpainted wrapper does not change an icon button', (string) ( $plain['serialized_blocks'] ?? '' ));

if ( $failures > 0 ) {
    fwrite(STDERR, "block-content-button-not-richtext tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}

echo 'block-content-button-not-richtext tests: ' . $passes . " passed\n";
