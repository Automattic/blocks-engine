<?php
declare(strict_types=1);

/**
 * A visual iframe renders the classes its block attributes carry.
 *
 * Device-scoped rules reach the iframe through the classes the block attributes
 * record. The theme-rendered iframe must carry the same classes, or the rule
 * matches nothing and the frame disagrees with its attributes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$body = '<main><div class="slot"><iframe class="frame" src="https://forms.example.test/share" title="Signup" width="398" height="497"></iframe></div></main>';
$scope = static fn (string $device): string => ':where([data-blocks-engine-capture-device-document="' . $device . '"]) ';
$html = '<!doctype html><html><head><style data-blocks-engine-capture-device-style="desktop">' . $scope('desktop') . '.frame{position:absolute}</style></head><body>'
    . '<div data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
    . '<div data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $body . '</div></body></html>';

$plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['source_reports']['wordpress_site_plan'];
$markup = (string) $plan['pages'][0]['canonical_block_markup'];
preg_match_all('/<!-- wp:embed (\{.*?\}) -->/', $markup, $blocks);
preg_match_all('/<iframe[^>]*>/', IframeEmbedRendererFixture::render($markup), $rendered);
$frames = 2 === count($blocks[1]) && 2 === count($rendered[0]) ? array_map(null, array_fill(0, 2, ''), $blocks[1], $rendered[0]) : array();
$css = implode('', array_map(static fn (array $asset): string => is_string($asset['content'] ?? null) ? $asset['content'] : '', $plan['assets']));

$saved = 2 === count($frames);
foreach ( $frames as $frame ) {
    $className = (string) (json_decode($frame[1], true)['className'] ?? '');
    $saved = $saved && str_contains($frame[2], 'class="' . $className . '"');
}
$dom = new DOMDocument();
@$dom->loadHTML('<html><body>' . IframeEmbedRendererFixture::render(DeviceGateRender::markup($markup)) . '</body></html>');
$cascade = new StaticCssCascade($dom, $css);
$positions = array();
foreach ( $dom->getElementsByTagName('iframe') as $iframe ) {
    $positions[] = $cascade->resolve($iframe, array( 'position' ), array())['position'] ?? '';
}

foreach ( array(
    'every rendered iframe carries its block className' => $saved,
    'the desktop rule reaches the desktop iframe only' => array( 'absolute', '' ) === $positions,
) as $label => $ok ) {
    if ( ! $ok ) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

echo "Visual iframe projected class contract passed\n";
