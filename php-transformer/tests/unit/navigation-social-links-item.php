<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

// A header menu whose list ends with an item holding the site's social icons
// (several icon-only links in wrapper divs) and a call-to-action link. The
// social item is not one link, but it must not stop the other items from
// becoming one menu: core/navigation keeps core/social-links as an item.
// Core renders that row as a list item too, so the button-styled item after
// it must keep its authored button paint at its real list position.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$icon = '<svg width="20" height="20" viewBox="0 0 20 20"><path d="M2 2h16v16H2z"/></svg>';
$html = '<!doctype html><html><head><style>'
    . '.nav{display:flex;list-style:none;margin:0;padding:0;gap:16px}.nav-link{color:#222;text-decoration:none;padding:8px}'
    . '.btn{display:inline-block;background:#c33;color:#fff;padding:8px 16px;border-radius:4px;text-decoration:none}'
    . '</style></head><body><header><nav aria-label="Main navigation"><a href="/index.html"><h3>Brand A</h3></a>'
    . '<ul class="nav nav-pills">'
    . '<li class="nav-item"><a href="/index.html#one" class="nav-link">Lorem</a></li>'
    . '<li class="nav-item"><a href="/index.html#two" class="nav-link">Ipsum</a></li>'
    . '<li class="nav-item"><a href="/index.html#three" class="nav-link">Dolor</a></li>'
    . '<li class="nav-item"><div class="nav-link"><div class="d-flex align-items-center">'
    . '<a href="https://www.instagram.com/example/" target="_blank">' . $icon . '</a>'
    . '<a href="https://www.facebook.com/example" target="_blank">' . $icon . '</a>'
    . '<a href="https://www.linkedin.com/in/example/" target="_blank">' . $icon . '</a>'
    . '</div></div></li>'
    . '<li class="ms-4"><a href="/index.html#four" class="btn btn-primary">Contact</a></li>'
    . '</ul></nav></header><main><section id="one"><h2>One</h2><p>Lorem ipsum.</p></section>'
    . '<section id="two"><h2>Two</h2></section><section id="three"><h2>Three</h2></section><section id="four"><h2>Four</h2></section></main>'
    . '</body></html>';

$result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( array( 'path' => 'index.html', 'content' => $html ) ) ));
$plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
$header = '';
foreach ( $plan['template_parts'] ?? array() as $part ) {
    if ( 'header' === ( $part['area'] ?? '' ) ) {
        $header = (string) ( $part['canonical_block_markup'] ?? '' );
    }
}
$assert('' !== $header, 'expected a header template part');
$assert(1 === substr_count($header, '<!-- wp:navigation '), 'the menu list must become one core/navigation');
$assert(! str_contains($header, '<!-- wp:button') && ! str_contains($header, 'Lorem</p>'), 'menu links must not fall back to buttons or paragraphs');
$assert(1 === preg_match('/<!-- wp:navigation (\{.*?\}) \/-->/', $header, $match), 'the navigation must reference a saved menu');
$ref = (string) ( json_decode($match[1], true)['ref'] ?? '' );

$menu = null;
foreach ( $plan['menus'] ?? array() as $candidate ) {
    if ( '{{wordpress-site-plan:navigation:' . $candidate['token'] . '}}' === $ref ) {
        $menu = $candidate;
    }
}
$assert(null !== $menu, 'the navigation reference must resolve to a planned menu');

$items = ( new Runtime() )->parseBlocks((string) $menu['block_markup']);
$names = array_map(static fn (array $block): string => (string) ( $block['blockName'] ?? '' ), $items);
$assert(
    array( 'core/navigation-link', 'core/navigation-link', 'core/navigation-link', 'core/social-links', 'core/navigation-link' ) === $names,
    'menu items must keep source order with the social row as core/social-links: ' . implode(', ', $names)
);
foreach ( array( 0 => array( 'Lorem', '/#one' ), 1 => array( 'Ipsum', '/#two' ), 2 => array( 'Dolor', '/#three' ), 4 => array( 'Contact', '/#four' ) ) as $index => [ $label, $url ] ) {
    $assert($label === ( $items[$index]['attrs']['label'] ?? null ), 'missing menu label ' . $label);
    $assert($url === ( $items[$index]['attrs']['url'] ?? null ), 'menu link ' . $label . ' must keep its in-page anchor');
}
$services = array_map(static fn (array $block): string => (string) ( $block['attrs']['service'] ?? '' ), $items[3]['innerBlocks'] ?? array());
$assert(array( 'instagram', 'facebook', 'linkedin' ) === $services, 'social row must keep its three services');

// The call-to-action is the fifth list item core renders (three links, the
// social row, then the CTA). Its authored button paint must address that
// position, not the fourth item, which is the social row.
$css = '';
foreach ( $result->toArray()['assets'] ?? array() as $asset ) {
    $css .= (string) ( $asset['content'] ?? '' );
}
preg_match_all('/([^{}]*)\{[^{}]*background:#c33[^{}]*\}/', $css, $paint);
$assert(array() !== $paint[1], 'the button-styled item must keep its authored button paint');
foreach ( $paint[1] as $selector ) {
    $assert(str_contains($selector, '.wp-block-navigation-item:nth-child(5)') && ! str_contains($selector, ':nth-child(4)'), 'button paint must address the fifth menu item: ' . trim($selector));
}
