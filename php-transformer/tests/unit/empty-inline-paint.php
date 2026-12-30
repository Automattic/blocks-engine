<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A dot or line drawn by an empty inline element is a spacer after import, so
// it must carry a class that the rule for the element's tag follows.
$failures = 0;
$rule = '{width:12px;height:12px;border-radius:50%;background:#d00}';
foreach ( array(
    'i in a flex row'        => array( 'i', '<div class="kicker"><i></i>Open now</div>', '.kicker{display:flex}' ),
    'b in a flex row'        => array( 'b', '<div class="kicker"><b></b>Open now</div>', '.kicker{display:flex}' ),
    'em above a heading'     => array( 'em', '<div class="kicker"><em></em><h2>Hours</h2></div>', 'em{display:block}' ),
    'i in a list of groups'  => array( 'i', '<ul class="kicker"><li><i></i>One</li><li><i></i><b>Two</b><p>Text</p></li></ul>', '.kicker li{display:flex}' ),
) as $label => list($tag, $html, $css) ) {
    $markup = (string) ( (new HtmlTransformer())->transform('<style>' . $css . '.kicker ' . $tag . $rule . '</style><main><h1>Tea</h1>' . $html . '</main>')->toArray()['serialized_blocks'] ?? '' );
    preg_match_all('/<div class="wp-block-spacer([^"]*)"/', $markup, $spacers);
    if ( substr_count($html, "<{$tag}></{$tag}>") !== count(preg_grep('/blocks-engine-subject-tag-' . $tag . '\b/', $spacers[1])) ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$label}: {$markup}\n");
    }
}
// In a list item or link of plain text it stays in the text, once.
foreach ( array(
    'i in a list item'    => array( 'i', '<ul class="kicker"><li><i></i>One</li></ul>', '<li><i></i>One</li>' ),
    'span in a list item' => array( 'span', '<ul class="kicker"><li><span></span>One</li></ul>', '</mark>One</li>' ),
    'i in a link'         => array( 'i', '<div class="kicker"><a href="/x/"><i></i>Go</a></div>', '<i></i>Go</a>' ),
) as $label => list($tag, $html, $expected) ) {
    $markup = (string) ( (new HtmlTransformer())->transform('<style>.kicker ' . $tag . $rule . '</style><main><h1>Tea</h1>' . $html . '</main>')->toArray()['serialized_blocks'] ?? '' );
    if ( ! str_contains($markup, $expected) ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$label}: {$markup}\n");
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "Empty inline paint passed.\n";
