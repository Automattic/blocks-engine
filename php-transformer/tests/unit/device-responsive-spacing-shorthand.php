<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

$sheet = static fn (string $device, string $css): string => '<style data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html><head><title>Bakery</title><style>*{margin:0}</style>'
        . $sheet('desktop', '.notice{margin-block-start:30px}')
        . $sheet('mobile', '.notice{margin-block-start:15px}')
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
        . '</head><body><section id="notice" class="notice"><p>Open daily</p></section></body></html>'),
))->toArray();

$document = new DOMDocument();
$document->loadHTML((string) $result['serialized_blocks'], LIBXML_NOERROR | LIBXML_NOWARNING);
$group = $document->getElementById('notice');
// The bottom reset still belongs to the block, but the top margin belongs
// to the two device sheets. A shared top reset would override their values.
if (! $group instanceof DOMElement
    || isset(SourceDeclarations::inline($group)['margin-top'])
    || ! in_array('blocks-engine-zero-core-group-margin-b', explode(' ', $group->getAttribute('class')), true)
) {
    throw new RuntimeException('Expected the bottom reset without a competing top margin: ' . $result['serialized_blocks']);
}

fwrite(STDOUT, "Device-responsive spacing shorthand: ok\n");
