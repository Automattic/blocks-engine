<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The capture says which device shows each menu. When no device shows both,
// the phone's drawer is not what the desktop row collapses into: a narrow
// desktop window keeps the row, as the source does.
$menus = static function (string $row, string $drawer): array {
    $links = '<li><a href="/">Home</a></li><li><a href="/story/">Story</a></li><li><a href="/blog/">Blog</a></li>';
    $plan = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><title>t</title><style>ul{list-style:none;margin:0;padding:0}.row{display:flex}.mobile-menu{visibility:hidden;position:fixed;inset:0}</style>'
            . '<div ' . $row . '><nav class="desk" aria-label="Site"><ul class="row">' . $links . '</ul></nav></div>'
            . '<header><a href="/">Owner</a><div ' . $drawer . '><button aria-label="Open navigation menu" aria-haspopup="dialog">Menu</button></div>'
            . '<div class="mobile-menu" role="dialog" ' . $drawer . '><nav aria-label="Site"><ul class="stack">' . $links . '</ul></nav></div></header><main><h1>Hello</h1></main>' ),
    ))->toArray();
    preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', (string) json_encode($plan['serialized_blocks'] ?? '', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $found);
    $modes = array();
    foreach ( $found[1] as $attributes ) {
        $attributes = json_decode(stripslashes($attributes), true);
        $modes[] = strtok((string) ( $attributes['className'] ?? '' ), ' ') . ':' . ( $attributes['overlayMenu'] ?? 'mobile' );
    }
    return $modes;
};

$hidden = 'data-blocks-engine-capture-device-hide="mobile"';
$only = 'data-blocks-engine-capture-device-only="mobile"';
foreach ( array(
    'one menu per device' => array( $hidden, $only, 'desk:never' ),
    'a drawer the desktop has too' => array( '', '', 'desk:mobile' ),
) as $case => [ $row, $drawer, $expected ] ) {
    $actual = $menus($row, $drawer);
    if ( ! in_array($expected, $actual, true) ) {
        fwrite(STDERR, "{$case}: expected {$expected}, got " . json_encode($actual) . PHP_EOL);
        exit(1);
    }
}

echo 'Device-only menus stay separate: 2 cases passed.' . PHP_EOL;
