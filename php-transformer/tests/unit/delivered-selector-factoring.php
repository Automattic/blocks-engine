<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$prefix = '.bakery-menu-with-seasonal-offers';
$body = 'outline-offset:13px';
$repeated = "$prefix [data-loaf=rye],$prefix [data-loaf=oat]{{$body}}";
$unequal = "$prefix [data-loaf=rye],$prefix [data-loaf=oat][data-loaf] {outline-width:3px}";
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="bakery.css"></head><body><main class="bakery-menu-with-seasonal-offers"><p data-loaf="rye">Rye</p><p data-loaf="oat">Oat</p></main></body></html>',
    'bakery.css' => $repeated . $unequal,
)))->toArray()['source_reports']['wordpress_site_plan'];

$writes = array_column($plan['writes'], 'payload', 'target_path');
$css = '';
foreach (ThemeBootstrap::documentStylesheets($plan, 'index.html') as $sheet) {
    if ('editor' !== $sheet['stylesheet_target']) $css .= $writes[$sheet['target_path']]['data'] ?? '';
}
$expected = "$prefix :is([data-loaf=rye],[data-loaf=oat]){{$body}}";
if (!str_contains($css, $expected) || str_contains($css, $repeated)) {
    throw new RuntimeException('The delivered rule should spell the common context once, without changing its attribute tests or declarations.');
}

if (!str_contains($css, str_replace(' {', '{', $unequal))) {
    throw new RuntimeException('Alternatives of unequal specificity must stay separate.');
}

echo "Delivered selectors factor equal-specificity attribute alternatives\n";
