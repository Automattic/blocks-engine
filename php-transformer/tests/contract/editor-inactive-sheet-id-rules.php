<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// Blocks have no source id in the editor, so an editor stylesheet restates each
// id rule on a class. A phone sheet the canvas leaves switched off must not be
// restated there: its page width would crop the page. A sheet with its own
// media keeps that media.
$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Shop</title>'
    . $sheet('desktop', '#frame{width:100%}') . $sheet('mobile', '#frame{width:320px}')
    . $sheet('mobile desktop', '#frame{min-width:0}')
    . '<style media="print">#frame{height:600px}</style>'
    . '<script data-blocks-engine-capture-device-selection="">/* selects a device */</script></head>'
    . '<body><div id="frame"><h2>Shop</h2><p>One product</p></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];

$restated = array();
foreach ($plan['assets'] as $asset) {
    if ('editor-static-state' !== ($asset['source'] ?? null)) continue;
    (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $selector, string $body, array $conditions) use (&$restated): void {
        if (str_contains($selector, 'editor-anchor-frame')) $restated[implode(' ', $conditions)][] = $body;
    });
}
$always = implode(';', $restated[''] ?? array());
foreach (array('width:100%', 'min-width:0') as $declaration) {
    if (!str_contains($always, $declaration)) throw new RuntimeException("The canvas must restate the id rules of the sheets it loads: $declaration.");
}
if (str_contains(json_encode($restated), '320px')) throw new RuntimeException('The canvas must not restate an id rule of a phone sheet it leaves switched off.');
if (str_contains($always, '600px')) throw new RuntimeException('An id rule restated for the canvas must keep the media of its sheet.');

echo "editor-inactive-sheet-id-rules contract passed\n";
