<?php

declare(strict_types=1);

/** A hamburger that no width shows does not collapse the menu beside it. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$overlay = static function (string $phone): string {
    $blocks = (new HtmlTransformer())->transform(
        '<html><head><style>#menu{--burger:none}@media (max-width:1000px){#menu{--burger:' . $phone . '}}.burger{display:var(--own,var(--burger,grid))}.label{display:none}</style></head><body><main><section>'
        . '<div id="menu"><div><nav aria-label="Site"><ul><li><a href="#a">Challenge</a></li><li><a href="#b">Research</a></li><li><a href="#c">Design</a></li></ul></nav></div>'
        . '<div class="burger"><nav aria-label="Site"><button type="button" class="hamburger-open-button" aria-label="Menu" aria-expanded="false" aria-haspopup="dialog"><span class="label">Menu</span>'
        . '<span aria-hidden="true"><svg viewBox="0 0 40 30" height="30" width="40"><path d="M0 0h40v3H0z"/></svg></span></button></nav></div></div></section></main></body></html>'
    )->toArray()['serialized_blocks'];

    return 1 === preg_match('/"overlayMenu":"(\w+)"/', $blocks, $match) ? $match[1] : 'none';
};

foreach ( array( 'none' => 'never', 'grid' => 'mobile' ) as $phone => $expected ) {
    $actual = $overlay($phone);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "FAIL: with a phone hamburger display of {$phone}, overlayMenu is {$actual}, not {$expected}.\n");
        exit(1);
    }
}

echo "Hidden hamburger keeps menu inline passed.\n";
