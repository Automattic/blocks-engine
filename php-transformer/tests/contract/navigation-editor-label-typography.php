<?php
declare(strict_types=1);

/**
 * A menu's links often leave their typography to the element inside them. The
 * editor shows a shared menu's labels as plain text, without that element, so
 * its stylesheet states the element's own values on the label.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// name => [ CSS, values the editor states on a plain label ]
$cases = array(
    'the element inside the link declares its typography' => array( '.link{font-size:10px}.label{font-size:18px;letter-spacing:2px}', 'font-size:18px;letter-spacing:2px' ),
    'the element inside the link only inherits' => array( '.link{font-size:10px;letter-spacing:2px}.label{display:block}', '' ),
);
foreach ( $cases as $name => [ $css, $expected ] ) {
    $item = static fn(string $url, string $text): string => '<li><div class="box"><a class="link" href="' . $url . '"><span class="wrap"><span class="label">' . $text . '</span></span></a></div></li>';
    $html = '<!doctype html><html><head><style>.bar{display:flex;list-style:none;margin:0;padding:0}.box{padding:4px}' . $css . '</style></head><body><header><nav><ul class="bar">'
        . $item('/a', 'Alpha') . $item('/b', 'Beta') . $item('/c', 'Gamma') . '</ul></nav></header><main><p>Body.</p></main></body></html>';
    $result = json_encode((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray(), JSON_UNESCAPED_SLASHES);
    preg_match('/__label\[contenteditable\]:not\(:has\(\*\)\)\{([^}]*)\}/', (string) $result, $match);
    if ( $expected !== ( $match[1] ?? '' ) ) {
        throw new RuntimeException($name . ': expected ' . json_encode($expected) . ', got ' . json_encode($match[1] ?? ''));
    }
}

echo "navigation editor label typography: ok\n";
