<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( $condition ) {
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? "\n" . $detail : '' ) . PHP_EOL);
};

$cssOf = static function (array $out): string {
    $css = '';
    foreach ( $out['assets'] ?? array() as $asset ) {
        if ( is_array($asset) && 'css' === ( $asset['kind'] ?? '' ) ) {
            $css .= (string) ( $asset['content'] ?? '' );
        }
    }
    return $css;
};

$out = ( new HtmlTransformer() )->transform(
    '<style>.wrap{width:302px}.sqs-block-button-element{display:flex;height:78px;padding:0 20.8px;box-sizing:border-box;align-items:center;justify-content:center;background:#fff;color:#111}</style>'
    . '<main><div class="wrap sqs-stretched"><a class="sqs-block-button-element sqs-button-element--primary" href="/order">Order Now</a></div></main>'
)->toArray();
$css = $cssOf($out);
$markup = (string) ( $out['serialized_blocks'] ?? '' );

$assert(str_contains($markup, 'wp:button') && str_contains($markup, 'Order Now'), 'stretched CTA becomes core/button', $markup);
$assert(
    ! preg_match('/wp-block-button__link\{[^}]*width:max-content/', $css)
        && ! preg_match('/wp-block-buttons\{[^}]*width:max-content/', $css),
    'definite ancestor width must not shrink the button with max-content',
    $css
);
$assert(
    str_contains($css, 'width:302px') && str_contains($css, 'padding:0 20.8px'),
    'stretched CTA keeps the ancestor box and source padding',
    $css
);

// A sized ancestor only fills controls that span its line. Inline-level
// buttons in inline-block list items keep their content width.
$out = ( new HtmlTransformer() )->transform(
    '<style>.circle{display:flex;flex-direction:column;width:320px}.amounts{padding:0;list-style:none}.amounts li{display:inline-block}.btn{display:inline-block;min-width:80px;padding:8px 24px;border:2px solid #484848;border-radius:40px;background:transparent}</style>'
    . '<main><div class="circle"><ul class="amounts"><li><button class="btn" type="button">50</button></li><li><button class="btn" type="button">100</button></li></ul></div></main>'
)->toArray();
$css = $cssOf($out);
$assert(! preg_match('/wp-block-buttons\{width:320px/', $css), 'inline-level buttons do not take a sized ancestor width', $css);

// A flex card ends the block-flow walk even when its class is a generated
// CSS-in-JS name, so a product card button keeps its card instead of taking
// the carousel track width beyond it.
$out = ( new HtmlTransformer() )->transform(
    '<style>.css-1k0woj{display:flex;flex-direction:column;align-items:center}.cta{margin-top:16px}.cta a{display:block;padding:10px 20px;background:#444;color:#fff}</style>'
    . '<main><div style="width:1059px;display:flex"><div style="flex:1 1 0%;width:33.3333%"><div class="css-1k0woj"><div class="cta"><a href="/cart?add=1">Add to Cart</a></div></div></div></div></main>'
)->toArray();
$css = $cssOf($out);
$assert(! preg_match('/wp-block-buttons\{width:1059px/', $css), 'a flex card button does not take the track width beyond its card', $css);

// A float is sized by its content, so the walk ends there too. The padded link
// fills that box with its outer width instead of adding padding to `width:100%`.
$out = ( new HtmlTransformer() )->transform(
    '<style>.section{width:900px}.tabs{list-style:none;margin:0;padding:0}.tabs li{float:left;max-width:100%}.tabs a{display:block;height:44px;line-height:44px;padding:0 22px;background:#263238;color:#fff}.more{display:flex;width:56px;height:44px}</style>'
    . '<main><div class="section"><ul class="tabs"><li><a href="/one">First tab</a></li><li><a href="/two">Second tab</a></li><li><div class="more"><svg width="24" height="24" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></svg></div></li></ul></div></main>'
)->toArray();
$css = $cssOf($out);
$assert(! preg_match('/wp-block-buttons\{width:900px/', $css), 'a button in a float does not take the width of the section around the float', $css);
$assert(1 === preg_match('/wp-block-button__link\{box-sizing:border-box;width:100%/', $css), 'a padded link fills its line with its outer box', $css);

// A width that a media query changes is not one width to fix on the button.
$out = ( new HtmlTransformer() )->transform(
    '<style>.strip{width:1100px}.btn{display:block;padding:10px 20px;background:#444;color:#fff}@media(min-width:1600px){.strip{width:1400px}}</style>'
    . '<main><div class="strip"><div class="item"><a class="btn" href="/soups">Soups</a></div></div></main>'
)->toArray();
$css = $cssOf($out);
$assert(str_contains((string) ( $out['serialized_blocks'] ?? '' ), 'wp:button') && ! preg_match('/wp-block-buttons\{[^}]*width:1100px/', $css), 'a button does not take one width of a responsive ancestor', $css);

if ( $failures > 0 ) {
    exit(1);
}
fwrite(STDOUT, "button definite ancestor width tests: passed\n");
