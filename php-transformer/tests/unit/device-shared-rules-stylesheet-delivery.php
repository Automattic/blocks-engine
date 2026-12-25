<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeviceSharedRules;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A builder writes the same rules into its phone sheet and its desktop sheet,
// and every view downloads both. The rules the two state alike ship once, in a
// sheet each device loads, without changing what either device applies
// (issue #6145, theme_css_weight).
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$classes = $common = '';
for ($i = 0; $i < 120; ++$i) {
    $classes .= '<p class="loaf-' . $i . '">Loaf ' . $i . '</p>';
    $common .= '.loaf-' . $i . '{padding:' . ($i + 1) . 'px;outline-offset:' . ($i + 2) . 'px;letter-spacing:.0' . ($i + 1) . 'em}';
}
$desktop = '.crumb{color:#123456}' . $common . '.oven{color:#0a0b0c}.rack{width:900px}';
$mobile = '.crumb{color:#654321}.crust{color:#111213}' . $common . '.oven{color:#0a0b0c}.rack{width:300px}';
$link = static fn(string $device, string $href): string => '<link rel="stylesheet" href="' . $href . '" media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all">';
$compile = static function (string $links, array $sheets) use ($classes): array {
    $page = static fn(string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title>' . $links
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
        . '</head><body><main><h1>' . $title . '</h1><p class="crumb crust oven rack">Fresh every morning</p>' . $classes . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page('Bakery'), 'bread.html' => $page('Bread')) + $sheets))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
/** Each front-end sheet the home page loads, in order: its CSS and the devices that apply it. */
$sheets = static function (array $plan): array {
    $written = array_column($plan['writes'], null, 'target_path');
    $devices = array();
    foreach ($plan['assets'] as $asset) foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
        if ('index.html' === $instance['source_path']) $devices[$asset['stylesheet_deliveries']['index.html'] ?? $asset['target_path']] = $instance['data-blocks-engine-capture-device-style'] ?? '';
    }
    $loaded = array();
    foreach (ThemeBootstrap::documentStylesheets($plan, 'index.html') as $sheet) {
        if ('editor' !== $sheet['stylesheet_target'] && isset($devices[$sheet['target_path']])) $loaded[] = array('css' => (string) ($written[$sheet['target_path']]['payload']['data'] ?? ''), 'devices' => $devices[$sheet['target_path']], 'path' => $sheet['target_path']);
    }
    return $loaded;
};
$applied = static function (array $loaded, string $device): string {
    return implode('', array_column(array_filter($loaded, static fn(array $sheet): bool => '' === $sheet['devices'] || in_array($device, explode(' ', $sheet['devices']), true)), 'css'));
};

$files = array('desktop.css' => $desktop, 'mobile.css' => $mobile);
$loaded = $sheets($compile($link('mobile', 'mobile.css') . $link('desktop tablet', 'desktop.css'), $files));
$all = implode('', array_column($loaded, 'css'));
$assert(1 === preg_match_all('/\.loaf-7(?![\w-])[^{}]*\{/', $all), 'Rules both devices state ship once: ' . json_encode(array_map(static fn(array $sheet): array => array($sheet['path'], $sheet['devices'], strlen($sheet['css'])), $loaded)));
foreach (array('mobile' => '#654321', 'desktop' => '#123456', 'tablet' => '#123456') as $device => $color) {
    $css = $applied($loaded, $device);
    $assert(1 === preg_match('/\.loaf-7(?![\w-])/', $css) && 1 === preg_match('/\.crumb(?![\w-])[^{}]*\{color:' . $color . '/', $css), "The $device view keeps the shared rules and its own");
    // On the phone `.crust` competes with the `.oven` rule both devices state.
    preg_match_all('/\.(?:crust|oven)(?![\w-])[^{}]*\{color:(#\w+)/', $css, $crust);
    $assert('#0a0b0c' === end($crust[1]), "The $device view keeps the winner of competing rules: " . json_encode($crust[1]));
}

// A sheet both devices load between the two keeps its place in the cascade.
$between = $sheets($compile($link('mobile', 'mobile.css') . $link('desktop mobile tablet', 'all.css') . $link('desktop tablet', 'desktop.css'), $files + array('all.css' => '.loaf-7{padding:0}')));
$assert(array() === array_filter($between, static fn(array $sheet): bool => str_contains($sheet['path'], DeviceSharedRules::SUFFIX)), 'Nothing moves ahead of a sheet that applies to the same device');

// A later sheet that every device of the first also loads leaves the first one's restated rules dead.
$restated = $sheets($compile($link('mobile', 'early.css') . $link('desktop mobile tablet', 'late.css'), array('early.css' => '.crumb{color:#123456}.crust{color:#111213}.oven{width:300px}', 'late.css' => '.crumb{color:#123456}.crust{color:#0a0b0c}')));
$assert(1 === substr_count(implode('', array_column($restated, 'css')), '#123456') && str_contains(implode('', array_column($restated, 'css')), '#111213'), 'A rule every view restates later ships once, and one with another value stays: ' . json_encode($restated));
$reversed = $sheets($compile($link('desktop mobile tablet', 'late.css') . $link('mobile', 'early.css'), array('early.css' => '.crumb{color:#123456}', 'late.css' => '.crumb{color:#123456}.oven{width:300px}')));
$assert(2 === substr_count(implode('', array_column($reversed, 'css')), '#123456'), 'A rule only some devices restate stays: ' . json_encode($reversed));

// Rules move only past rules that do not compete with them.
$separate = static fn(string $first, string $second): ?array => (new CssStylesheetTransformer())->separateSharedRules($first, $second);
$assert(array('shared' => '.a{color:red}', 'first' => '.b{margin:0}', 'second' => '.c{margin:1px}') === $separate('.b{margin:0}.a{color:red}', '.a{color:red}.c{margin:1px}'), 'Rules of other properties do not hold a shared rule back');
$assert(null === $separate('.b{color:blue}.a{color:red}', '.a{color:red}'), 'A shared rule stays behind a competing rule');
$assert(null === $separate('.a{color:red}', '@layer base{.b{color:blue}}.a{color:red}'), 'Layered stylesheets stay whole');

echo "Device shared-rules stylesheet delivery passed\n";
