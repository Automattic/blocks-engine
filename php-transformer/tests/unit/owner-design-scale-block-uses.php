<?php
declare(strict_types=1);

// Past DesignSystem::PRIMARY_COLORS and MAX_FONT_SIZES something has to give
// up its place in the owner's scale. A value blocks carry keeps it over one
// that only stylesheets paint, however much area that one covers: without a
// preset the block's value becomes a literal, while the stylesheet's paint
// never named one. Role colours and the body size always stay, and a site
// within the bounds is untouched.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Large areas only stylesheets paint: colours and sizes set by context rules.
$painted = array('#c0392b', '#27ae60', '#8e44ad', '#f39c12', '#16a085', '#2c3e50', '#d35400', '#7f8c8d', '#e84393', '#00a8ff', '#6b4226', '#3c40c6', '#808e9b');
$sizes = array(12, 14, 18, 21, 25, 29, 33, 38, 44);
$css = 'body{margin:0;background:#f8f1e7;color:#111;font-family:sans-serif;font-size:16px}';
$html = '<p>' . str_repeat('Body copy in the main text colour. ', 200) . '</p>';
foreach ($painted as $i => $color) {
    $css .= '.zone-' . $i . ' em{color:' . $color . '}';
    $html .= '<div class="zone-' . $i . '"><p>Plain words, then <em>' . str_repeat('painted copy ', 60 - $i) . '</em>.</p></div>';
}
foreach ($sizes as $i => $size) {
    $css .= '.step-' . $i . ' em{font-size:' . $size . 'px}';
    $html .= '<div class="step-' . $i . '"><p>Plain words, then <em>' . str_repeat('sized copy ', 60 - $i) . '</em>.</p></div>';
}
// Small values blocks carry.
$html .= '<p style="color:#fff">White one.</p><p style="color:#fff">White two.</p><p style="font-size:15px">Fifteen.</p>';

$compile = static function (string $css, string $html): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $html . '</main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    return array($plan['theme']['design_system'], implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup')));
};
[$system, $markup] = $compile($css, $html);
$palette = array_column($system['palette'], 'color', 'slug');
$scale = array_column($system['font_sizes'], 'size', 'slug');
$assert(DesignSystem::PRIMARY_COLORS === count($palette) && DesignSystem::MAX_FONT_SIZES === count($scale), 'The scale stays bounded (' . count($palette) . ' colours, ' . count($scale) . ' sizes).');
$assert(in_array('#ffffff', $palette, true), 'A colour blocks carry keeps a slot (' . json_encode($palette) . ').');
$assert(!str_contains($markup, '"text":"#fff"'), 'No block keeps that colour as a literal.');
$assert(in_array('15px', $scale, true), 'A size a block carries keeps a slot (' . json_encode($scale) . ').');
$assert(!str_contains($markup, '"fontSize":"15px"'), 'No block keeps that size as a literal.');
$assert('#f8f1e7' === ($palette['base'] ?? null) && '#111111' === ($palette['contrast'] ?? null) && isset($palette['primary'], $palette['secondary']), 'Role colours stay (' . json_encode($palette) . ').');
$assert('1rem' === ($scale['medium'] ?? null) || '16px' === ($scale['medium'] ?? null), 'The body size stays (' . json_encode($scale) . ').');
$assert($compile($css, $html)[0] === $system, 'The same source gives the same scale.');

