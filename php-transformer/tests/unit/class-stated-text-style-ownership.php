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
    . '.mixed-link{color:#123456}.warn{color:#aa0000}.promo .legal-link{color:#aa0000}'
    . '.lead-title{font-family:Display,serif;font-size:40px;color:#222}@media (max-width:767px){.lead-title{font-family:Display,serif;font-size:28px}}'
    . '.swap-title{font-family:Display,serif;font-size:30px}@media (max-width:767px){.swap-title{font-family:Brand,sans-serif}}'
    . '.stat-note{color:#8d99b6;font-size:14px}.step-title{color:#0c4a3f;font-size:20px}'
    . '.card-link{display:flex;gap:8px;padding:8px;font-family:Brand,sans-serif;color:#222;text-decoration:none}.card-link .side-note{font-family:Display,serif}'
    . '.cta{display:flex;justify-content:center;transition:all .3s;padding:12px 20px;background-color:#0c3b8f;color:#fff;border-radius:4px;text-decoration:none}.text-cta{display:flex;padding:0;background-color:transparent;color:#222;font-weight:600;text-decoration:none;transition:all .3s}.serif-box{font-family:Display,serif}'
    . '.dim-note{color:#7d8590!important}.fade-note{color:#6f7f5f!important}@media (max-width:767px){.dim-note{color:#333}.fade-note{color:#5f4f3f!important}}'
    . '.tab-note{color:#94a3b8}.tab.is-active .tab-note{color:#0152db}.tab:hover .tab-note{color:#0152db}';
// More repeated colours than a palette names, so a rare one has no token.
$swatches = '';
foreach (array('b01e1e', '1eb05a', 'b0961e', '7a1eb0', '1e9ab0', 'b01e84', '5c7a00', 'e06010', '3a2f7d', '00695c', '8d6e63', 'c0ca33') as $index => $hex) {
    $css .= ".swatch-$index{color:#$hex}.panel-$index{background-color:#$hex}";
    $swatches .= str_repeat("<div class=\"panel-$index\"><p class=\"swatch-$index\">Swatch</p></div>", 4);
}
$page = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><main>' . $body
    . '</main><footer><p><a class="legal-link" href="/terms/">Terms</a> 2024 Example</p></footer></body></html>';
$files = array('site.css' => $css, 'brand.woff2' => 'wOF2', 'display.woff2' => 'wOF2');
$files['index.html'] = $page('Home', '<h1 class="lead-title">Welcome</h1><h2 class="swap-title">Swap</h2><p>Plain words on a page.</p><p class="stat-note">Since 2010</p><p class="dim-note">Twenty pack</p><p class="fade-note">Forty pack</p><h3 class="step-title">Apply</h3><div class="tab is-active"><p class="tab-note">One</p></div><div class="tab"><p class="tab-note">Two</p></div><p>Read <a class="mixed-link" href="/terms/">this</a></p><p>Or <a class="warn mixed-link" href="/terms/">that</a></p><div class="promo"><p>See <a class="legal-link" href="/terms/">those</a></p></div><div class="serif-box"><p>Serif words</p><a class="card-link" href="/terms/"><div>Careers</div><div class="side-note">Now</div></a></div><div><a class="cta" href="/terms/">Join</a></div><div><a class="cta" href="/terms/">Start</a></div><div><a class="text-cta" href="/terms/">Later</a></div>' . $swatches);
$files['terms/index.html'] = $page('Terms', '<h1 class="lead-title">Terms</h1><p>Plain words on a page.</p><h3>Agree</h3>' . $swatches);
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

// An `!important` class colour is stated too, and its rule yields to the block's
// own colour. A plain phone rule never beats it; an important one that does keeps the colour with its class.
[$attributes, $tag] = $block('Twenty pack');
$assert('#7d8590' === ($attributes['style']['color']['text'] ?? null) && str_contains($tag, 'has-text-color') && str_contains($tag, 'color:#7d8590'), 'An important class colour is stated on its block: ' . json_encode($attributes));
$assert(1 === preg_match('/\.dim-note[^{}]*:not\(\.has-text-color\)[^{}]*\{[^{}]*color:[^{}]*!important/', $rules('dim-note')) || !str_contains($rules('dim-note'), '!important'), 'and its rule yields to that colour: ' . $rules('dim-note'));
$assert(!isset($block('Forty pack')[0]['style']['color']['text']), 'An important colour another width changes stays in the stylesheet: ' . json_encode($block('Forty pack')[0]));

