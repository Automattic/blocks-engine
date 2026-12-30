<?php
declare(strict_types=1);

/**
 * A native button beside inline text or another button stays on that line,
 * whatever block container holds them, and stays an editable core/button
 * (#10251, #10398).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$markup = static fn (string $body): string => (string) ( ( new HtmlTransformer() )->transform(
    '<style>dd{margin:0}.act{padding:2px 8px;margin-left:6px;border:1px solid}.row{display:flex}.stack .act{display:block}</style><main><h2>Title</h2>' . $body . '</main>',
    array( 'static_site' => true )
)->toArray()['serialized_blocks'] ?? '' );
$assert = static function (bool $condition, string $message, string $detail) use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' - ' . $detail . PHP_EOL);
};

$button = '<button type="button" class="act">Go</button>';
$inline = '/<div class="wp-block-button [^"]*\bblocks-engine-layout-child-button-display-inline-block\b/';
$spaced = '~</p><!-- /wp:paragraph --> <!-- wp:buttons \{"className":"blocks-engine-layout-neutral-buttons\b~';

foreach ( array(
    'dd'               => '<dl><dt>Label</dt><dd><span>Value</span> ' . $button . '</dd></dl>',
    'div'              => '<div><span>Value</span> ' . $button . '</div>',
    'li'               => '<ul><li>Value ' . $button . '</li><li>Other</li></ul>',
    'loose text'       => '<div>Value ' . $button . '</div>',
    'mixed text run'   => '<div>Value <b>one</b> ' . $button . '</div>',
) as $case => $html ) {
    $result = $markup($html);
    $assert(1 === preg_match($inline, $result) && str_contains($result, '<!-- wp:button '), $case . ': the button shares the text line', $result);
    $assert(1 === preg_match($spaced, $result), $case . ': the source space stays between text and button', $result);
}

$tail = $markup('<div>Before ' . $button . ' after</div>');
$assert(1 === preg_match($spaced, $tail) && str_contains($tail, '<!-- /wp:buttons --> <!-- wp:paragraph'), 'text on both sides keeps both spaces', $tail);
$tight = $markup('<div>Value' . $button . '</div>');
$assert(1 === preg_match($inline, $tight) && 1 !== preg_match($spaced, $tight), 'text that touches the button gains no space', $tight);

foreach ( array( 'touching' => '', 'spaced' => ' ' ) as $case => $space ) {
    $pair = $markup('<div>' . $button . $space . $button . '</div>');
    $assert(2 === preg_match_all($inline, $pair) && 2 === substr_count($pair, '<!-- wp:button '), $case . ' buttons share one line', $pair);
}

foreach ( array(
    'authored block buttons' => '<div class="stack">' . $button . ' ' . $button . '</div>',
    'authored block button' => '<div class="stack"><span>Value</span> ' . $button . '</div>',
    'block sibling'         => '<div><p>Value</p> ' . $button . '</div>',
    'line break'            => '<div>Value<br>' . $button . '</div>',
    'flex row'              => '<div class="row"><span>Value</span> ' . $button . '</div>',
) as $case => $html ) {
    $result = $markup($html);
    $assert(1 !== preg_match($inline, $result) && 1 !== preg_match($spaced, $result), $case . ': the container keeps its own layout', $result);
}

// Equal buttons in one document can stand on a text line or on their own. Each
// keeps its margin on the box that takes part in its layout.
$own = '<div><p>Value</p> ' . $button . '</div>';
$controls = static function (string $html) use ($markup): array {
    preg_match_all('/class="wp-block-buttons[^"]*\b(blocks-engine-control-[a-f0-9]+-\d+)/', $markup($html), $matches);
    return $matches[1];
};
$pair = $controls('<div>Value ' . $button . '</div>' . $own);
$assert(2 === count($pair) && $pair[0] !== $pair[1] && $pair[1] === ($controls($own)[0] ?? ''), 'a block button beside an inline twin keeps its own identity', implode(' ', $pair));

if ( $failures ) {
    fwrite(STDERR, $failures . " inline-text-button-line test(s) failed\n");
    exit(1);
}

echo 'Inline-text-button-line tests: ' . $passes . " passed\n";
