<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Text and link styles only a class paints: the block or the theme states
// them, so changing them in the editor has an effect.
$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};
$css = '@font-face{font-family:Brand;src:url(brand.woff2) format("woff2")}@font-face{font-family:Display;src:url(display.woff2) format("woff2")}'
    . 'body{font-family:Brand,sans-serif;font-size:16px;color:#222;background:#fff}'
    . 'a{color:#123456;text-decoration:underline}.legal-link{color:#123456}.legal-link:hover{text-decoration:none}'
    . '.mixed-link{color:#123456}.promo .mixed-link{color:#aa0000}'
    . '.lead-title{font-family:Display,serif;font-size:40px;color:#222}@media (max-width:767px){.lead-title{font-family:Display,serif;font-size:28px}}'
    . '.swap-title{font-family:Display,serif;font-size:30px}@media (max-width:767px){.swap-title{font-family:Brand,sans-serif}}'
    . '.stat-note{color:#8d99b6;font-size:14px}.step-title{color:#0c4a3f;font-size:20px}'
    . '.tab-note{color:#94a3b8}.tab.is-active .tab-note{color:#0152db}.tab:hover .tab-note{color:#0152db}';
$page = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><main>' . $body
    . '</main><footer><p><a class="legal-link" href="/terms/">Terms</a> 2024 Example</p></footer></body></html>';
$files = array('site.css' => $css, 'brand.woff2' => 'wOF2', 'display.woff2' => 'wOF2');
$files['index.html'] = $page('Home', '<h1 class="lead-title">Welcome</h1><h2 class="swap-title">Swap</h2><p>Plain words on a page.</p><p class="stat-note">Since 2010</p><h3 class="step-title">Apply</h3><div class="tab is-active"><p class="tab-note">One</p></div><div class="tab"><p class="tab-note">Two</p></div><p>Read <a class="mixed-link" href="/terms/">this</a></p><div class="promo"><p>Or <a class="mixed-link" href="/terms/">that</a></p></div>');
$files['terms/index.html'] = $page('Terms', '<h1 class="lead-title">Terms</h1><p>Plain words on a page.</p><p class="stat-note">Since 2011</p><h3 class="step-title">Agree</h3>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$styles = '';
$theme = array();
foreach ($plan['writes'] as $write) {
    $data = (string) ($write['payload']['data'] ?? '');
    if (str_ends_with($write['target_path'], '.css')) $styles .= $data;
    if ('theme.json' === $write['target_path']) $theme = json_decode($data, true);
}
$home = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];
$block = static function (string $text) use ($home): array {
    preg_match('/<!-- wp:(?:paragraph|heading) (\{(?:(?!-->).)*\}) -->\s*<(?:p|h\d)([^>]*)>' . $text . '</s', $home, $match);
    return array(json_decode($match[1] ?? '[]', true), $match[2] ?? '');
};
$rules = static function (string $class) use ($styles): string {
    preg_match_all('/[^{}]*\.' . $class . '(?![\w-])[^{}]*\{[^{}]*\}/', $styles, $match);
    return implode("\n", $match[0]);
};

// A colour the palette does not name.
foreach (array('Since 2010' => '#8d99b6', 'Apply' => '#0c4a3f') as $text => $color) {
    [$attributes, $tag] = $block($text);
    $stated = $attributes['style']['color']['text'] ?? $attributes['textColor'] ?? null;
    $assert(null !== $stated && str_contains($tag, 'has-text-color'), "$text states its class colour $color on its block: " . json_encode($attributes));
}
foreach (array('One', 'Two') as $text) {
    [$attributes] = $block($text);
    $assert(!isset($attributes['style']['color']['text'], $attributes['textColor']) && !isset($attributes['style']['color']['text']) && !isset($attributes['textColor']), "$text keeps the colour its state changes in the stylesheet: " . json_encode($attributes));
}

// A media rule that repeats the resting family.
$families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
$assert(str_contains((string) ($families[$block('Welcome')[0]['fontFamily'] ?? ''] ?? ''), 'Display'), 'A heading whose phone rule repeats its font names that font: ' . json_encode($block('Welcome')[0]));
$assert(!isset($block('Swap')[0]['fontFamily']), 'A heading whose phone rule changes its font does not: ' . json_encode($block('Swap')[0]));

// A link class that repeats the theme's link colour.
$assert(isset($theme['styles']['elements']['link']['color']['text']), 'The theme states the link colour: ' . json_encode($theme['styles']['elements'] ?? null));
$assert(1 !== preg_match('/[{;]color:/', $rules('legal-link')), 'A link class that repeats the link colour leaves it to the theme: ' . $rules('legal-link'));
$assert(1 === preg_match('/[{;]color:[^}]*(?:123456|--wp--)/', $rules('mixed-link')), 'A class another rule recolours keeps its own: ' . $rules('mixed-link'));

if (array() !== $failures) throw new RuntimeException("\n- " . implode("\n- ", $failures));
echo "Class-stated text style ownership passed\n";