// A media rule that repeats the resting family.
$families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
$assert(str_contains((string) ($families[$block('Welcome')[0]['fontFamily'] ?? ''] ?? ''), 'Display'), 'A heading whose phone rule repeats its font names that font: ' . json_encode($block('Welcome')[0]));
$assert(!isset($block('Swap')[0]['fontFamily']), 'A heading whose phone rule changes its font does not: ' . json_encode($block('Swap')[0]));

// A link row whose class restates the body font inside a box with another one.
preg_match('/<!-- wp:group (\{[^>]*?"className":"card-link.*?\}) -->/s', $home, $match);
$row = json_decode($match[1] ?? '[]', true);
$assert(str_contains((string) ($families[$row['fontFamily'] ?? ''] ?? ''), 'Brand'), 'A link row states the font its class keeps: ' . json_encode($row));

// A button whose own rule stays in the stylesheet, over the button element.
preg_match('/<!-- wp:button (\{(?:(?!-->).)*\}) -->(?:(?!<!--).)*>Join</s', $home, $match);
$button = json_decode($match[1] ?? '[]', true);
$kept = preg_grep('/blocks-engine-control-[^{]*wp-block-button__link[^{]*\{[^}]*[{;]color:/', explode("\n", $rules('cta')));
$assert(array() !== $kept, 'The button rule keeps its colour in the stylesheet: ' . $rules('cta'));
$palette = array_column($theme['settings']['color']['palette'], 'color', 'slug');
$stated = $button['textColor'] ?? str_replace('var:preset|color|', '', $button['style']['color']['text'] ?? '');
$assert('#ffffff' === ($palette[$stated] ?? null), 'so the button states its text colour: ' . json_encode($button));

// A link class that repeats the theme's link colour.
$assert(isset($theme['styles']['elements']['link']['color']['text']), 'The theme states the link colour: ' . json_encode($theme['styles']['elements'] ?? null));
$plain = implode("\n", preg_grep('/\.promo/', explode("\n", $rules('legal-link')), PREG_GREP_INVERT));
$assert(1 !== preg_match('/[{;]color:/', $plain), 'A link class that repeats the link colour leaves it to the theme: ' . $plain);
$assert(1 === preg_match('/[{;]color:/', $rules('legal-link')), 'and a stronger rule keeps recolouring it: ' . $rules('legal-link'));
$assert(1 === preg_match('/[{;]color:[^}]*(?:123456|--wp--)/', $rules('mixed-link')), 'A class another rule recolours keeps its own: ' . $rules('mixed-link'));


// Headings whose class overrides the bare rule's font: the theme states that
// font too, but the class keeps painting it, so the block has to own it.
$css = '@font-face{font-family:Brand;src:url(brand.woff2) format("woff2")}body{font-family:Brand,sans-serif;font-size:16px;color:#222;background:#fff}h3{font-family:Phantomhead;font-size:26px}.card-title{font-family:Brand,sans-serif;font-size:20px;font-weight:600}.article h3{font-family:Phantomhead}';
$cards = '<h1>Cards</h1><div><h3 class="card-title">First</h3><p>Words</p></div><div><h3 class="card-title">Second</h3><p>Words</p></div><div class="article"><h3>Third</h3></div>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('site.css' => $css, 'brand.woff2' => 'wOF2', 'index.html' => $page('Home', $cards), 'terms/index.html' => $page('Terms', $cards))))->toArray()['source_reports']['wordpress_site_plan'];
$home = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];
$styles = implode('', array_map(static fn(array $write): string => str_ends_with($write['target_path'], '.css') ? (string) ($write['payload']['data'] ?? '') : '', $plan['writes']));
$painted = 1 === preg_match('/\.card-title[^{}]*\{[^{}]*font-family/', $styles);
$assert($painted, 'The class keeps its font beside a rule that gives headings another: ' . $styles);
$assert(1 === preg_match('/<!-- wp:heading (\{(?:(?!-->).)*\}) -->\s*<h3[^>]*>First</s', $home, $match) && isset(json_decode($match[1], true)['fontFamily']), 'A heading whose class keeps the theme font states it on its block: ' . ($match[0] ?? $home));

if (array() !== $failures) throw new RuntimeException("\n- " . implode("\n- ", $failures));
echo "Class-stated text style ownership passed\n";
