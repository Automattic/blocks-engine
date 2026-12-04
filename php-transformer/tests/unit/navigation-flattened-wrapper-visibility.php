<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A header bar holds the brand, a link-run wrapper and a CTA. core/navigation
// flattens the wrapper's links into its own items, so the wrapper box is
// gone. Its breakpoint `display:none` must follow the links onto those items,
// with enough weight to beat Core's `.wp-block-navigation-item{display:flex}`;
// the brand and CTA beside them stay visible.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$result = ( new HtmlTransformer() )->transform(
    '<style>*{box-sizing:border-box;border:0 solid;margin:0;padding:0}.bar{display:flex;align-items:center;gap:20px}.links{display:flex;align-items:center;gap:24px}.links a{font-size:11px}'
    . '.cta{display:inline-flex;padding:0 24px;background:#c00;color:#fff}@media(max-width:800px){.links{display:none}}</style>'
    . '<nav class="site-nav" aria-label="Main navigation"><div class="bar"><a class="brand" href="#top">Brand</a>'
    . '<div class="links"><a href="#about">About</a><a href="#book">Book</a><a href="#blog">Blog</a></div>'
    . '<a class="cta" href="#book">Get the book</a></div></nav><main id="top"><h1>Hi</h1></main>'
)->toArray();
$blocks = (string) ( $result['serialized_blocks'] ?? '' );
$css = implode("\n", array_map(
    static fn (array $asset): string => (string) ( $asset['content'] ?? '' ),
    array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ( $asset['kind'] ?? '' ))
));

$links = array();
preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $blocks, $matches);
foreach ( $matches[1] as $json ) {
    $attrs = json_decode($json, true);
    $links[(string) ( $attrs['label'] ?? '' )] = explode(' ', (string) ( $attrs['className'] ?? '' ));
}
$carrierOf = static fn (string $label): array => array_values(array_filter(
    $links[$label] ?? array(),
    static fn (string $token): bool => str_starts_with($token, 'blocks-engine-semantic-')
));
$carriers = array();
foreach ( array( 'About', 'Book', 'Blog' ) as $label ) {
    $assert(isset($links[$label]), $label . ' is a navigation link');
    $assert(1 === count($carrierOf($label)), $label . ' carries the flattened wrapper carrier');
    $carriers[] = $carrierOf($label)[0];
}
$assert(1 === count(array_unique($carriers)), 'every flattened link carries the same wrapper carrier');
$assert(array() === $carrierOf('Brand') && array() === $carrierOf('Get the book'), 'the brand and CTA beside the wrapper are not hidden with it');

$hidden = '/@media\s*\(max-width:\s*800px\)\s*\{[^@]*\.wp-block-navigation-item\.' . preg_quote($carriers[0], '/') . '[^{,]*\{display:none\}/';
$assert(1 === preg_match($hidden, $css), 'the wrapper breakpoint display:none lands on the native items it was flattened into');

// The universal reset already reaches every native item. Restating it on
// the stronger carrier selector would override unrelated author item styles.
$assert(0 === preg_match('/[^{}]*\\.wp-block-navigation-item\\.' . preg_quote($carriers[0], '/') . '[^{}]*\\{[^{}]*box-sizing:/', $css), 'universal resets are not promoted onto the wrapper carrier');

// A mobile-only group inside the menu (#7867): hidden at the base, shown as
// a two-column grid with a margin inside the drawer breakpoint. Its box
// declarations cannot be repeated per item, but its visibility must still
// follow the flattened links, or they leak into the desktop menu.
$result = ( new HtmlTransformer() )->transform(
    '<style>.main-nav{display:flex;align-items:center;gap:4px}.main-nav a{color:#ccc;padding:10px 14px;font-size:12px;text-decoration:none}'
    . '.main-nav .nav-cta-mobile,.main-nav .nav-auth-mobile{display:none}'
    . '@media (max-width:1080px){.main-nav{flex-direction:column;align-items:stretch}.main-nav .nav-cta-mobile{display:flex;margin-top:24px}'
    . '.main-nav .nav-auth-mobile{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px}}</style>'
    . '<header><a class="brand" href="/">Brand</a><nav class="main-nav" aria-label="Main navigation">'
    . '<a href="#home">Home</a><a href="#services">Services</a><a href="#contact">Contact</a>'
    . '<a href="#contact" class="nav-cta-mobile">Request a quote</a>'
    . '<div class="nav-auth-mobile"><a href="/login/">Log in</a><a href="/register/">Register</a></div></nav></header><main id="home"><h1>Hi</h1></main>'
)->toArray();
$blocks = (string) ( $result['serialized_blocks'] ?? '' );
$css = implode("\n", array_map(
    static fn (array $asset): string => (string) ( $asset['content'] ?? '' ),
    array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ( $asset['kind'] ?? '' ))
));
$links = array();
preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $blocks, $matches);
foreach ( $matches[1] as $json ) {
    $attrs = json_decode($json, true);
    $links[(string) ( $attrs['label'] ?? '' )] = explode(' ', (string) ( $attrs['className'] ?? '' ));
}
$displayCarrier = static fn (string $label): array => array_values(array_filter(
    $links[$label] ?? array(),
    static fn (string $token): bool => str_starts_with($token, 'blocks-engine-navigation-wrapper-display-')
));
foreach ( array( 'Log in', 'Register' ) as $label ) {
    $assert(isset($links[$label]), $label . ' stays an editable navigation link');
    $assert(1 === count($displayCarrier($label)), $label . ' carries the mobile-only wrapper display carrier');
}
$marker = $displayCarrier('Log in')[0];
$assert($displayCarrier('Register') === array( $marker ), 'both mobile-only links share one wrapper display carrier');
foreach ( array( 'Home', 'Services', 'Contact', 'Request a quote' ) as $label ) {
    $assert(array() === $displayCarrier($label), $label . ' is not hidden with the mobile-only group');
}
$target = preg_quote('.wp-block-navigation-item.' . $marker, '/');
$base = strpos($css, '.wp-block-navigation-item.' . $marker . '{display:none}');
$assert(false !== $base && 1 === preg_match('/(?:^|\})\s*[^@{}]*' . $target . '\{display:none\}/', $css), 'the mobile-only links are hidden at desktop');
$assert(1 === preg_match('/@media\s*\(max-width:\s*1080px\)\s*\{[^@{}]*' . $target . '\{display:flex\}\}/', $css, $shown, PREG_OFFSET_CAPTURE) && $shown[0][1] > $base, 'the drawer breakpoint shows the mobile-only links again, after the base hide');
$assert(0 === preg_match('/' . $target . '[^{}]*\{[^{}]*(?:grid-template-columns|margin-top)/', $css), 'the wrapper box declarations are not repeated on each item');

echo "Navigation flattened wrapper visibility contract passed\n";
