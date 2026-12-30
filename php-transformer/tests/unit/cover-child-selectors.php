<?php
declare(strict_types=1);

/**
 * A painted section becomes a cover, whose children sit inside boxes the
 * source never had. A rule for the section's own children follows them there
 * and leaves the cover's own parts alone.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$paint = '.hero{background:linear-gradient(#0008,#0008),url(https://example.com/a.jpg) center/cover;color:#fff;padding:60px}';
$inner = '.hero>:where(.wp-block-cover__inner-container)>';
$notOwnParts = ':not(:where(.wp-block-cover__image-background,.wp-block-cover__background,.wp-block-cover__inner-container))';
$copy = '<div><h2>Title</h2><p>Copy.</p></div><p>Second.</p>';
$row = '<div class="row"><div><p>One</p></div><div><p>Two</p></div></div>';

// Each case: author rule, panel content, what the author CSS must hold and what it must not.
$cases = array(
    'a child named by its tag' => array( '.hero > div{width:300px}', $copy, array( $inner . ':where(.blocks-engine-source-div-' ), array() ),
    'a child named by its class' => array( '.hero > .row{gap:20px}', $row, array( $inner . '.row{' ), array( 'blocks-engine-cover-layout)>.row' ) ),
    'every child' => array( '.hero > *{width:300px}', $copy, array( '.hero>*' . $notOwnParts . ',' . $inner . '*{' ), array() ),
    'a child named by its position' => array( '.hero > :first-child{width:300px}', $copy, array( '.hero>:first-child' . $notOwnParts . ',' . $inner . ':first-child{' ), array() ),
    'a child in a state' => array( '.hero > .row:hover{opacity:.5}', $row, array( $inner . '.row:hover{' ), array() ),
    'a line drawn on a child' => array( '.hero > .row::before{content:"";height:9px}', $row, array( $inner . '.row::before{' ), array() ),
    'a child outside a state' => array( '.hero > .row:not(:hover){opacity:.4}', $row, array( $inner . '.row:not(:hover){' ), array() ),
    'any child in a state' => array( '.hero > :hover{opacity:.4}', $row, array( $inner . ':hover{' ), array() ),
    'a child not named by a text that looks like a pseudo-element' => array( '.hero > :not([title="::before"]){opacity:.4}', $row, array( '.hero>:not([title="::before"])' . $notOwnParts . ',' . $inner . ':not([title="::before"]){' ), array() ),
    'a grandchild' => array( '.hero > .row > .one{width:200px}', '<div class="row"><p class="one">One</p><p>Two</p></div>', array( $inner . '.row>.one{' ), array() ),
    'a child of a painted panel in the panel' => array( '.hero > .panel > *{opacity:.4}', '<section class="hero panel"><p>One</p><p>Two</p></section><p>End</p>', array( $inner . '.panel>:where(.wp-block-cover__inner-container)>*{' ), array( $inner . '.panel>*{' ) ),
    'a child of a column panel' => array( '.hero{display:flex;flex-direction:column;gap:20px}.hero > *{width:300px}', $copy, array( $inner . ':where(.blocks-engine-cover-layout)>*{' ), array( $inner . '*{' ) ),
    'a flex row that is itself the child' => array( '.row{display:flex;gap:20px}.hero > *{width:300px}', $row, array( $inner . '*{' ), array( 'blocks-engine-cover-layout' ) ),
);
foreach ( $cases as $case => list( $rule, $content, $present, $absent ) ) {
    $result = ( new HtmlTransformer() )->transform('<style>' . $paint . $rule . '</style><main><section class="hero">' . $content . '</section></main>')->toArray();
    $css = preg_replace('/\s*>\s*/', '>', implode("\n", array_column($result['assets'] ?? array(), 'content')));
    foreach ( array( array( $present, true ), array( $absent, false ) ) as list( $selectors, $expected ) ) {
        foreach ( $selectors as $selector ) {
            if ( $expected !== str_contains($css, $selector) ) {
                ++$failures;
                fwrite(STDERR, 'FAIL: ' . $case . ': ' . ( $expected ? 'missing ' : 'unexpected ' ) . $selector . PHP_EOL . $css . PHP_EOL);
            }
        }
    }
}
if ( $failures > 0 ) {
    exit(1);
}

echo "cover child selectors: ok\n";
