<?php
declare(strict_types=1);

/**
 * Core's button element style outranks a tag rule such as `article a{…}`.
 * What such a rule changes on phones has no block attribute, so the import
 * restates it above core's (#10431).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// The restated rules of the page's one button: resting, then on phones.
$restated = static function (string $css, string $control): array {
    $page = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Tour</h1><article>' . $control . '</article></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $page ) ))->toArray();
    $sheets = implode("\n", array_map(static fn (array $asset): string => (string) ( $asset['content'] ?? '' ), $result['assets']));
    preg_match_all('/(@media[^{]*\{)?:where\(\.blocks-engine-control-[\w-]+\)>\.wp-block-button__link:not\(html\)\{([^}]*)\}/', $sheets, $rules, PREG_SET_ORDER);
    $found = array( '', '' );
    foreach ( $rules as $rule ) {
        $found[ '' === $rule[1] ? 0 : 1 ] .= str_replace('text-decoration-line:underline', '', $rule[2]);
    }

    return array_map(static fn (string $declarations): string => trim($declarations, ';'), $found);
};

$link = '<a class="btn" href="#x">Tickets</a>';
foreach ( array(
    'link size'                 => array( 'article a{border:1px solid;padding:10px 16px;font-size:16px}@media(max-width:760px){article a{font-size:13px}}', $link, array( 'font-size:16px', 'font-size:13px' ) ),
    'link colour and padding'   => array( 'article a{border:1px solid;padding:10px 16px;color:#123456}@media(max-width:760px){article a{padding-left:4px;color:#654321}}', $link, array( 'padding:10px 16px;color:#123456', 'padding-left:4px;color:#654321' ) ),
    'button size'               => array( 'button{font-size:22px}@media(max-width:760px){button{font-size:19px}}', '<button>Tickets</button>', array( 'font-size:22px', 'font-size:19px' ) ),
    'same size at every width'  => array( 'article a{border:1px solid;padding:10px 16px;font-size:16px}', $link, array( '', '' ) ),
    'class rule, already heavy' => array( '.btn{border:1px solid;padding:10px 16px;font-size:16px}@media(max-width:760px){.btn{font-size:13px}}', $link, array( '', '' ) ),
) as $case => [ $css, $control, $expected ] ) {
    $actual = $restated($css, $control);
    if ( $expected !== $actual ) {
        throw new RuntimeException($case . ': ' . json_encode($actual));
    }
}
echo "Tag rule button phone styles passed.\n";
