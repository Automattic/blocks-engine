<?php

declare(strict_types=1);

/**
 * A span's inline type equal to its parent's resting type still matters when
 * a media rule changes the parent: the inline value does not change with it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$parent = 'style="font-size:24px"';
$media  = static fn (string $value): string => '@media (min-width:320px) and (max-width:1900px){.host p{font-size:' . $value . '}}';
foreach ( array(
    'media rule beats the parent'       => array( $media('18px!important'), $parent, true ),
    'parent size from a rule'           => array( '.host p{font-size:24px}' . $media('18px'), '', true ),
    'parent inline size beats the rule' => array( $media('18px'), $parent, false ),
    'media rule states the same size'   => array( $media('24px!important'), $parent, false ),
    'print rule only'                   => array( '@media print{.host p{font-size:18px!important}}', $parent, false ),
    'no media rule'                     => array( '', $parent, false ),
) as $case => [$css, $style, $kept] ) {
    $html   = '<html><head><style>.t{margin:0}' . $css . '</style></head><body><main><div class="host"><p class="t" ' . $style . '><span class="t" style="font-size:24px">Workshop</span></p></div></main></body></html>';
    $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    if ( $kept !== (1 === preg_match('/<(?:mark|span)[^>]*font-size:24px[^>]*>Workshop/', $markup)) ) {
        fwrite(STDERR, "FAIL: {$case}\n{$markup}\n");
        exit(1);
    }
}

echo "Inline type under a media-changed parent passed.\n";
