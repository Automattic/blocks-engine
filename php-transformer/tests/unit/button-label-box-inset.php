<?php
declare(strict_types=1);

/**
 * A button label often sits in an inner box with its own margin or padding.
 * core/button has no element for that box, so its spacing belongs to the
 * link's padding: natively when one value holds at every width, and in a
 * rule the padding control overrides when a breakpoint changes it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, mixed $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' - ' . (is_string($detail) ? $detail : json_encode($detail)) . PHP_EOL);
};

/** @return array{padding: ?array<string, string>, css: string, markup: string} */
$convert = static function (string $css, string $control): array {
    $result = (new HtmlTransformer())->transform('<style>.btn{display:inline-block;background:#246;color:#fff;border:0}' . $css . '</style><main><p>Intro</p><div>' . $control . '</div></main>', array())->toArray();
    $find = static function (array $blocks) use (&$find): ?array {
        foreach ( $blocks as $block ) {
            if ( 'core/button' === ($block['blockName'] ?? '') ) return $block;
            if ( null !== ($found = $find($block['innerBlocks'] ?? array())) ) return $found;
        }
        return null;
    };
    $button = $find($result['blocks'] ?? array());
    $sheets = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') ) $sheets .= ($asset['content'] ?? '') . "\n";
    }
    return array( 'padding' => $button['attrs']['style']['spacing']['padding'] ?? null, 'css' => $sheets, 'markup' => (string) ($result['serialized_blocks'] ?? '') );
};
$box = static fn (string $top, string $right, string $bottom, string $left): array => array( 'top' => $top, 'right' => $right, 'bottom' => $bottom, 'left' => $left );
$same = static function (?array $actual, array $expected): bool {
    if ( null === $actual ) return false;
    ksort($actual);
    ksort($expected);
    return $actual === $expected;
};
$link = static fn (string $label): string => '<a class="btn" href="/watch">' . $label . '</a>';
$button = static fn (string $label): string => '<button class="btn" type="button">' . $label . '</button>';

// The folded box also aligned its text: the link restates that alignment.
$table = '.btn{display:table;width:153px;height:42px}.btn div{display:table-cell;vertical-align:middle}';
foreach ( array(
    'a centered cell'         => array( $table . '.btn div{text-align:center}', '~\){text-align:center!important;display:grid;align-content:center}~' ),
    'a middle cell'           => array( $table, '~\){display:grid;align-content:center}~' ),
    'a cell above breakpoint' => array( $table . '@media(min-width:700px){.btn div{text-align:center}}', '~@media \(min-width:700px\)\{[^{}]*label-align[^{}]*\{text-align:center!important~' ),
) as $case => $expected ) {
    $row = $convert($expected[0], $link('<div>Watch</div>'));
    $assert(1 === preg_match($expected[1], $row['css']), "{$case} keeps its label position", $row['css']);
}
// Automatic margins place the label in a flex row, whatever packing the row declares.
$row = '.btn{display:flex;width:200px;padding:6px 12px;justify-content:flex-start}';
foreach ( array(
    'both sides'        => array( $row . '.btn div{display:block;margin:0 auto}', 'justify-content:center' ),
    'the left side'     => array( $row . '.btn div{margin-left:auto}', 'justify-content:right' ),
    'the right side'    => array( $row . '.btn div{margin-right:auto}', 'justify-content:left' ),
    'a growing label'   => array( $row . '.btn div{margin:0 auto;flex:1}', '' ),
    'a block button'    => array( '.btn{display:block;width:200px;padding:6px 12px}.btn div{margin:0 auto}', '' ),
    'a column'          => array( $row . '.btn{flex-direction:column}.btn div{margin:0 auto}', '' ),
) as $case => [$css, $packing] ) {
    foreach ( array( 'link' => $link, 'button' => $button ) as $kind => $control ) {
        $sheet = $convert($css, $control('<div>Watch</div>'))['css'];
        $assert('' === $packing ? ! str_contains($sheet, 'label-align') : 1 === preg_match('~label-align[^{}]*\{' . $packing . '!important\}~', $sheet), "{$case}: a {$kind} places its caption by the label's automatic margins", $sheet);
    }
}
$assert(! str_contains($convert('.btn div{padding:2px}', $link('<div>Watch</div>'))['css'], 'label-align'), 'an unaligned label adds no alignment rule');

