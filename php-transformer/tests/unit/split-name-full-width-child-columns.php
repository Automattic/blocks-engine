<?php
declare(strict_types=1);

/**
 * Regression coverage: a split-layout class name must not turn a stacked
 * section into core/columns when a child declares `width:100%`.
 *
 * Site builders name a whole "text and media" section `text-media-container`
 * even when it stacks a full-width heading wrapper above a row of cards. The
 * container is in normal flow and the heading wrapper fills the line, so the
 * source shows the heading above the cards. core/columns put the heading and
 * the card row side by side and squeezed the cards. The name still implies
 * columns when no child fills the line. In a flex row a width:100% child
 * shrinks to share the row, so it must not change how the row converts.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;

$serialize = static function (string $html, string $css): string {
    $result = ( new HtmlTransformer() )->transform($html, array( 'static_css' => $css ))->toArray();

    return (string) ($result['serialized_blocks'] ?? '');
};
$isColumns = static fn (string $html, string $css): bool => str_contains($serialize($html, $css), '<!-- wp:columns');
$blockNames = static function (string $html, string $css) use ($serialize): string {
    preg_match_all('/<!-- wp:([a-z0-9\/-]+)/', $serialize($html, $css), $names);

    return implode(',', $names[1]);
};

$card = '<div class="card"><img src="https://example.com/a.jpg" alt=""><p>Card</p></div>';
$section = '<div class="text-media-container"><div class="heading-wrap"><h2>Heading</h2></div><div class="cards">' . $card . $card . $card . '</div></div>';
$cardsCss = '.cards{display:flex;gap:2.5rem}';
$panes = '<div class="text-media-item" style="display:flex"><div class="pane-a"><h3>One</h3><p>First</p></div><div class="pane-b"><h3>Two</h3><p>Second</p></div></div>';

$cases = array(
    'full-width heading wrapper by class rule stacks' => array( $section, $cardsCss . '.heading-wrap{width:100%}', false ),
    'full-width heading wrapper by media rule stacks' => array( $section, $cardsCss . '@media (min-width:768px){.heading-wrap{width:100%}}', false ),
    'no full-width child keeps the name-implied columns' => array( $section, $cardsCss, true ),
);

foreach ( $cases as $label => [ $html, $css, $expected ] ) {
    $actual = $isColumns($html, $css);
    if ( $expected === $actual ) {
        ++$passes;
        continue;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $label . ' - expected ' . ($expected ? 'core/columns' : 'no core/columns') . PHP_EOL);
}

// A flex row converts the same whether or not a pane is width:100%: the
// full-width rule only applies outside a flex row.
$classFlexRow = str_replace(' style="display:flex"', '', $panes);
foreach ( array(
    'inline flex row' => array( $panes, '.pane-a{width:50%}' ),
    'class flex row' => array( $classFlexRow, '.text-media-item{display:flex;gap:1.5rem}.pane-a{width:50%}' ),
) as $label => [ $html, $css ] ) {
    if ( $blockNames($html, $css) === $blockNames($html, $css . '.pane-b{width:100%;flex-grow:1}') ) {
        ++$passes;
        continue;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $label . ' with a full-width pane converts differently' . PHP_EOL);
}

if ( 0 < $failures ) {
    fwrite(STDERR, "Split name full-width child columns contract failed ({$failures} failing, {$passes} passing)\n");
    exit(1);
}

fwrite(STDOUT, "Split name full-width child columns contract passed: {$passes} assertions\n");