// Between sizes blocks carry, the one on many small blocks keeps its slot
// over one on a single block with far more text.
$repeated = '<p>' . str_repeat('Body copy in the main text colour. ', 200) . '</p>';
foreach (array(20, 23, 26, 29, 32, 35, 38, 41) as $i => $px) $repeated .= '<p style="font-size:' . $px . 'px">' . str_repeat('Large copy ', 60 - $i) . '</p>';
$repeated .= str_repeat('<p style="font-size:7px">Fine print.</p>', 5) . str_repeat('<p style="font-size:5px"><span>&#8203;</span></p>', 9);
[$system, $markup] = $compile('body{margin:0;font-family:sans-serif;font-size:16px}', $repeated);
$scale = array_column($system['font_sizes'], 'size', 'slug');
$assert(DesignSystem::MAX_FONT_SIZES === count($scale) && in_array('7px', $scale, true) && isset($scale['medium']), 'The most used size keeps a slot (' . json_encode($scale) . ').');
$assert(!in_array('5px', $scale, true) && str_contains($markup, 'font-size:5px'), 'The size of blank lines takes no slot (' . json_encode($scale) . ').');
$assert(!str_contains($markup, 'font-size:7px'), 'Every block with the most used size reads its preset.');
$assert(str_contains($markup, 'font-size:23px') && !in_array('23px', $scale, true), 'A size without room renders as the literal it was.');

// The ranking itself, on constructed presets.
$system = static function (array $colors, array $fontSizes = array()): DesignSystem {
    $instance = (new ReflectionClass(DesignSystem::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(DesignSystem::class, '__construct'))->invoke($instance, $colors, $fontSizes, array(), array(), array(), array(), array(), 16.0, 1);
    return $instance;
};
$color = static fn(string $slug, string $value, int $weight): array => array('slug' => $slug, 'name' => $slug, 'color' => $value, 'role' => (string) preg_replace('/-\d+$/', '', $slug), 'weight' => $weight);
$block = static fn(array $style): string => '<!-- wp:paragraph ' . json_encode(array('style' => $style), JSON_UNESCAPED_SLASHES) . ' --><p>Copy</p><!-- /wp:paragraph -->';
$colors = array($color('base', '#ffffff', 100), $color('contrast', '#000000', 90), $color('primary', '#0000ff', 2), $color('secondary', '#00ff00', 1));
foreach (range(1, 12) as $i) $colors[] = $color('accent-' . $i, sprintf('#%02x0000', 16 * $i), 60 - $i);
$tint = $color('accent-12-alpha-40', 'color-mix(in srgb, var(--wp--preset--color--accent-12) 40%, transparent)', 0);
$slugs = static fn(DesignSystem $system): array => array_column($system->colors, 'slug');

$carried = array($block(array('color' => array('text' => '#a00000', 'background' => '#b00000'))), $block(array('border' => array('top' => array('color' => 'var(--edge)')))), $block(array('color' => array('background' => 'rgba(192,0,0,.4)'))));
$usage = array('index.html' => array('root_design_tokens' => array('--edge' => '#900000')));
$bounded = $system(array_merge($colors, array($tint)))->withinOwnerScale($carried, $usage);
$expected = array('base', 'contrast', 'primary', 'secondary', 'accent-1', 'accent-2', 'accent-3', 'accent-4', 'accent-9', 'accent-10', 'accent-11', 'accent-12');
$assert($expected === $slugs($bounded), 'Roles, then colours blocks use, then weight decide; order and slugs are kept (' . json_encode($slugs($bounded)) . ').');
$assert(array('accent-12-alpha-40') === array_keys($bounded->derivedColors), 'A tint a block paints keeps the colour it follows (' . json_encode($bounded->derivedColors) . ').');
$assert($expected === $slugs($system(array_merge($colors, array($tint)))->withinOwnerScale(array_reverse($carried), $usage)), 'Document order does not decide.');
$every = array_map(static fn(int $i): string => $block(array('color' => array('text' => sprintf('#%02x0000', 16 * $i)))), range(1, 12));
$assert(array('base', 'contrast', 'primary', 'secondary') === array_slice($slugs($system($colors)->withinOwnerScale($every)), 0, 4), 'Unused role colours outrank used accents.');
$small = $system(array_slice($colors, 0, DesignSystem::PRIMARY_COLORS), array(array('slug' => 'medium', 'name' => 'Medium', 'size' => '16px', 'px' => 16.0, 'weight' => 1)));
$assert($small === $small->withinOwnerScale($carried, $usage), 'A scale within the bounds is untouched.');

echo "Owner design scale block uses passed.\n";
