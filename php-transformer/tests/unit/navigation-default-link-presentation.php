<?php
/** Menu links no source rule styles keep the browser's underline and link colour. */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}" . ( '' === $detail ? '' : "\n  {$detail}" ) . "\n");
    }
};

/** @return array{0: string, 1: string} The serialized blocks and the stylesheets in load order. */
$compile = static function (string $css, string $links): array {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><title>One</title><style>.site-header{display:flex;padding:20px}.site-header nav a{margin-right:16px}' . $css
                . '</style></head><body><header class="site-header"><nav>' . $links . '</nav></header><main><h1>One</h1><p>Text.</p></main></body></html>',
        ),
    ))->toArray();
    $stylesheet = '';
    foreach ( $result['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) {
            $stylesheet .= $asset['content'] . "\n";
        }
    }

    return array( (string) ( $result['serialized_blocks'] ?? '' ), $stylesheet );
};

$flat = '<a href="/">Home</a><a href="/about/">About</a><a href="/one/">One</a>';
$underline = 'text-decoration-line:underline';
$color = 'color:LinkText';
// `defaults` are the browser values restored, in order; `then` is what the same
// links' rules state behind them; `absent` appears in no restored rule.
$cases = array(
    'the issue page' => array( 'css' => '', 'defaults' => array( $underline, $color ) ),
    'an authored text-decoration:none' => array( 'css' => 'a{text-decoration:none}', 'defaults' => array() ),
    'a reset stated on :link' => array( 'css' => 'a:link{text-decoration:none;color:teal}', 'defaults' => array() ),
    'a full reset' => array( 'css' => 'a{color:inherit;text-decoration:inherit}', 'defaults' => array() ),
    'an authored colour with no decoration' => array( 'css' => 'nav a{color:#4c664f}', 'defaults' => array( $underline ) ),
    'color:inherit' => array( 'css' => 'a{color:inherit}', 'defaults' => array( $underline ) ),
    'an authored underline' => array( 'css' => 'a{text-decoration:underline}', 'defaults' => array( $color ) ),
    ':hover{text-decoration:none}' => array( 'css' => 'a:hover{text-decoration:none}', 'defaults' => array( $underline, $color ), 'then' => array( ':hover{text-decoration:none}' ) ),
    'a hover colour' => array( 'css' => 'a:hover{color:red}', 'defaults' => array( $underline, $color ), 'then' => array( ':hover{color:red}' ) ),
    'a breakpoint reset' => array( 'css' => '@media(min-width:600px){a{text-decoration:none;color:green}}', 'defaults' => array( $underline, $color ), 'then' => array( '{text-decoration:none}', '{color:green}' ) ),
    'a submenu whose own links are reset' => array(
        'css' => 'ul ul a{text-decoration:none}',
        'links' => '<ul><li><a href="/">Home</a></li><li><a href="/about/">About</a><ul><li><a href="/team/">Team</a></li></ul></li></ul>',
        'defaults' => array( $underline, $color ),
        'unmarked' => 'Team',
    ),
);
foreach ( $cases as $name => $case ) {
    [ $blocks, $css ] = $compile($case['css'], $case['links'] ?? $flat);
    preg_match_all('/<!-- wp:navigation-(?:link|submenu) (\{.*?\}) \/?-->/', $blocks, $items);
    $assert(3 === count($items[1]), "[{$name}] the menu imports its three links", $blocks);
    $markers = array();
    foreach ( $items[1] as $json ) {
        $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $marked = 1 === preg_match('/blocks-engine-link-default-[a-f0-9]+/', (string) ( $attrs['className'] ?? '' ), $marker);
        $expected = array() !== $case['defaults'] && ( $case['unmarked'] ?? '' ) !== $attrs['label'];
        $assert($expected === $marked, "[{$name}] {$attrs['label']} " . ( $expected ? 'shows' : 'does not show' ) . ' a browser default', $json);
        if ( $marked ) {
            $markers[ $marker[0] ] = true;
        }
    }
    $assert(count($markers) === ( array() === $case['defaults'] ? 0 : 1 ), "[{$name}] equal links share one rule set", $blocks);
    $rules = implode("\n", preg_grep('/blocks-engine-link-default-/', explode("\n", $css)) ?: array());
    foreach ( array( $underline, $color ) as $default ) {
        $assert(in_array($default, $case['defaults'], true) === str_contains($rules, '{' . $default . '}'), "[{$name}] {$default}", $rules);
    }
    if ( array() === $case['defaults'] ) {
        $assert('' === $rules, "[{$name}] adds no support CSS", $rules);
        continue;
    }
    // Lowest weight that still answers Core's resets, ahead of every author rule.
    $assert(strrpos($css, end($case['defaults'])) < strpos($css, '.site-header{'), "[{$name}] the defaults load before the author stylesheet", $css);
    if ( in_array($underline, $case['defaults'], true) ) {
        $assert(1 === preg_match('/^a\.wp-block-navigation-item__content:where\([^{}]*\{' . $underline . '\}/m', $rules), "[{$name}] the underline weighs no more than Core's own reset", $rules);
    }
    foreach ( $case['then'] ?? array() as $authored ) {
        $assert(strpos($rules, $authored) > strpos($rules, '{' . ( str_contains($authored, 'color') ? $color : $underline ) . '}'), "[{$name}] {$authored} follows the default it replaces", $rules);
    }
}

// The current page's link rests like its siblings, so every route has one header.
$menus = array();
foreach ( array( '/', '/about/' ) as $route ) {
    [ $blocks ] = $compile('.active{color:red;text-decoration:none}', str_replace('href="' . $route . '"', 'class="active" aria-current="page" href="' . $route . '"', $flat));
    preg_match_all('/blocks-engine-link-default-[a-f0-9]+/', $blocks, $markers);
    $menus[] = $markers[0];
}
$assert(3 === count($menus[0]) && $menus[0] === $menus[1], 'the restored presentation does not depend on the current route', (string) json_encode($menus));

if ( 0 !== $failures ) {
    fwrite(STDERR, "navigation-default-link-presentation: {$failures} assertions failed\n");
    exit(1);
}
echo "navigation-default-link-presentation: passed\n";
