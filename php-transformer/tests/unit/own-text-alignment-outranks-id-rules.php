<?php

declare(strict_types=1);

/** Text keeps its inline alignment when an author rule states another through an id. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$marked = static fn (string $css): bool => str_contains((new HtmlTransformer())->transform(
    '<html><head><style>' . $css . '</style></head><body><main><div id="c"><p style="text-align:right">Source line</p><p>Body copy</p></div></main></body></html>'
)->toArray()['serialized_blocks'], 'has-text-align-right blocks-engine-own-text-align');

foreach ( array(
    '#c p{text-align:justify}'                          => true,
    '@media (max-width:700px){#c p{text-align:center}}' => true,
    'p{text-align:center}'                              => false,
    '#c p{text-align:right}'                            => false,
) as $css => $expected ) {
    if ( $expected !== $marked($css) ) {
        fwrite(STDERR, 'FAIL: ' . $css . ' ' . ( $expected ? 'needs' : 'does not need' ) . " an outranking alignment.\n");
        exit(1);
    }
}

echo "Own text alignment outranks id rules passed.\n";
