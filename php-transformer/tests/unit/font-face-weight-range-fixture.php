<?php
declare(strict_types=1);

/** Source and imported pages for font-face-weight-range-browser.mjs, as JSON. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$font = (string) file_get_contents(dirname(__DIR__) . '/fixtures/fonts/manrope-wght-subset.woff2');
$url = 'data:font/woff2;base64,' . base64_encode($font);
$text = 'Harbour lantern makers';
$faces = '';
foreach (array(500, 600, 700) as $weight) $faces .= '@font-face{font-family:Sample;font-style:normal;font-weight:' . $weight . ';src:url(sample.woff2) format("woff2")}';

$cases = array(
    // name => [rules, heading attributes, faces expected in theme.json, head markup]
    'stylesheet 560' => array('h1{font-weight:560}', '', 3),
    'stylesheet 650' => array('h1{font-weight:650}', '', 3),
    'custom property 560' => array(':root{--strong:560}h1{font-weight:var(--strong)}', '', 3),
    'shorthand 560' => array('h1{font:560 40px/1.2 Sample,serif}', '', 3),
    'inline style 560' => array('h1{font-weight:600}', ' style="font-weight:560"', 3),
    'style element 560' => array('h1{font-weight:600}', '', 3, '<style>main h1{font-weight:560}</style>'),
    'whole hundreds' => array('h1{font-weight:600}', '', 1),
    'below the run' => array('h1{font-weight:450}', '', 1),
    'above the run' => array('h1{font-weight:850}', '', 1),
    'variation settings 560' => array('h1{font-weight:600;font-variation-settings:"wght" 560}', '', 1),
);
$fixtures = array();
foreach ($cases as $name => $case) {
    [$rules, $attributes, $expected] = $case;
    $head = $case[3] ?? '';
    $css = 'body{font-family:Sample,serif;font-weight:500}h1{font-size:40px}' . $rules;
    $body = '<main><h1' . $attributes . '>' . $text . '</h1><p>' . $text . '</p></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css">' . $head . '</head><body>' . $body . '</body></html>',
        'site.css' => $faces . $css,
        'sample.woff2' => $font,
    )))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($result);
    $theme = array();
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = $write['payload']['data'];
    if (is_string($theme)) $theme = json_decode($theme, true, 512, JSON_THROW_ON_ERROR);
    // WordPress prints one @font-face rule per theme.json face, the family
    // presets, and the root and heading font styles.
    $printed = array();
    $presets = '';
    foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) $presets .= '--wp--preset--font-family--' . $family['slug'] . ':' . $family['fontFamily'] . ';';
    $global = ':root{' . $presets . '}';
    foreach (array('body' => $theme['styles'] ?? array(), ':root :where(h1)' => $theme['styles']['elements']['h1'] ?? array()) as $selector => $style) {
        foreach (array('fontFamily' => 'font-family', 'fontWeight' => 'font-weight') as $key => $property) {
            $value = $style['typography'][$key] ?? null;
            if (null !== $value) $global .= $selector . '{' . $property . ':' . preg_replace('/^var:preset\|font-family\|(.+)$/', 'var(--wp--preset--font-family--$1)', (string) $value) . '}';
        }
    }
    foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) foreach ($family['fontFace'] ?? array() as $face) {
        $printed['@font-face{font-family:"' . $face['family'] . '";font-style:' . ($face['fontStyle'] ?? 'normal') . ';font-weight:' . $face['fontWeight'] . ';src:url(' . $url . ') format("woff2")}'] = true;
    }
    $delivered = '';
    foreach ($plan['assets'] as $asset) if ('css' === $asset['kind']) $delivered .= ($asset['content'] ?? '') . "\n";
    $fixtures[] = array(
        'name' => $name,
        'expectedFaces' => $expected,
        'faces' => count($printed),
        'source' => '<!doctype html><style>' . str_replace('sample.woff2', $url, $faces) . $css . '</style>' . $head . $body,
        'copy' => '<!doctype html><style>' . implode('', array_keys($printed)) . $global . $delivered . '</style>' . $plan['pages'][0]['canonical_block_markup'],
    );
}
echo json_encode($fixtures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
