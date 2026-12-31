<?php
declare(strict_types=1);

/**
 * A stylesheet every view loads a copy of stays out of the theme: its row
 * still owns its documents' places in the cascade, but nothing requests its
 * bytes. One that another sheet imports is still written.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\UndeliveredStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
};
// The first page's own style also dresses elements only the second page holds.
$stops = implode(',', array_map(static fn(int $stop): string => sprintf('#%06x %d%%', 1000 + $stop * 7919, $stop), range(1, 99)));
$css = '';
$items = array('oak' => '', 'elm' => '');
foreach (array_keys($items) as $name) for ($i = 0; $i < 40; ++$i) {
    $css .= ".$name-$i{padding:{$i}px;background-image:linear-gradient({$i}deg,$stops)}";
    $items[$name] .= "<p class=\"$name-$i\">$name $i</p>";
}
$page = static fn(string $name, string $head = ''): string => '<!doctype html><html lang="en"><head><title>' . $name . '</title><link rel="stylesheet" href="base.css">' . $head . '</head><body><main><h1>' . $name . '</h1>' . $items[$name] . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('oak', '<style>' . $css . '</style>'), 'second.html' => $page('elm'),
    'base.css' => '@import "type.css";main{margin:3px}', 'type.css' => 'h1{letter-spacing:1px}',
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$writes = array_column($plan['writes'], null, 'target_path');
$bootstrap = $writes['functions.php']['payload']['data'];
$replaced = array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind'] && array() !== ($asset['stylesheet_deliveries'] ?? array()) && !str_contains($bootstrap, "'" . $asset['target_path'] . "'"));
$assert(array() !== $replaced, 'The fixture has a stylesheet whose only page loads a copy.');
foreach ($replaced as $asset) {
    $assert('none' === $asset['destination'] && !isset($writes[$asset['target_path']]), "Nothing loads {$asset['target_path']}, so the theme does not hold it.");
    foreach ($asset['stylesheet_deliveries'] as $copy) $assert(isset($writes[$copy]), 'The copy its page loads is written.');
}
foreach ($plan['assets'] as $asset) {
    if ('css' === $asset['kind'] && 'none' !== $asset['destination']) $assert(isset($writes[$asset['target_path']]), "{$asset['target_path']} is written.");
}
$assert(isset($writes['assets/base.css'], $writes['assets/type.css']), 'A linked sheet and the sheet it imports are written.');

// An import is the only thing that names a sheet; a script no one could read might name any.
$plan['reference_semantics']['dynamic_script_references'] = 'not_proven';
$assert(array() === UndeliveredStylesheets::tokens($plan), 'With an unread script every stylesheet stays.');
fwrite(STDOUT, "undelivered-stylesheets: ok\n");
