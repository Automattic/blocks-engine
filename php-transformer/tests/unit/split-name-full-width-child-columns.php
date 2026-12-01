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
 * columns when no child fills the line.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;

$isColumns = static function (string $html, string $css): bool {
    $result = ( new HtmlTransformer() )->transform($html, array( 'static_css' => $css ))->toArray();

    return str_contains((string) ($result['serialized_blocks'] ?? ''), '<!-- wp:columns');
};

$card = '<div class="card"><img src="https://example.com/a.jpg" alt=""><p>Card</p></div>';
$section = '<div class="text-media-container"><div class="heading-wrap"><h2>Heading</h2></div><div class="cards">' . $card . $card . $card . '</div></div>';
$cardsCss = '.cards{display:flex;gap:2.5rem}';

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

if ( 0 < $failures ) {
    fwrite(STDERR, "Split name full-width child columns contract failed ({$failures} failing, {$passes} passing)\n");
    exit(1);
}

fwrite(STDOUT, "Split name full-width child columns contract passed: {$passes} assertions\n");
