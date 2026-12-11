<?php
declare(strict_types=1);

/**
 * A brand-plus-menu `<nav>` whose menu is a `<div>` of bare anchors keeps the
 * menu's flex gap on the front end.
 *
 * `.nav .links{display:flex;gap:30px}` on `<div class="links"><a>…</a></div>`
 * imports as a brand carrier group holding a core/navigation. Core renders the
 * items inside its own `ul.wp-block-navigation__container`, which author rules
 * on the source `div` never reach, so the gap must become the navigation
 * block's `style.spacing.blockGap`. A `<ul>` menu already got it; a row of
 * bare anchors did not, and the links ran together on the front end.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$page = static fn (string $menu): string => '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
    . 'body{margin:0;font-family:sans-serif}a{text-decoration:none;color:inherit}'
    . '.nav{position:fixed;top:40px;left:50%;transform:translateX(-50%);width:min(1180px,calc(100% - 32px));display:flex;align-items:center;justify-content:space-between;padding:10px 10px 10px 22px;background:#123}'
    . '.nav .logo{font-weight:600;font-size:19px;color:#fff}'
    . '.nav .links{display:flex;gap:30px}'
    . '.nav .links a{color:rgba(255,255,255,.9);font-size:14.5px;font-weight:500}'
    . '.pill{display:inline-flex;padding:12px 20px;background:#fff;color:#123}'
    . '@media(max-width:980px){.nav .links{display:none}}'
    . '</style></head><body>'
    . '<nav class="nav"><a class="logo" href="#">Brand</a>' . $menu . '<a class="pill" href="#book">Book</a></nav>'
    . '<header class="hero"><h1>Title</h1><p>Text</p></header>'
    . '<section id="one"><h2>One</h2><p>Body</p></section></body></html>';

$compile = static function (string $html): string {
    $result = ( new ArtifactCompiler() )->compile(array( 'generated_html' => $html ))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $markup = '';
    foreach ( array_merge($plan['template_parts'] ?? array(), $plan['pages'] ?? array()) as $entry ) {
        $markup .= (string) ($entry['canonical_block_markup'] ?? '');
    }

    return $markup;
};

$navigationAttrs = static function (string $markup): ?array {
    if ( ! preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $matches) ) {
        return null;
    }
    foreach ( $matches[1] as $json ) {
        $attrs = json_decode($json, true);
        if ( is_array($attrs) && in_array('links', preg_split('/\s+/', (string) ($attrs['className'] ?? '')) ?: array(), true) ) {
            return $attrs;
        }
    }

    return null;
};

$menus = array(
    'a div of bare anchors' => '<div class="links"><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a><a href="#four">Four</a></div>',
    'a list' => '<ul class="links"><li><a href="#one">One</a></li><li><a href="#two">Two</a></li><li><a href="#three">Three</a></li><li><a href="#four">Four</a></li></ul>',
);
foreach ( $menus as $label => $menu ) {
    $markup = $compile($page($menu));
    $assert(str_contains($markup, 'blocks-engine-brand-navigation-carrier'), $label . ': the brand-plus-menu nav imports as a brand carrier group', $markup);
    $attrs = $navigationAttrs($markup);
    $assert(null !== $attrs, $label . ': the menu imports as core/navigation', $markup);
    $assert(
        '30px' === ($attrs['style']['spacing']['blockGap'] ?? null),
        $label . ': the menu flex gap becomes the navigation block gap',
        (string) json_encode($attrs['style'] ?? null)
    );
}

if ( 0 < $failures ) {
    fwrite(STDERR, sprintf('%d failure(s), %d pass(es)' . PHP_EOL, $failures, $passes));
    exit(1);
}

echo 'navigation-brand-carrier-anchor-row-gap: ' . $passes . ' passed' . PHP_EOL;
