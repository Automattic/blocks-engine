<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$fixture = require dirname(__DIR__) . '/fixtures/design-system/buttons.php';
$compile = static function (array $input): array {
    return (new ArtifactCompiler())->compile($input)->toArray()['source_reports']['wordpress_site_plan'];
};
$plan = $compile($fixture);
$theme = array();
$publishedMarkup = static fn(array $plan): string => implode('', array_column(array_merge($plan['pages'], $plan['template_parts'], $plan['templates']), 'canonical_block_markup'));
$markup = $publishedMarkup($plan);
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$button = $theme['styles']['elements']['button'] ?? array();
$assert('9px' === ($button['border']['radius'] ?? null), 'dominant button radius');
$spacing = array_column($theme['settings']['spacing']['spacingSizes'], 'size', 'slug');
$padding = $button['spacing']['padding'] ?? array();
foreach (array('top' => '13px', 'right' => '22px', 'bottom' => '13px', 'left' => '22px') as $side => $value) {
    $reference = $padding[$side] ?? '';
    $assert($value === ($spacing[substr($reference, strlen('var:preset|spacing|'))] ?? $reference), 'dominant button padding ' . $side);
}
$type = $button['typography'] ?? array();
foreach (array('fontWeight' => '600', 'textTransform' => 'uppercase', 'letterSpacing' => '.07em') as $key => $value) $assert($value === ($type[$key] ?? null), $key . ' belongs to the element');
foreach (array('fontSize' => 'font-size', 'fontFamily' => 'font-family') as $key => $preset) $assert(str_starts_with($type[$key] ?? '', 'var:preset|' . $preset . '|'), $key . ' uses a preset');
$assert('var:preset|color|primary' === ($button['color']['background'] ?? null), 'dominant fill uses primary');
$palette = array_column($theme['settings']['color']['palette'], 'color', 'slug');
$assert('#ffffff' === ($palette[substr($button['color']['text'], strlen('var:preset|color|'))] ?? null), 'white text uses the palette');
$sizes = array_column($theme['settings']['typography']['fontSizes'], 'size', 'slug');
$resolveSize = static function (string $size, array $presets): string {
    $slug = preg_replace('/^var:preset\|font-size\||^var\(--wp--preset--font-size--|\)$/', '', $size);
    return $presets[$slug] ?? $size;
};
$assert('14.72px' === ($sizes[substr($type['fontSize'], strlen('var:preset|font-size|'))] ?? null), 'button size belongs to the type scale');
preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $markup, $matches);
$assert(count($matches[1]) >= 6, 'public multi-route compiler emits native buttons');
$outline = $small = $primary = 0;
foreach ($matches[1] as $json) {
    $attributes = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $style = $attributes['style'] ?? array();
    $assert(!isset($style['border']['radius']), 'matching radius is not per-block');
    foreach (array('fontFamily', 'fontWeight', 'textTransform', 'letterSpacing') as $key) $assert(!isset($style['typography'][$key]), 'matching ' . $key . ' is not per-block');
    if (isset($style['typography']['fontSize'])) {
        ++$small;
        $size = $style['typography']['fontSize'];
        $resolvedSize = $resolveSize($size, $sizes);
        $assert('.84rem' === $resolvedSize || '13.44px' === $resolvedSize, 'small CTA keeps only its actual size');
        $assert(isset($style['spacing']['padding']), 'small CTA retains its different padding');
    } else {
        $assert(!isset($style['spacing']['padding']), 'matching padding is not per-block');
        $assert(!isset($attributes['fontSize']), 'matching size has no overriding preset class');
        if (str_contains($attributes['className'] ?? '', 'is-style-outline')) ++$outline;
        else {
            ++$primary;
            $assert(!isset($attributes['backgroundColor']) && !isset($style['color']['background']), 'primary fill follows the element');
        }
    }
}
$assert($outline > 0 && $small > 0 && $primary > 0, 'all three variants covered');
$reversed = $fixture;
$reversed['files'] = array_reverse($fixture['files'], true);
foreach ($compile($reversed)['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $assert($theme === json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR), 'route insertion order does not change the design system');
}
$input = $fixture;
// The close button owns its padding only on narrow screens, so the element
// padding would reach it everywhere else.
foreach ($input['files'] as &$html) $html = str_replace(array('</body>', '</style>'), array('<button class="close" aria-label="Close" style="font-size:1.2rem;border-radius:50%">✕</button></body>', '@media(max-width:600px){.close{padding:2px}}</style>'), $html);
unset($html);
$variationPlan = $compile($input);
$variationMarkup = $publishedMarkup($variationPlan);
foreach ($variationPlan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $variationTheme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$assert(!isset($variationTheme['styles']['elements']['button']['spacing']['padding']), 'icon control prevents element look');
$variations = $variationTheme['styles']['blocks']['core/button']['variations'] ?? array();
$assert(array() === $variations, 'partial ownership does not manufacture a complete variation');
preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $variationMarkup, $variantMatches);
$styled = $close = 0;
foreach ($variantMatches[1] as $json) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if ('50%' === ($attrs['style']['border']['radius'] ?? null)) {
        ++$close;
        $size = $attrs['style']['typography']['fontSize'] ?? '';
        $variationSizes = array_column($variationTheme['settings']['typography']['fontSizes'], 'size', 'slug');
        $resolvedSize = $resolveSize($size, $variationSizes);
        $assert('1.2rem' === $resolvedSize || '19.2px' === $resolvedSize, 'close keeps its own size');
    } else {
        ++$styled;
        $assert(isset($attrs['style']['spacing']['padding']), 'unowned padding remains local');
    }
}
$assert($styled > 0 && $close > 0, 'styled buttons and icon covered');
// Tied and viewport-dependent fields stay local; shared fields still vote.
foreach (array('tie', 'responsive', 'unstyled') as $case) {
    $input = $fixture;
    foreach ($input['files'] as &$html) {
        if ('tie' === $case) $html = str_replace(array('btn-primary hero-cta', '.btn-ghost{border:1px solid #fff;color:#fff}'), array('btn-ghost', '.btn-ghost{border:1px solid #fff;color:#fff;background:transparent}'), $html);
        if ('responsive' === $case) $html = str_replace('</style>', '@media(max-width:600px){.btn{font-size:1.1rem}}</style>', $html);
        if ('unstyled' === $case) $html = str_replace('</body>', '<button>Plain</button></body>', $html);
    }
    unset($html);
    $casePlan = $compile($input);
    // An unstyled <button> keeps its user-agent padding as its own, so the
    // element padding never reaches it and the shared padding still votes.
    if ('unstyled' === $case) $assert(1 === preg_match('/<button[^>]*style="padding-top:1px;padding-right:6px;padding-bottom:1px;padding-left:6px;[^"]*">Plain</', $publishedMarkup($casePlan)), 'unstyled: the plain button owns its user-agent padding');
    foreach ($casePlan['writes'] as $write) {
        if ('theme.json' !== $write['target_path']) continue;
        $negative = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
        $scale = array_column($negative['settings']['spacing']['spacingSizes'], 'size', 'slug');
        $actual = $negative['styles']['elements']['button']['spacing']['padding'] ?? array();
        foreach (array('top' => '13px', 'right' => '22px', 'bottom' => '13px', 'left' => '22px') as $side => $value) {
            $reference = $actual[$side] ?? '';
            $assert($value === ($scale[substr($reference, strlen('var:preset|spacing|'))] ?? $reference), $case . ': shared padding survives');
        }
        if ('responsive' === $case) $assert(!isset($negative['styles']['elements']['button']['typography']['fontSize']), 'responsive size stays local');
        $assert(!isset($negative['styles']['blocks']['core/button']['variations']), $case . ': no variation');
    }
}
// Buttons that get their height from a box, not from padding, state no padding
// an added button could use: the theme leaves it WordPress's own, and each
// source button keeps its zero.
$boxed = $fixture;
foreach ($boxed['files'] as &$html) $html = str_replace('padding:13px 22px', 'padding:0 22px;height:40px;line-height:40px', $html);
unset($html);
$boxedPlan = $compile($boxed);
$boxedButton = json_decode(array_column($boxedPlan['writes'], 'payload', 'target_path')['theme.json']['data'], true, 512, JSON_THROW_ON_ERROR)['styles']['elements']['button'] ?? array();
$assert('9px' === ($boxedButton['border']['radius'] ?? null) && !isset($boxedButton['spacing']['padding']), 'a zero-height padding is not the default of added buttons: ' . json_encode($boxedButton));
preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $publishedMarkup($boxedPlan), $boxedMatches);
$ownZero = 0;
foreach ($boxedMatches[1] as $json) {
    $own = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['style']['spacing']['padding']['top'] ?? null;
    $assert(null !== $own, 'a source button states its own padding: ' . $json);
    if (0.0 === (float) $own && str_starts_with($own, '0')) ++$ownZero;
}
$assert($ownZero >= 5, 'source buttons keep their zero padding');
echo "Dominant button element regression passed\n";
