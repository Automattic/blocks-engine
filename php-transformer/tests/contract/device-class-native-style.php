<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetCascade;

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
// A phone class that only makes the title smaller restates its family, which stays a setting of the block.
$titled = static function (string $phoneFamily): string {
    $classes = htmlspecialchars('{"desktop":"title","mobile":"title title--sm"}', ENT_QUOTES);
    $page = static fn (string $name, string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $name . '</title><link rel="stylesheet" href="site.css"></head><body><main><h1' . $title . '>' . $name . '</h1><p>Fresh bread every morning</p><p>Cakes to order</p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Bakery', ''),
        'menu.html' => $page('Menu', ''),
        'cakes.html' => $page('Cakes', ' class="title" data-blocks-engine-capture-device-class="' . $classes . '"'),
        'site.css' => 'body{font-family:Inter,sans-serif}h1{font-family:Lora,serif}.title{font-family:Pacifico,cursive;font-size:40px}.title.title--sm,.note.title--sm{font-family:' . $phoneFamily . ';font-size:24px}',
    )))->toWordPressSitePlanView()['wordpress_site_plan'];
    preg_match('/<!-- wp:heading (\{[^\n]*?\}) -->\s*<h1[^>]*>Cakes/', implode("\n", array_column($plan['pages'], 'canonical_block_markup')), $match);
    return (string) (json_decode($match[1] ?? '{}', true)['fontFamily'] ?? '');
};
$assert('' !== $titled('Pacifico,cursive'), 'A family both devices state is a preset of the block.');
$assert('' === $titled('Inter,sans-serif'), 'A family only the desktop states stays in the stylesheet.');
// The engine writes equal rules as one `:is(…)` compound; each alternative is a rule of its own.
$cascade = new PresetCascade(array());
$cascade->indexRule(':where(html) :is(.text.title,.text.note)', 'font-family:var(--title)');
$cascade->indexRule(':where(html) :is(.text.title--sm.title,.text.title--sm.note)', 'font-family:var(--title)');
$devices = '{"desktop":"text title","mobile":"text title title--sm"}';
$assert($cascade->devicesShareFamily($devices), 'Grouped rules that state one family share it.');
$cascade->indexRule('.text.title--sm:not(.plain)', 'font-family:var(--other)');
$assert(!$cascade->devicesShareFamily($devices), 'Another family on the phone is not shared.');
echo "Device class native style: values of swapped classes stay in the stylesheet.\n";
