<?php
declare(strict_types=1);

/**
 * A capture lists the scroll animations it could not reproduce on the root of
 * the device document they belong to. That list is a report about the capture:
 * it must not reach the output, nor keep the document a layout shell where a
 * document without it is a core/group.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$compile = static function (string $losses): string {
    $body = '';
    foreach (array('desktop', 'mobile') as $device) {
        $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope=""' . $losses . '><main><h1>Oven hours</h1><p>Fresh loaves at seven.</p></main></div>';
    }
    $html = '<!doctype html><html><head><title>Bakery</title></head><body>' . $body . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];

    return implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
};

$markup = $compile(' data-blocks-engine-capture-native-losses="' . htmlspecialchars('[{"target":"n0","reason":"range not verified"}]', ENT_QUOTES) . '"');
$assert(! str_contains($markup, '/layout-shell '), 'A device document with a loss report is a core/group. Got: ' . $markup);
$assert(! str_contains($markup, 'native-losses'), 'The loss report is not emitted. Got: ' . $markup);
foreach (array('desktop', 'mobile') as $device) {
    $assert(1 === substr_count(DeviceGateRender::markup($markup), 'data-be-d="' . $device . '"'), "The {$device} document keeps its gate. Got: " . $markup);
}
$assert($compile('') === $markup, 'The report changes nothing in the output. Got: ' . $markup);

echo "Capture loss reports leave device documents native groups.\n";