// One value at every width: the padding control owns it.
foreach ( array( 'link' => $link, 'button' => $button ) as $kind => $control ) {
    $row = $convert('.btn{padding:6px 12px}.btn div{margin:0 8px}', $control('<div>Watch</div>'));
    $assert($same($row['padding'], $box('6px', '20px', '6px', '20px')), "a {$kind} adds the label margin to its padding", $row['padding']);
}
$row = $convert('.btn{padding:6px 12px}.btn div{margin:2px 8px;padding:1px 3px}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('9px', '23px', '9px', '23px')), 'label margin and padding both add to the control padding', $row['padding']);
$row = $convert('.btn{padding:.5rem .75rem}.btn div{margin:0 .5rem}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('.5rem', '1.25rem', '.5rem', '1.25rem')), 'the sum keeps a shared unit', $row['padding']);
$row = $convert('.btn{padding:6px 12px}.btn span{margin:0 8px}', $link('<span>Watch</span>'));
$assert($same($row['padding'], $box('6px', '12px', '6px', '12px')) && str_contains($row['markup'], '<mark'), 'a label box the saved label still renders is not counted twice', $row);
$row = $convert('.btn{padding:6px 12px}.btn div{margin:0 .5rem 0 0}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('6px', 'calc(12px + .5rem)', '6px', '12px')), 'mixed units add through calc() on the side that has a margin', $row['padding']);
$row = $convert('.btn{padding:6px 12px}.outer{margin:0 4px}.inner{padding:0 5px}', $link('<div class="outer"><div class="inner">Watch</div></div>'));
$assert($same($row['padding'], $box('6px', '21px', '6px', '21px')), 'nested label boxes add up', $row['padding']);

// A breakpoint changes the box: a rule carries each width, and it yields to a saved padding.
$row = $convert('.btn{padding:4px 8px}.btn div{margin:0 8px}@media(min-width:768px){.btn{padding:6px 12px}}', $link('<div>Watch</div>'));
$assert(null === $row['padding'], 'responsive padding is not frozen inline', $row['padding']);
$assert(1 === preg_match('/>\.wp-block-button__link:not\(\[style\*="padding"\]\)\{padding:4px 16px!important\}/', $row['css']), 'the base width carries the label margin', $row['css']);
$assert(1 === preg_match('/@media \(min-width:768px\)\{[^{}]*:not\(\[style\*="padding"\]\)\{padding:6px 20px!important\}\}/', $row['css']), 'the wide width carries the label margin', $row['css']);
$row = $convert('.btn{padding:6px 12px}.btn div{margin:0 8px}@media(max-width:600px){.btn div{margin:0 2px}}', $link('<div>Watch</div>'));
$assert(null === $row['padding'] && str_contains($row['css'], '{padding:6px 14px!important}') && str_contains($row['css'], '{padding:6px 20px!important}'), 'a responsive label margin is carried at each width', $row);

// A sibling that never displays leaves the label box alone in the control.
$helper = '<div class="helper"><div></div></div>';
foreach ( array(
    'a rule-hidden sibling before the label'  => array( '.helper{display:none}', $helper . '<div class="label">Watch</div>' ),
    'a rule-hidden sibling after the label'   => array( '.helper{display:none}', '<div class="label">Watch</div>' . $helper ),
    'an inline-hidden sibling'                => array( '', '<div style="display:none"><div></div></div><div class="label">Watch</div>' ),
    'a sibling with the hidden attribute'     => array( '', '<div hidden><div></div></div><div class="label">Watch</div>' ),
    'a hidden sibling and a hidden inner box' => array( '.helper{display:none}', $helper . '<div class="label">Watch<div style="display:none"> </div></div>' ),
) as $case => $source ) {
    foreach ( array( 'link' => $link, 'button' => $button ) as $kind => $control ) {
        $row = $convert('.btn{display:inline-flex;padding:8px 12px}.label{margin:0 8px}' . $source[0], $control($source[1]));
        $assert($same($row['padding'], $box('8px', '20px', '8px', '20px')), "{$case} does not cost a {$kind} its label margin", $row['padding']);
        $assert(1 === substr_count($row['markup'], '<!-- wp:button '), "{$case} keeps the {$kind} one core/button", $row['markup']);
    }
}
$row = $convert('.btn{display:inline-flex;padding:8px 12px}.label{margin:0 8px;padding:1px 3px}.helper{display:none}', $link($helper . '<div class="label">Watch</div>'));
$assert($same($row['padding'], $box('9px', '23px', '9px', '23px')), 'label margin and padding both add beside a hidden sibling', $row['padding']);
$row = $convert('.btn{display:inline-flex;padding:8px 12px}.label{margin:0 8px}.helper{display:none}@media(max-width:600px){.label{margin:0 2px}}', $link($helper . '<div class="label">Watch</div>'));
$assert(null === $row['padding'] && str_contains($row['css'], '{padding:8px 14px!important}') && str_contains($row['css'], '{padding:8px 20px!important}'), 'a responsive label margin is carried beside a hidden sibling', $row);

// A sibling that displays at some width shares the row: the spacing between
// the two is not the control's padding.
$icon = '<svg class="icon" width="20" height="20" viewBox="0 0 9 9"><path d="M0 0h9v9z"/></svg>';
foreach ( array(
    'a visible icon'                      => array( '', $icon ),
    'a visible icon and a hidden sibling' => array( '.helper{display:none}', $icon . $helper ),
    'a sibling hidden only on phones'     => array( '.helper{width:20px;height:20px}@media(max-width:600px){.helper{display:none}}', '<div class="helper"></div>' ),
    'a sibling shown over its hidden attribute' => array( '.helper{display:block;width:20px;height:20px}', '<div class="helper" hidden></div>' ),
) as $case => $source ) {
    $row = $convert('.btn{display:inline-flex;gap:8px;padding:8px 12px}.label{margin:0 8px}' . $source[0], $link($source[1] . '<div class="label">Watch</div>'));
    $assert($same($row['padding'], $box('8px', '12px', '8px', '12px')) && ! str_contains($row['css'], 'label-inset'), "{$case} does not turn the gap into padding", $row['padding']);
}

// Nothing to carry, or nothing that belongs to the link.
$row = $convert('.btn{padding:6px 12px}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('6px', '12px', '6px', '12px')), 'a label with no box leaves the padding alone', $row['padding']);
$row = $convert('.btn{padding:6px 12px}.btn div{margin:0 auto}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('6px', '12px', '6px', '12px')), 'auto margins add nothing', $row['padding']);
$row = $convert('.btn{padding:6px 12px;width:200px;box-sizing:content-box}.btn div{margin:0 8px}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('6px', '12px', '6px', '12px')), 'a fixed content-box width already contains the label margin', $row['padding']);
$row = $convert('.btn{padding:6px 12px;width:fit-content}.btn div{margin:0 8px}', $link('<div>Watch</div>'));
$assert($same($row['padding'], $box('6px', '20px', '6px', '20px')), 'a content-sized width still needs the label margin', $row['padding']);

// Form submit: the presentation graph reports the same sum.
$submit = static function (string $css, string $label = '<div>Send</div>'): array {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8" ?><body><form method="post"><input type="text" name="name"><button type="submit" class="btn">' . $label . '</button></form></body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $graph = (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array(), $css);
    $patches = array();
    foreach ( $graph['variants'] ?? array() as $variant ) {
        if ( 1 === $variant['index'] && 'control' === $variant['role'] ) $patches[$variant['condition']['query']] = $variant['style_patch'];
    }
    return array( 'styles' => array_column($graph['controls'], null, 'index')[1]['control']['styles'] ?? array(), 'patches' => $patches );
};
$row = $submit('.btn{padding:8px 12px}.btn div{margin:0 8px}');
$assert('8px 20px' === ($row['styles']['padding'] ?? null), 'a submit adds the label margin to its padding', $row);
$row = $submit('.btn{padding:.75rem}.btn span{margin:0 .5rem}', '<span>Send</span>');
$assert('.75rem 1.25rem' === ($row['styles']['padding'] ?? null), 'a submit adds an inline label margin', $row);
$row = $submit('.btn{padding:4px 8px}.btn div{margin:0 8px}@media(min-width:768px){.btn{padding:6px 12px}}');
$assert('4px 16px' === ($row['styles']['padding'] ?? null) && array( '6px 20px' ) === array_column($row['patches'], 'padding'), 'a responsive submit padding keeps the label margin', $row);
$row = $submit('.btn{padding:6px 12px}.btn div{margin:0 8px}@media(max-width:600px){.btn div{margin:0 2px}}');
$assert('6px 20px' === ($row['styles']['padding'] ?? null) && array( '6px 14px' ) === array_column($row['patches'], 'padding'), 'a responsive submit label margin becomes a padding variant', $row);
$row = $submit('.btn{padding:8px 12px}');
$assert('8px 12px' === ($row['styles']['padding'] ?? null), 'a submit label with no box leaves the padding alone', $row);
$row = $submit('.btn{padding:0 12px}.btn span{margin:initial;padding:unset}.btn div{padding:8px 0}', '<span><div>Send</div></span>');
$assert('8px 12px' === ($row['styles']['padding'] ?? null), 'a reset to initial or unset around the label adds nothing and keeps the inner padding', $row);

if ( 0 < $failures ) {
    fwrite(STDERR, "button label box inset FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "button label box inset passed: {$passes} assertions\n";
