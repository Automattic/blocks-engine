<?php
declare(strict_types=1);

/**
 * SVG icons in a `<summary>` (#9823) are the row's open/closed indicator when
 * their rendering follows the state. Core's icon slot paints them; core saves
 * the title as text only, so any other SVG there is reported.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( $condition ) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' === $detail ? '' : ' - ' . $detail ) . PHP_EOL);
};

const PLUS = '<svg viewBox="0 0 448 512"><path d="M416 208H272V64z"/></svg>';
const MINUS = '<svg viewBox="0 0 448 512"><path d="M416 208H32v64z"/></svg>';
const CHEVRON = '<svg class="mark" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg>';
const BASE = '.t{display:flex;list-style:none;color:#112233}svg{width:15px;height:15px}';
const SLOT = '>.wp-block-accordion-heading__toggle-icon{';
const HIDDEN = SLOT . 'display:none}';

$convert = static function (string $css, string $summary, string $open = ' open'): array {
    $row = static fn (string $name, string $state): string => '<details class="item"' . $state . '><summary class="t">' . str_replace('NAME', $name, $summary) . '</summary><div><p>Answer</p></div></details>';
    $result = ( new HtmlTransformer() )->transform('<style>' . BASE . $css . '</style><main><div class="faq">' . $row('One?', $open) . $row('Two?', '') . '</div></main>')->toArray();
    $styles = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) $styles .= "\n" . (string) ( $asset['content'] ?? '' );
    }
    preg_match_all('/toggle-title">(.*?)<\/span><span class="wp-block-accordion-heading__toggle-icon"/', (string) $result['serialized_blocks'], $titles);
    preg_match('/__toggle>\.wp-block-accordion-heading__toggle-icon\{([^}]*)\}/', $styles, $closed);
    // Artwork a theme also renders as an SVG is painted only in an empty slot.
    preg_match('/__toggle>\.wp-block-accordion-heading__toggle-icon:not\(:has\(>svg\)\)\{([^}]*)\}/', $styles, $artwork);
    preg_match('/__toggle\[aria-expanded="true"\]>\.wp-block-accordion-heading__toggle-icon(?::not\(:has\(>svg\)\))?\{([^}]*)\}/', $styles, $opened);

    return array(
        'blocks' => (string) $result['serialized_blocks'],
        'css' => $styles,
        'titles' => implode("\n", $titles[1]),
        'closed' => rawurldecode(($closed[1] ?? '') . ($artwork[1] ?? '')),
        'open' => rawurldecode($opened[1] ?? ''),
        'lost' => count(array_filter($result['fallbacks'] ?? array(), static fn (array $fallback): bool => str_contains(json_encode($fallback) ?: '', 'inline_svg'))),
        'valid' => 'pass' === ( $result['source_reports']['wp_block_validity']['status'] ?? null ),
    );
};

$pairCss = '.a{display:none}.item[open] .a{display:flex}.item[open] .b{display:none}';
$pair = '<span class="icon"><span class="a">' . MINUS . '</span><span class="b">' . PLUS . '</span></span>';

// One icon per state; which row is captured open does not matter.
foreach ( array( 'one open' => ' open', 'all closed' => '' ) as $name => $open ) {
    $r = $convert($pairCss, '<span class="head">NAME</span>' . $pair, $open);
    $assert(2 === substr_count($r['blocks'], '<!-- wp:accordion-heading '), $name . ': rows convert to core/accordion', $r['blocks']);
    $assert(str_contains($r['closed'], 'M416 208H272V64z') && ! str_contains($r['closed'], 'M416 208H32v64z'), $name . ': a closed row paints the closed icon', $r['closed']);
    $assert(str_contains($r['open'], 'M416 208H32v64z') && ! str_contains($r['open'], 'M416 208H272V64z'), $name . ': an open row paints the open icon', $r['open']);
    $assert(str_contains($r['closed'], 'width:15px;height:15px') && str_contains($r['closed'], 'font-size:0'), $name . ': the slot has the source size and hides the glyph', $r['closed']);
    $assert(! str_contains($r['titles'], 'class="icon"') && ! str_contains($r['titles'], 'class="a') && str_contains($r['titles'], 'One?'), $name . ': the title keeps its text and drops the icon spans', $r['titles']);
    $assert(! str_contains($r['css'], HIDDEN), $name . ': the painted slot is shown');
    $assert(0 === $r['lost'] && $r['valid'], $name . ': nothing is lost and the blocks are valid', $r['blocks']);
}
$assert(str_contains($convert($pairCss, 'NAME' . $pair)['blocks'], 'has-icon-right'), 'an icon after the text stays on the right');

// Icon before the text.
$r = $convert($pairCss, $pair . '<span class="head">NAME</span>');
$assert(str_contains($r['blocks'], '"iconPosition":"left"') && str_contains($r['closed'], 'M416 208H272V64z'), 'an icon before the text is painted on the left', $r['blocks']);

// Colour follows fill and currentColor.
$r = $convert($pairCss . '.icon svg{fill:currentColor}.item[open] .icon{color:#aa0000}', 'NAME' . $pair);
$assert(str_contains($r['closed'], '#112233') && str_contains($r['open'], '#aa0000'), 'currentColor resolves per state', $r['closed'] . "\n" . $r['open']);
$r = $convert($pairCss . '.icon svg{fill:#00aa55}', 'NAME' . $pair);
$assert(str_contains($r['closed'], '#00aa55'), 'an authored fill is painted', $r['closed']);

// One icon that a rule turns, on the SVG itself or on its wrapper.
foreach ( array( '.item[open] .mark', '.item[open] .turn' ) as $selector ) {
    $r = $convert($selector . '{transform:rotate(180deg)}', 'NAME<span class="turn">' . CHEVRON . '</span>');
    $assert(str_contains($r['closed'], 'm6 9 6 6 6-6') && str_contains($r['closed'], 'transform:none') && str_contains($r['open'], 'transform:rotate(180deg)'), $selector . ': a single icon turns when open', $r['closed'] . "\n" . $r['open']);
    $assert(! str_contains($r['titles'], 'turn') && 0 === $r['lost'], $selector . ': the icon wrapper leaves the title', $r['titles']);
}

// A class a producer recorded for the open state brings that state's paint.
$r = $convert('.mark{color:#345678;stroke:currentColor}.turned{color:#aa0000;stroke:currentColor;rotate:180deg}', 'NAME' . str_replace('class="mark"', 'class="mark" data-blocks-engine-capture-disclosure-open-class="turned"', CHEVRON), '');
$assert(str_contains($r['closed'], '#345678') && str_contains($r['open'], '#aa0000') && str_contains($r['open'], 'rotate:180deg'), 'a recorded open class repaints and turns the icon', $r['closed'] . "\n" . $r['open']);

// An icon only one state shows leaves the other state empty.
$r = $convert('.a{display:none}.item[open] .a{display:flex}', 'NAME<span class="a">' . MINUS . '</span>');
$assert('display:none' === $r['closed'] && str_contains($r['open'], 'M416 208H32v64z'), 'an icon shown only when open is painted only when open', $r['closed'] . "\n" . $r['open']);

// Content artwork beside the indicator: same in both states, no state rule.
$star = '<svg class="star" viewBox="0 0 24 24"><path d="M12 2l3 7z"/></svg>';
$r = $convert($pairCss, $star . 'NAME' . $pair);
$assert(0 === $r['lost'] && str_contains($r['titles'], '<img'), 'content artwork stays in the title', $r['titles']);
$assert(str_contains($r['closed'], 'M416 208H272V64z') && ! str_contains($r['closed'], 'M12 2l3 7z'), 'content artwork is not taken for the indicator', $r['closed']);
$r = $convert('', $star . 'NAME' . str_replace('star', 'heart', $star));
$assert(0 === $r['lost'] && str_contains($r['titles'], '<img') && str_contains($r['closed'], 'M12 2l3 7z'), 'of two unchanging SVGs the one after the label is the indicator', $r['titles'] . "\n" . $r['closed']);

// Core's `+` is hidden only for a painted indicator or a row that had none.
$r = $convert($pairCss . '.icon svg{width:50%;height:auto}', 'NAME' . $pair);
$assert(! str_contains($r['css'], HIDDEN) && ! str_contains($r['closed'], 'font-size:0') && 0 < $r['lost'], 'an indicator that cannot be painted is reported and keeps core\'s `+`', $r['css']);
$assert(str_contains($convert('', 'NAME')['css'], HIDDEN), 'a summary without any indicator still hides core\'s `+`');

// SVG content goes through the sanitizer.
$r = $convert($pairCss, 'NAME' . str_replace('<path', '<script>alert(1)</script><path onclick="alert(2)"', $pair));
$assert(! str_contains(rawurldecode($r['css']) . $r['blocks'], 'alert('), 'scripts and handlers never reach the output');

if ( 0 < $failures ) {
    fwrite(STDERR, "Accordion SVG indicator: {$failures} failure(s)" . PHP_EOL);
    exit(1);
}
echo 'Accordion SVG indicator contract passed.' . PHP_EOL;
