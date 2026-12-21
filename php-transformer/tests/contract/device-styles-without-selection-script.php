<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Device stylesheets stay `not all` until the capture's selection script
// activates one device. An importer that strips untrusted scripts delivers the
// document without that script, so nothing on the frontend activates them. The
// default (desktop) device's sheets must load at their source media, and other
// devices' sheets stay inert. With the script present, the desktop sheet
// still starts active, but both links retain their device markers so the
// capture selector and the theme's fallback guard can honor its choice.
$styles = '';
foreach (array('desktop' => '#5f5bcd', 'mobile' => '#123456') as $device => $color) {
    $styles .= '<style data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all" media="not all">.cta a{background:' . $color . '}</style>';
}
$script = '<script data-blocks-engine-capture-device-selection="">(function(){document.documentElement.setAttribute(\'data-blocks-engine-capture-selected-document\',\'desktop\');})();</script>';
$frontendMedia = static function (string $head) use ($styles): array {
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Device styles</title>' . $styles . $head . '</head><body><p class="cta"><a href="/catalog">Catalog</a></p></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
    if (1 !== preg_match('/\$blocks_engine_style_sequences = (\[.*\]);$/m', $bootstrap, $match)) throw new RuntimeException('Frontend style sequence missing');
    $contents = array_column($plan['assets'], 'content', 'target_path');
    $media = array();
    $sequences = eval('return ' . $match[1] . ';');
    foreach ($sequences[0] as [$path, $instanceMedia, $attributes]) {
        foreach (array('desktop' => '#5f5bcd', 'mobile' => '#123456') as $device => $color) {
            if (str_contains((string) ($contents[$path] ?? ''), $color)) $media[$device] = array($instanceMedia, $attributes['data-blocks-engine-capture-device-style'] ?? null);
        }
    }
    ksort($media);
    return $media;
};

$withoutScript = $frontendMedia('');
$expected = array('desktop' => array('all', null), 'mobile' => array('not all', 'mobile'));
if ($expected !== $withoutScript) throw new RuntimeException('Without a selection script the default device sheet loads at its source media: ' . json_encode($withoutScript));

$withScript = $frontendMedia($script);
$expected = array('desktop' => array('all', 'desktop'), 'mobile' => array('not all', 'mobile'));
if ($expected !== $withScript) throw new RuntimeException('When the selection script is present, the fallback keeps the device markers: ' . json_encode($withScript));

echo "device-styles-without-selection-script contract passed\n";
