<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// The menu's links become buttons: the author rules styling them gain arms
// on the engine classes minted for those buttons
// (`blocks-engine-control-<hash>-0`). Those classes are spelled only in the
// menu's markup, so every other route's copy of the shared sheet must leave
// their arms out, as it does for authored classes only the menu carries
// (issue #6145, theme_css_weight).
$css = '.lead{font-size:20px;line-height:1.6;color:#123456}';
$menu = '';
for ($i = 0; $i < 120; ++$i) {
    $css .= '.dish-' . $i . '{display:inline-flex;padding:' . $i . 'px;border:1px solid #c9a24d;border-radius:9999px;background-color:#0f3d2e;color:#fff;letter-spacing:' . ($i / 100) . 'px}';
    $menu .= '<a class="dish-' . $i . '" href="/index.html">Dish ' . $i . '</a>';
}
$page = static fn(string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><nav><a href="/index.html">Home</a> <a href="/menu/index.html">Menu</a></nav><main>' . $main . '</main></body></html>';
$files = array(
    'index.html' => $page('Home', '<p class="lead">Welcome</p>'),
    'menu/index.html' => $page('Menu', '<p class="lead">Menu</p>' . $menu),
    'style.css' => $css,
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$byTarget = array_column($plan['assets'], null, 'target_path');
$minted = '/blocks-engine-control-[0-9a-f]{12}-\d+/';

$checked = 0;
foreach ($plan['pages'] as $document) {
    $source = $document['source_path'];
    if (!in_array($source, array('index.html', 'menu/index.html'), true)) continue;
    preg_match_all($minted, (string) $document['canonical_block_markup'], $carried);
    $carried = array_fill_keys($carried[0], true);
    $loaded = '';
    foreach (ThemeBootstrap::documentStylesheets($plan, $source) as $sheet) {
        $asset = $byTarget[$sheet['target_path']] ?? null;
        if (null !== $asset && str_contains((string) ($asset['content'] ?? ''), '.lead')) $loaded .= $asset['content'];
    }
    $assert('' !== $loaded, $source . ': the route loads the author sheet');
    preg_match_all($minted, $loaded, $named);
    $foreign = array_values(array_filter(array_unique($named[0]), static fn(string $class): bool => !isset($carried[$class])));
    $assert(array() === $foreign, $source . ': the route loads no arm for minted classes only another route carries: ' . implode(', ', array_slice($foreign, 0, 3)));
    if ('menu/index.html' === $source) {
        $assert(array() !== $carried, 'Fixture mints control classes for the menu\'s buttons');
        $assert(array() === array_diff_key($carried, array_fill_keys($named[0], true)), $source . ': the route keeps the arms for its own minted classes');
    }
    ++$checked;
}
$assert(2 === $checked, 'Every route was checked');
echo "Route minted-class stylesheet delivery passed\n";
