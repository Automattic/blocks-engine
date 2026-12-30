<?php
declare(strict_types=1);

/**
 * A filled link directly in `<nav>` keeps its box, states and place (#10397).
 *
 * Core's item clears the link's background colour, so the class has to stay on
 * the rendered link, while an automatic margin stays on the item it places.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$cases = array(
    'background shorthand' => array( 'background:#5535ce;padding:14px 23px;border-radius:28px', '' ),
    'background-color with padding shorthand' => array( 'background-color:#5535ce;padding:14px 23px', '' ),
    'pushed to the end' => array( 'background:#5535ce;padding:14px 23px;margin:0 10px 0 auto', 'margin-left:auto' ),
);
foreach ( $cases as $name => list($rule, $placement) ) {
    $html = '<!doctype html><html><head><style>nav{display:flex;gap:24px}.cta{color:white;' . $rule . '}.cta:hover{background:#111}</style></head><body>'
        . '<header><b>Shop</b><nav><a href="#how">How</a><a href="#plans">Plans</a><a class="cta" href="#get">Get the app</a></nav></header>'
        . '<main><h1 id="how">Hello</h1><p id="plans">Plans</p><p id="get">Get</p></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    preg_match('/wp:navigation-link (\{[^>]*"Get the app"[^>]*\}) \/-->/', $result['serialized_blocks'], $match);
    $attrs = json_decode($match[1] ?? '', true);
    $css = implode('', array_map(static fn (array $asset): string => 'css' === ( $asset['kind'] ?? '' ) ? $asset['content'] : '', $result['assets']));
    if ( 'cta' !== ( $attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '' ) || in_array('cta', explode(' ', $attrs['className'] ?? ''), true) ) {
        throw new RuntimeException($name . ': the link itself, not its item, carries the filled box');
    }
    if ( '' !== $placement && 1 !== preg_match('/\.wp-block-navigation-item[^{} ]*\{' . $placement . '\}/', $css) ) {
        throw new RuntimeException($name . ': the item keeps the margin that places it');
    }
}
echo "Navigation direct link fill passed\n";
