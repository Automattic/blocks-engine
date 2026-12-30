<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * A block link with side margins fills its parent minus those margins, and its
 * label stays where the link's inner flex row packed it.
 *
 * core/buttons carried the margins next to `width:100%`, so the link was wider
 * than the source by both margins. The inner row is folded into the link, and
 * its packing was lost, so the label moved to the link's leading edge.
 */

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( $condition ) {
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . "\n" . $detail . PHP_EOL);
};
$css = static function (string $rules) use ($assert): string {
    $out = ( new HtmlTransformer() )->transform(
        '<style>.panel{padding:20px}'
        . '.link{display:block;box-sizing:border-box;padding:10px;background:#246;color:#fff;text-decoration:none}' . $rules . '</style>'
        . '<main><div class="panel"><a class="link" href="/prices"><div class="box"><span class="label">Prices</span></div></a></div></main>'
    )->toArray();
    $assert(str_contains((string) ( $out['serialized_blocks'] ?? '' ), '<!-- wp:button '), 'The link becomes core/button.', (string) ( $out['serialized_blocks'] ?? '' ));
    $css = '';
    foreach ( $out['assets'] ?? array() as $asset ) {
        $css .= 'css' === ( $asset['kind'] ?? '' ) ? (string) ( $asset['content'] ?? '' ) : '';
    }

    return $css;
};
$fillsByWidth = static fn (string $css): bool => 1 === preg_match('/\.wp-block-buttons\{[^}]*(?<![-\w])width:100%/', $css);
$packs = static fn (string $css, string $side): bool => 1 === preg_match('/button-label-align-[^{}]*\{text-align:' . $side . '!important\}/', $css);
$row = '.box{display:flex;justify-content:center}';

foreach ( array( 'margin:4px', 'margin:0 4px', 'margin-left:4px', 'margin-inline:4px' ) as $margin ) {
    $out = $css($row . '.link{' . $margin . '}');
    $assert(! $fillsByWidth($out), 'A link with ' . $margin . ' leaves its margins out of the width it fills.', $out);
}
$out = $css($row . '@media(min-width:800px){.link{margin:0 4px}}');
$assert(! $fillsByWidth($out), 'A side margin set at one breakpoint counts.', $out);

foreach ( array( '', '.link{margin:4px 0}', '.link{margin:0 auto}' ) as $rules ) {
    $out = $css($row . $rules);
    $assert($fillsByWidth($out), 'A link without side margins still fills its line. ' . $rules, $out);
}

$assert($packs($css($row), 'center'), 'The label keeps the row\'s centre packing.', $css($row));
$assert($packs($css('.box{display:flex;justify-content:flex-end}'), 'end'), 'The label keeps the row\'s end packing.');

// Negatives: the packing has no free space, or does not act on the inline axis.
foreach ( array(
    '.box{display:flex}',
    '.box{display:flex;flex-direction:column;justify-content:center}',
    $row . '.label{flex:1}',
    $row . '.link{display:flex}',
) as $rules ) {
    $assert(! $packs($css($rules), 'center'), 'The label is not centred for ' . $rules, $css($rules));
}

if ( $failures > 0 ) {
    exit(1);
}
fwrite(STDOUT, "button-link-side-margins: ok\n");
