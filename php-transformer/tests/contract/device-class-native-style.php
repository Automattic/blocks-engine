<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// The capture overlay swaps a shared element's classes per device. A value a
// class gives on one device only must stay in the stylesheet: written into the
// block it is inline style, which outranks the other device's class.
$classes = '{"desktop":"panel","mobile":"panel--sm"}';
$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Bakery</title><link rel="stylesheet" href="site.css"></head><body><main>'
    . '<div class="panel" data-blocks-engine-capture-device-class="' . htmlspecialchars($classes, ENT_QUOTES) . '"><p>Fresh bread</p><p>Every morning</p></div>'
    . '<div class="card"><p>Cakes</p><p>To order</p></div></main></body></html>';
$css = '.panel{padding:25px 0;margin:35px 0 60px}.panel--sm{padding:0 20px;margin:0}.card{padding:12px 8px}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toWordPressSitePlanView()['wordpress_site_plan'];
$markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
$group = static function (string $class) use ($markup, $assert): array {
    $assert(1 === preg_match('/<!-- wp:group (\{[^>]*"className":"' . $class . '[ "][^>]*\}) -->/', $markup, $match), $class . ' is a native group: ' . $markup);
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['style']['spacing'] ?? array();
};
$assert(array() === array_intersect_key($group('panel'), array('padding' => 1, 'margin' => 1)), 'Spacing only the desktop classes give stays out of the block: ' . $markup);
$assert(isset($group('card')['padding']), 'Spacing every device shares stays native: ' . $markup);
$styles = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(1 === preg_match('/\.panel[^{-]*\{[^}]*padding:\s*25px 0/', $styles) && 1 === preg_match('/\.panel--sm[^{]*\{[^}]*padding:\s*0 20px/', $styles), 'Each device keeps its own rule: ' . $styles);
echo "Device class native style: values of swapped classes stay in the stylesheet.\n";
