<?php
declare(strict_types=1);

/**
 * theme.json faces apply at every width, so a family whose faces depend on the
 * stylesheet's media condition stays in the source stylesheets.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = 0;
$check = static function (string $label, string $wide, string $narrow, string $narrowMedia, array $registered, array $sourceOwned) use (&$failures): void {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="base.css">'
            . '<link rel="stylesheet" href="wide.css" media="(min-width:601px)"><link rel="stylesheet" href="narrow.css" media="' . $narrowMedia . '">'
            . '</head><body><main><p>Neutral</p></main></body></html>',
        'base.css' => '@font-face{font-family:Neutral;font-weight:700;src:url(bold.woff2)}body{font-family:Neutral,serif}',
        'wide.css' => $wide,
        'narrow.css' => $narrow,
        'bold.woff2' => 'bold',
        'full.woff2' => 'full',
        'medium.woff2' => 'medium',
        'other.woff2' => 'other',
        'subset.woff2' => 'subset',
    )))->toArray();
    $plan = (new WordPressSitePlan())->fromCompilerResult($result);
    $theme = array();
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = $write['payload']['data'];
    if (is_string($theme)) $theme = json_decode($theme, true, 512, JSON_THROW_ON_ERROR);
    $faces = array();
    foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) {
        foreach ($family['fontFace'] ?? array() as $face) $faces[] = basename($face['src']);
    }
    $delivered = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== $asset['kind'] || !str_contains((string) ($asset['content'] ?? ''), '@font-face')) continue;
        $delivered[$asset['source_path']] = $asset['stylesheet_instances'][0]['media'] ?? null;
    }
    ksort($delivered);
    if ($registered !== $faces || $sourceOwned !== $delivered) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $label . ': ' . json_encode(array('registered' => $faces, 'stylesheets' => $delivered)) . PHP_EOL);
    }
};

$full = '@font-face{font-family:Neutral;font-weight:400;src:url(full.woff2)}';
$subset = '@font-face{font-family:Neutral;font-weight:400;src:url(subset.woff2);unicode-range:U+0391-03A1}';
$check('different faces per width', $full, $subset, '(max-width:600px)', array(), array('base.css' => '', 'narrow.css' => '(max-width:600px)', 'wide.css' => '(min-width:601px)'));
$check('the same faces at every width', $full, $full, '(max-width:600px)', array('bold.woff2', 'full.woff2'), array());
$medium = '@font-face{font-family:Neutral;font-weight:500;src:url(medium.woff2)}';
$check('the same faces listed in another order', $full . $medium, $medium . $full, '(max-width:600px)', array('bold.woff2', 'medium.woff2', 'full.woff2'), array());
$other = '@font-face{font-family:Neutral;font-weight:400;src:url(other.woff2)}';
$check('the same files with another winner per width', $full . $other, $other . $full, '(max-width:600px)', array(), array('base.css' => '', 'narrow.css' => '(max-width:600px)', 'wide.css' => '(min-width:601px)'));
$check('the same faces with a gap between the widths', $full, $full, '(max-width:400px)', array(), array('base.css' => '', 'narrow.css' => '(max-width:400px)', 'wide.css' => '(min-width:601px)'));

if (0 < $failures) exit(1);
fwrite(STDOUT, "Theme.json conditional font faces passed\n");
