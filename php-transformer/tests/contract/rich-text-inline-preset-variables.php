<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
        . '<p>Body copy establishes the presets.</p><p>More body copy establishes the presets.</p>'
        . '<p>Before <span class="author-text" data-note="keep" style="color:rgb(47, 46, 46);font-family:Example Light, Example, sans-serif">inline span</span> after.</p>'
        . '<h2>Before <mark class="author-text" data-note="keep" style="--blocks-engine-richtext-marker:neutral-marker;color:rgb(47, 46, 46);font-family:Example Light, Example, sans-serif">inline mark</mark> after.</h2>'
        . '</main></body></html>',
    'site.css' => 'body{color:#2f2e2e;background:#fff;font-family:Example Light,Example,sans-serif;font-size:16px}h2{font-size:32px}',
)))->toArray()['source_reports']['wordpress_site_plan'];

$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$colors = array_column($theme['settings']['color']['palette'], 'color', 'slug');
$families = array_column($theme['settings']['typography']['fontFamilies'], 'fontFamily', 'slug');
$color = array_search('#2f2e2e', $colors, true);
$normalizeFamily = static fn(string $value): string => strtolower((string) preg_replace('/\s*,\s*/', ',', trim($value)));
$family = array_search('example light,example,sans-serif', array_map($normalizeFamily, $families), true);
$assert(is_string($color) && is_string($family), 'The source emits matching colour and font-family presets.');
$markup = $plan['pages'][0]['canonical_block_markup'];
$assert(2 === preg_match_all('/<(?:span|mark)\b[^>]*data-note="keep"[^>]*>/', $markup, $tags), 'Both authored inline elements retain their data attributes.');
foreach ($tags[0] as $tag) {
    $assert(str_contains($tag, 'author-text'), 'Author classes survive binding.');
    $assert(str_contains($tag, 'color:var(--wp--preset--color--' . $color . ')'), 'Attributed rich text reads the colour preset inline: ' . $tag);
    $assert(str_contains($tag, 'font-family:var(--wp--preset--font-family--' . $family . ')'), 'Attributed rich text reads the font-family preset inline: ' . $tag);
    // Resolve the emitted variables against theme.json: the initial rendered
    // values are the original colour and stack, including comma normalization.
    $assert('#2f2e2e' === $colors[$color] && 'example light,example,sans-serif' === $normalizeFamily($families[$family]), 'Binding preserves the values before a Global Styles restyle.');
}
$assert(str_contains($markup, '--blocks-engine-richtext-marker:'), 'Conversion rich-text markers survive binding.');
$runtime = new Runtime();
$assert($markup === $runtime->serializeBlocks($runtime->parseBlocks($markup)), 'Rich-text attributes round-trip without changing stored markup.');
$assert('pass' === $runtime->validateBlockSerialization($markup)['status'], 'Stored markup equals the blocks save output.');

