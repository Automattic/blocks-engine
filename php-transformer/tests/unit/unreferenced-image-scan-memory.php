<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetConsumers;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$token = static fn (string $name): string => WordPressSitePlan::TOKEN_PREFIX . $name . '}}';
$assets = array();
foreach (array('by-token', 'after-open-token', 'by-target', 'by-payload', 'by-unused-payload', 'open-token', 'partial-target', 'unused') as $name) {
    $assets[] = array('kind' => 'asset', 'mime_type' => 'image/png', 'source_path' => $name . '.png', 'target_path' => 'assets/' . $name . '.png', 'token' => $name);
}
$svg = static fn (string $name, string $reference): array => array('kind' => 'theme_asset', 'target_path' => 'assets/' . $name . '.png', 'payload' => array('encoding' => 'utf8', 'data' => '<svg><image href="' . $reference . '"/></svg>'));
$plan = array(
    'assets' => $assets,
    'reference_semantics' => array('dynamic_script_references' => 'proven'),
    'runtime_declarations' => array(),
    'pages' => array(array('canonical_block_markup' => '<img src="' . $token('by-token') . '">' . WordPressSitePlan::TOKEN_PREFIX . 'open-token} ' . $token('after-open-token'))),
    'theme' => array('featured' => 'assets/by-target.png', 'note' => 'see assets/partial-target.png'),
    // The scan reads every quoted string of the serialized plan.
    'diagnostics' => array_fill(0, 40000, array('code' => 'a', 'unit' => 'b', 'message' => 'c', 'source_path' => 'd')),
    'writes' => array($svg('by-token', $token('by-payload')), $svg('unused', $token('by-unused-payload'))),
);
$serialized = strlen((string) json_encode($plan));
AssetConsumers::unreferencedImages(array('diagnostics' => array()) + $plan);

$before = memory_get_usage();
memory_reset_peak_usage();
$unreferenced = array_keys(AssetConsumers::unreferencedImages($plan) ?? array());
$used = memory_get_peak_usage() - $before;

sort($unreferenced);
$assert(array('by-unused-payload', 'open-token', 'partial-target', 'unused') === $unreferenced, 'Unreferenced images: ' . json_encode($unreferenced));
// The scan needs about one serialized copy of the plan; a list of its quoted
// strings takes tens of times them.
$assert($used < 8 * $serialized, sprintf('Scanning a %d-byte plan for image references allocated %d bytes.', $serialized, $used));
echo sprintf("unreferenced image scan memory passed (%.1fx)\n", $used / $serialized);
