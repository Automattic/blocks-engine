<?php
declare(strict_types=1);

/**
 * A text stored once for all devices states the size a phone gives it beside
 * its own. It still counts as the site's text, at the size it has at rest:
 * otherwise a few small labels decide how text reads that an owner adds.
 */
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$typography = static function (string $phone): array {
    $footer = '<footer><p class="text"' . $phone . '>' . str_repeat('Open every day from seven until noon. ', 6) . '</p></footer>';
    $files = array('style.css' => 'body{font-family:Arial,sans-serif;font-size:10px;line-height:normal}.text{font-size:16px;line-height:1.5em}.label{line-height:30px}');
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'visit/index.html' => 'Visit') as $path => $title) {
        $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><main><h1>' . $title . '</h1><p class="label">' . 'Fresh bread and cake.' . '</p></main>' . $footer . '</body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) return json_decode($write['payload']['data'], true)['styles']['typography'] ?? array();
    return array();
};

$expected = array('fontSize' => 'var:preset|font-size|medium', 'lineHeight' => '1.5');
foreach (array('one size' => '', 'a phone size' => ' data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;font-size:14px;color:rgb(0,71,255)&quot;}"') as $case => $phone) {
    $typographyOf = $typography($phone);
    if ($expected !== array_intersect_key($typographyOf, $expected)) throw new RuntimeException("Added text must read as the site's text with {$case}: " . json_encode($typographyOf));
}
echo "prevailing-text-with-device-sizes: passed\n";