// A tag reset gives every generated mark `background:0 0`, which paints
// nothing and must not keep the author's colour out of the palette. The colour
// may come through a custom property, as long as it has one value.
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
        . '<p>Body copy establishes the presets.</p><p>More body copy establishes the presets.</p>'
        . '<h2 class="title"><span style="font-size:39px"><span class="ink"><span style="font-weight:bold">Resting</span></span></span></h2>'
        . '<h2 class="title"><span class="live">Stateful</span> rest</h2>'
        . '<h2 class="title"><span class="narrow">Responsive</span> rest</h2>'
        . '<h2 class="title"><span class="themed">Themed</span> rest</h2>'
        . '<h2 class="title"><span class="ink boxed">Painted</span> rest</h2>'
        . '<p class="dark">Dark copy</p>'
        . '</main></body></html>',
    'site.css' => 'h2,span{background:0 0;border:0;margin:0;padding:0}:root{--ink:64,54,47;--theme:64,54,47}.dark{--theme:255,255,255}'
        . 'body{color:#40362f;background:#fff;font-family:Arial,sans-serif;font-size:16px}.title{color:#f6f0e5}'
        . '.ink,.live,.narrow{color:rgb(var(--ink))}.live:hover{color:#c00}@media (max-width:600px){.narrow{color:#c00}}'
        . '.themed{color:rgb(var(--theme))}.boxed{background:#eee}',
)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = $plan['pages'][0]['canonical_block_markup'];
$mark = static function (string $text) use ($markup): string {
    if (1 !== preg_match('/(<mark\b[^>]*>)(?:<mark\b[^>]*>)*' . $text . '</', $markup, $match)) throw new RuntimeException("Inline text $text is missing: $markup");
    return $match[1];
};
$assert(str_contains($mark('Resting'), 'has-inline-color has-contrast-color ink') && !str_contains($mark('Resting'), 'var(--ink)'), 'A reset mark takes its palette colour as the text-colour format: ' . $mark('Resting'));
$assert(str_contains($mark('Stateful'), ';color:var(--wp--preset--color--contrast)') && !str_contains($mark('Stateful'), 'has-contrast-color'), 'A colour with a state rule binds in its inline slot, never as an !important class: ' . $mark('Stateful'));
$assert(!str_contains($mark('Responsive'), '--wp--preset--color--') && !str_contains($mark('Responsive'), 'has-contrast-color'), 'A colour another width changes stays with its rules: ' . $mark('Responsive'));
$assert(str_contains($mark('Themed'), 'color:rgb(var(--theme))'), 'A custom property with a second value stays as authored: ' . $mark('Themed'));
$assert(str_contains($mark('Painted'), 'background-color:#eee') || str_contains($mark('Painted'), 'background:#eee'), 'A background that paints is kept: ' . $mark('Painted'));
$assert('pass' === $runtime->validateBlockSerialization($markup)['status'], 'Reset marks still equal the blocks save output.');

// A device capture has one stylesheet set per device and activates one of them.
// A root custom property they all set to one value is as good as unconditional;
// a class or property the devices colour differently keeps the author's value.
$devices = static function (string $desktop, string $mobile): string {
    $link = static fn (string $file, string $devices): string => '<link rel="stylesheet" href="' . $file . '" media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">';
    $shared = 'h2,span{background:0 0;border:0;margin:0;padding:0}body{color:#40362f;background:#fff;font-family:Arial,sans-serif;font-size:16px}.title{color:#f6f0e5}';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><script data-blocks-engine-capture-device-selection>1</script>' . $link('mobile.css', 'mobile') . $link('desktop.css', 'desktop tablet')
            . '</head><body><main><p>Body copy establishes the presets.</p><p>More body copy establishes the presets.</p><h2 class="title"><span class="ink">Resting</span> rest</h2></main></body></html>',
        'desktop.css' => $shared . $desktop,
        'mobile.css' => $shared . $mobile,
    )))->toArray()['source_reports']['wordpress_site_plan'];
    if (1 !== preg_match('/<mark\b[^>]*>(?=Resting<)/', $plan['pages'][0]['canonical_block_markup'], $match)) throw new RuntimeException('The device document lost its inline text.');
    return $match[0];
};
$rules = ':root{--ink:64,54,47}.ink{color:rgb(var(--ink))}';
$assert(str_contains($devices($rules, $rules), 'has-contrast-color'), 'A property every device sets alike resolves to its palette colour.');
foreach (array('another value' => ':root{--ink:200,0,0}.ink{color:rgb(var(--ink))}', 'no value' => '.ink{color:rgb(var(--ink))}', 'another rule' => ':root{--ink:64,54,47}.ink{color:#c00}') as $case => $mobile) {
    $assert(str_contains($devices($rules, $mobile), 'color:rgb(var(--ink))'), "A device with $case keeps the colour as authored.");
}

echo "Rich-text inline preset variables contract passed.\n";
