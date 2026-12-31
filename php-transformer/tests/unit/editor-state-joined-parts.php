<?php
declare(strict_types=1);

/**
 * Joining the short parts of a page's editor sheets changes how many files the
 * editor loads, not what it reads: the same bytes in the same order, also
 * around the sheets that stand between them.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EditorStaticStateAssets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeAssetWrites;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$short = static fn (string $name): string => '.' . $name . '{content:"' . str_repeat($name[0], 300) . '"}';
$scopes = $pages = $assets = $late = array();
for ($page = 0; $page < 12; ++$page) {
    $source = "page-$page.html";
    $scope = array('kind' => 'page', 'source_path' => $source, 'post_type' => 'page', 'slug' => "page-$page", 'reconciliation_identity' => 'page:' . $source, 'route_path' => "/$page");
    $scopes[] = $scope;
    $pages[] = array('source_path' => $source, 'post_type' => 'page', 'slug' => "page-$page", 'reconciliation_identity' => 'page:' . $source, 'route' => array('path' => "/$page"), 'canonical_block_markup' => '', 'document_metadata' => array('links' => array()));
    foreach (array('early', 'late') as $order => $name) {
        $path = "assets/css/$name-$page.css";
        $row = array(
            'kind' => 'css', 'source' => 'editor-static-state', 'source_path' => $path, 'target_path' => $path, 'token' => "asset-$name-$page", 'reconciliation_identity' => 'asset:' . $path, 'scopes' => array($scope),
            // Both sheets of a page start and end alike.
            'content' => $short('same') . ".own-$name-$page{color:red}" . $short('tail'),
            'stylesheet_target' => 'editor', 'stylesheet_placement' => 'after-author', 'media' => 'all',
            'stylesheet_instances' => array(array('source_path' => $source, 'order' => 0, 'media' => 'all')),
        );
        if (0 === $order) $assets[] = $row; else $late[] = $row;
    }
}
$assets[] = array('kind' => 'css', 'source' => 'engine-support', 'source_path' => 'assets/css/between.css', 'target_path' => 'assets/css/between.css', 'token' => 'asset-between', 'reconciliation_identity' => 'asset:between', 'scopes' => $scopes, 'content' => '.between{color:blue}', 'stylesheet_target' => 'editor', 'stylesheet_placement' => 'after-author', 'media' => 'all',
    'stylesheet_instances' => array_map(static fn (array $scope): array => array('source_path' => $scope['source_path'], 'order' => 0, 'media' => 'all'), $scopes));
$references = new AssetReferenceCanonicalizer(array());
$split = EditorStaticStateAssets::share(array_merge($assets, $late), $references);
$writes = (new ThemeAssetWrites())->writes($split, $references);
$joined = EditorStaticStateAssets::join($split, $writes);

$loaded = static function (array $assets, array $writes) use ($pages): array {
    $written = array_column(array_column($writes, 'payload', 'target_path'), 'data');
    $bytes = array_combine(array_column($writes, 'target_path'), $written);
    return array_map(static function (array $page) use ($assets, $pages, $bytes): array {
        $sheets = array_column(ThemeBootstrap::documentStylesheets(array('assets' => $assets, 'pages' => $pages, 'theme' => array()), $page['source_path']), 'target_path');
        return array(count($sheets), implode('', array_map(static fn (string $path): string => $bytes[$path], $sheets)));
    }, $pages);
};
$before = $loaded($split, $writes);
$after = $loaded($joined['assets'], $joined['writes']);
$failures = array();
if (array_column($before, 1) !== array_column($after, 1)) $failures[] = 'The editor reads the same rules in the same order.';
if (7 !== $before[0][0] || 3 !== $after[0][0]) $failures[] = "Each sheet is one file again: {$before[0][0]} files, then {$after[0][0]}.";
if (array() !== array_intersect(array_column($joined['writes'], 'target_path'), array_keys($joined['parts']))) $failures[] = 'A part no sheet loads is not written.';
if (count($joined['assets']) !== count(array_unique(array_column($joined['assets'], 'target_path')))) $failures[] = 'Each file has one row.';
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "ok\n";
