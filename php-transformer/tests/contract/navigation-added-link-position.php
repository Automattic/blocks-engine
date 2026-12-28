<?php
declare(strict_types=1);

/**
 * Rules address menu items by position. The last item's also reach the links an
 * owner adds after it, which render with its classes, unless the author gave it
 * a design of its own, such as a call-to-action button's.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// name => [ class of the last link, whether its paint reaches a fourth item ]
$cases = array(
    'a last link styled as the first' => array( 'link', true ),
    'a last link with its own design' => array( 'cta', false ),
);
foreach ( $cases as $name => [ $last, $expected ] ) {
    $html = '<!doctype html><html><head><style>.bar{display:flex;list-style:none;margin:0;padding:0}.link{padding:8px 12px;margin-right:8px;color:#224466}.bar li:last-child .link{margin-right:0}.cta{padding:8px 12px;color:#ffffff;background:#cc0000}</style></head>'
        . '<body><header><nav><ul class="bar"><li><a class="link" href="/a">Alpha</a></li><li><a class="link" href="/b">Beta</a></li><li><a class="' . $last . '" href="/c">Gamma</a></li></ul></nav></header><main><p>Body.</p></main></body></html>';
    $css = implode('', array_column((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['assets'] ?? array(), 'content'));
    if ( ! str_contains($css, '.wp-block-navigation-item:nth-child(') ) {
        throw new RuntimeException($name . ': the menu addresses its items by position.');
    }
    if ( $expected !== str_contains($css, '.wp-block-navigation-item:nth-child(n+3)') ) {
        throw new RuntimeException($name . ': an added link ' . ( $expected ? 'takes' : 'does not take' ) . ' the last link\'s design.');
    }
}

echo "navigation added link position: ok\n";
