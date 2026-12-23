<?php
declare(strict_types=1);

// The editor offers a site owner a design scale, not an inventory of every
// value the source paints: at most DesignSystem::PRIMARY_COLORS colours and
// MAX_FONT_SIZES font sizes, however many one-off values the pages carry.
// Nothing repaints: a value without room stays the exact literal on its
// block, and a tint or shade of a palette colour still follows that colour,
// through a custom property outside the colour picker.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$chips = array('#c0392b', '#27ae60', '#8e44ad', '#f39c12', '#16a085', '#2c3e50', '#d35400', '#7f8c8d', '#e84393', '#00a8ff', '#6b4226', '#b8e994', '#fad390', '#3c40c6', '#05c46b', '#808e9b');
$sizes = array(11, 13, 15, 18, 21, 25, 29, 33, 38, 44, 51);
$html = '<!doctype html><html><head><style>
body{margin:0;background:#fff;color:#111;font-family:sans-serif;font-size:16px}
</style></head><body><main>
<p>' . str_repeat('Body copy in the main text colour. ', 40) . '</p>';
foreach ($chips as $i => $color) $html .= '<div style="background-color:' . $color . ';padding:8px"><p>Chip ' . $i . ' copy.</p></div>';
foreach ($sizes as $size) $html .= '<p style="font-size:' . $size . 'px">Size ' . $size . ' copy.</p>';
$html .= '<div style="background-color:#fdfbf2;padding:24px"><p>Shade panel.</p></div>
<div style="background-color:rgba(255,255,255,.4);padding:24px"><p>Tint panel.</p></div>
</main></body></html>';

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$settings = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $settings = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['settings'];
}
$palette = array_column($settings['color']['palette'], 'color', 'slug');
$scale = array_column($settings['typography']['fontSizes'], 'size', 'slug');
$assert(DesignSystem::PRIMARY_COLORS === count($palette), 'The palette is bounded (' . count($palette) . ').');
$assert(DesignSystem::MAX_FONT_SIZES === count($scale), 'The type scale is bounded (' . count($scale) . ').');
$assert('#ffffff' === ($palette['base'] ?? null), 'The page background stays in the palette (' . json_encode($palette) . ').');
$assert(array() === array_filter($palette, static fn(string $color): bool => str_contains($color, 'var(')), 'Derived tints and shades yield to plain colours (' . json_encode($palette) . ').');

$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$custom = $settings['custom']['color'] ?? array();

// The style each source wrapper or paragraph renders: its inline declaration,
// or the value of the preset class it carries.
$rendered = static function (string $text, string $property) use ($markup, $palette, $scale): string {
    $element = 'font-size' === $property ? '<p[^>]*>' : '<div[^>]*>\s*(?:<div[^>]*>\s*)*(?:<!-- wp:paragraph(?:(?!-->).)*-->\s*)?<p[^>]*>';
    if (1 !== preg_match('/' . $element . preg_quote($text, '/') . '/', $markup, $match)) return 'missing: ' . $text;
    if (1 === preg_match('/(?<![\w-])' . $property . ':([^;"]+)/', $match[0], $style)) $value = $style[1];
    elseif (1 === preg_match('/has-([a-z0-9-]+)-' . $property . '/', $match[0], $class)) $value = 'var(--wp--preset--' . ('font-size' === $property ? $property : 'color') . '--' . $class[1] . ')';
    else return 'unstyled: ' . $match[0];
    if (1 === preg_match('/^var\(--wp--preset--(?:color|font-size)--([a-z0-9-]+)\)$/', $value, $token)) return ($palette + $scale)[$token[1]] ?? 'undefined: ' . $value;
    return $value;
};
foreach ($chips as $i => $color) {
    $value = $rendered('Chip ' . $i . ' copy.', 'background-color');
    $assert($color === CssColor::hex($value), 'Chip ' . $i . ' paints ' . $color . ' exactly (' . $value . ').');
}
foreach ($sizes as $size) {
    $value = $rendered('Size ' . $size . ' copy.', 'font-size');
    $px = str_ends_with($value, 'rem') ? 16 * (float) $value : (float) $value;
    $assert(abs($size - $px) < 0.01, 'Size ' . $size . ' renders exactly (' . $value . ').');
}

// A palette edit to `base` still reaches the shade and the tint.
foreach (array('Shade panel.' => 'rgb(from var(--wp--preset--color--base) calc(r - 2) calc(g - 4) calc(b - 13))', 'Tint panel.' => 'color-mix(in srgb, var(--wp--preset--color--base) 40%, transparent)') as $text => $derivation) {
    $value = $rendered($text, 'background-color');
    $assert(1 === preg_match('/^var\(--wp--custom--color--([a-z0-9-]+)\)$/', $value, $token), $text . ' reads a custom property (' . $value . ').');
    $assert($derivation === ($custom[$token[1]] ?? null), $text . ' derives from base (' . json_encode($custom) . ').');
    $assert(str_contains(str_replace('\\u002d', '-', $markup), '"background":"' . $value . '"'), $text . ' keeps attribute and markup in step.');
}
$assert(1 !== preg_match('/has-base-(?:shade|alpha)-/', $markup), 'No block names a preset class the theme does not define.');

// A tint of a colour the palette drops follows nothing: it stays a literal.
$many = array_map(static fn(int $i): array => array('slug' => 'accent-' . $i, 'name' => 'Accent ' . $i, 'color' => sprintf('#%02x0000', $i), 'role' => 'accent', 'weight' => 1), range(1, 13));
foreach (array(1, 13) as $i) $many[] = array('slug' => 'accent-' . $i . '-alpha-40', 'name' => 'Tint ' . $i, 'color' => 'color-mix(in srgb, var(--wp--preset--color--accent-' . $i . ') 40%, transparent)', 'role' => 'tint', 'weight' => 0);
$system = (new ReflectionClass(DesignSystem::class))->newInstanceWithoutConstructor();
(new ReflectionMethod(DesignSystem::class, '__construct'))->invoke($system, $many, array(), array(), array(), array(), array(), array(), 16.0, 1);
$bounded = $system->withinOwnerScale();
$assert(array('accent-1-alpha-40') === array_keys($bounded->derivedColors), 'Only tints of palette colours are derived (' . json_encode($bounded->derivedColors) . ').');
$assert('accent-1-alpha-40' === $bounded->derivedColorSlug('rgba(1,0,0,.4)') && null === $bounded->derivedColorSlug('rgba(13,0,0,.4)'), 'A tint of a dropped colour binds to nothing.');

echo "Owner design scale passed.\n";
