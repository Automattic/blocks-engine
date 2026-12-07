<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A device-gated author sheet stays `not all` until the capture's selection
// script activates it. The generated theme ships no such script, and a view
// renders the default (desktop) device document, so the front end must load
// that device's sheets at their source media (as the editor canvas does) and
// leave other devices' sheets inert. Otherwise the editor shows the authored
// type and colors while the front end falls back to browser defaults.
$sheets = array('desktop mobile' => '#694f23', 'desktop' => '#5f5bcd', 'mobile' => '#123456');
$links = '';
$files = array();
foreach ($sheets as $devices => $color) {
    $name = str_replace(' ', '-', $devices) . '.css';
    $links .= '<link rel="stylesheet" href="' . $name . '" media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">';
    $files[$name] = 'h1{color:' . $color . '}';
}
$page = static fn (string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport"><title>' . $title . '</title>' . $links
    . '<script data-blocks-engine-capture-device-selection="">(function(){var key=\'desktop\';document.documentElement.setAttribute(\'data-blocks-engine-capture-selected-document\',key);var s=document.querySelectorAll(\'[data-blocks-engine-capture-device-style]\');for(var j=0;j<s.length;j++){var n=s[j];if(n.getAttribute(\'data-blocks-engine-capture-device-style\').split(/\\s+/).indexOf(key)===-1)continue;var c=n.cloneNode(true);c.setAttribute(\'media\',n.getAttribute(\'data-blocks-engine-capture-source-media\'));c.removeAttribute(\'data-blocks-engine-capture-device-style\');n.after(c);}})();</script>'
    . '</head><body><main><h1>' . $title . '</h1><p>Neutral content</p></main></body></html>';
$files['index.html'] = $page('Home');
$files['about/index.html'] = $page('About');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$contents = array_column($plan['assets'], 'content', 'target_path');
$sequences = BootstrapStyles::registry($bootstrap, 'blocks_engine_style_sequences');
if (array() === $sequences) throw new RuntimeException('Expected routed front-end stylesheet sequences');
foreach ($sequences as $index => $sequence) {
    $media = array();
    foreach ($sequence as [$path, $styleMedia, $attributes]) {
        foreach ($sheets as $devices => $color) if (str_contains((string) ($contents[$path] ?? ''), $color)) $media[$devices] = $styleMedia;
    }
    $expected = array('desktop mobile' => 'all', 'desktop' => 'all', 'mobile' => 'not all');
    ksort($media);
    ksort($expected);
    if ($expected !== $media) throw new RuntimeException("Front end loads the default device's sheets at their source media (sequence $index): " . json_encode($media));
}

echo "frontend-device-gated-style-media contract passed\n";
