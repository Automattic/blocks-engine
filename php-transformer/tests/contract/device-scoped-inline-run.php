<?php
declare(strict_types=1);

/**
 * A phrasing run whose items match device-scoped rules stays one inline run.
 *
 * A device-scoped selector must not split the run into per-child blocks that
 * turn a classed span into a block-level group, and it still styles the
 * separator of its own document only.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$body = '<main><nav class="nav" style="display:flex"><div class="crumbs"><a href="/" class="crumb">Home</a><span class="sep"> / </span><a class="crumb" aria-disabled="true">Product</a></div></nav></main>';
$scope = static fn (string $device): string => ':where([data-blocks-engine-capture-device-document="' . $device . '"]) ';
$html = '<!doctype html><html><head><style data-blocks-engine-capture-device-style="desktop">'
    . $scope('desktop') . '.nav .crumb,' . $scope('desktop') . '.nav .sep{color:rgba(var(--c));font:var(--f)}</style></head><body>'
    . '<div data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
    . '<div data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $body . '</div></body></html>';

$plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['source_reports']['wordpress_site_plan'];
$markup = (string) ($plan['pages'][0]['canonical_block_markup'] ?? '');
$css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) $asset['content'] : '', $plan['assets']));
$dom = new DOMDocument();
@$dom->loadHTML('<html><body>' . DeviceGateRender::markup($markup) . '</body></html>');
$cascade = new StaticCssCascade($dom, $css);
$separatorColors = array();
foreach ( (new DOMXPath($dom))->query('//p[contains(concat(" ", @class, " "), " sep ")]') as $separator ) {
    $separatorColors[] = $cascade->resolve($separator, array( 'color' ), array())['color'] ?? '';
}

foreach ( array(
    'every crumb run keeps its spaced separator as an inline paragraph' => 2 === preg_match_all('/<p class="sep blocks-engine-synthetic-paragraph[^"]*"> \/ <\/p>/', $markup),
    'no separator becomes a block-level group' => 0 === preg_match('/<div class="wp-block-group sep\b/', $markup),
    'the desktop rule reaches the desktop separator only' => array( 'rgba(var(--c))', '' ) === $separatorColors,
) as $label => $ok ) {
    if ( ! $ok ) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

echo "Device-scoped inline run contract passed\n";
