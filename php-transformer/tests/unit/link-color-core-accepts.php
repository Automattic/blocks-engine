<?php
declare(strict_types=1);

/**
 * Core prints a block's link colour through safecss_filter_attr(), which drops
 * rgb(), hsl() and the other colour functions. A link colour is stored as hex,
 * so it reaches the page; one without a hex equal stays with the author rule.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$link = static function (string $color, string $extra = ''): array {
    $css = 'body{color:#111}.app{--channels:0,71,255;--whole:rgb(0,71,255)}.title{color:' . $color . ';display:block}' . $extra;
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><div class="app"><h1>News</h1><header><a class="title" href="/post">Latest post</a></header><p>Body.</p></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $stylesheet = '';
    foreach ( ($result['assets'] ?? array()) as $asset ) {
        if ( str_ends_with((string) ($asset['path'] ?? ''), '.css') ) $stylesheet .= (string) ($asset['content'] ?? '');
    }
    preg_match('/"elements":\{"link":\{"color":\{"text":"([^"]*)"/', (string) ($result['serialized_blocks'] ?? ''), $match);
    return array( $match[1] ?? '', 1 === preg_match('/\.title[^{}]*\{[^}]*color:/', $stylesheet) );
};

$failures = array();
foreach ( array(
    'rgb(var(--channels))' => '#0047ff',
    'var(--whole)' => '#0047ff',
    'rgb(0, 71, 255)' => '#0047ff',
    'rgba(0, 71, 255, .5)' => '#0047ff80',
    'hsl(20 50% 40%)' => '#995533',
    '#0047ff' => '#0047ff',
) as $color => $expected ) {
    [ $owned ] = $link($color);
    if ( $expected !== $owned ) $failures[] = "{$color}: expected the link colour {$expected}, got '{$owned}'";
}
// Colours that change with the visitor's scheme have no single hex.
[ $owned, $authored ] = $link('rgb(var(--channels))', '@media (prefers-color-scheme:dark){.app{--channels:200,210,255}}');
if ( '' !== $owned || ! $authored ) $failures[] = "a scheme-dependent colour stays with the author rule, got '{$owned}'";

if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "Link colour core accepts test passed.\n";
