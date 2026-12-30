<?php
declare(strict_types=1);

// A context rule restating the root font (`.banner{font-family:var(--mono)}`,
// `.card .kicker{...}`, where --mono is the body font) pins its text to the
// imported font: a Global Styles font change never reaches it. When no other
// author font can sit between that text and body, the rule yields the font
// to Global Styles, keeping it only for elements that do not inherit fonts.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $css, string $markup = ''): array {
    $html = '<!doctype html><html><head><style>:root{--mono:"Helvetica Neue",Helvetica,Arial,sans-serif}'
        . 'body{font-family:var(--mono);color:#171717;background:#ede8e3}code{font-family:var(--mono)}' . $css . '</style></head>'
        . '<body><main><div class="banner"><p>Concept mockup</p></div><article class="card"><p class="kicker">This week</p><p>Run <code>npm test</code></p></article>' . $markup . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = null;
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    }
    return array(implode("\n", array_column($plan['assets'], 'content')), $theme);
};
// Selectors whose body declares font-family for every element they match.
$unconditionalFonts = static function (string $css, string $class): array {
    preg_match_all('/([^{}]*\.' . $class . '\b[^{}]*)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $pinned = array();
    foreach ($rules as [, $selector, $body]) {
        if (str_contains($body, 'font-family') && 1 !== preg_match('/:where\((?:h1|button)\b/', $selector)) $pinned[] = trim($selector);
    }
    return $pinned;
};

[$css, $theme] = $compile('.banner{color:#e8e2d8;background:#101010;font-family:var(--mono);letter-spacing:.2em}.card .kicker{color:#d9381c;font-family:var(--mono);text-transform:uppercase}');
$assert(is_array($theme) && 'var:preset|font-family|body' === ($theme['styles']['typography']['fontFamily'] ?? null), 'The body font is the root Global Styles default');
$assert(array() === $unconditionalFonts($css, 'banner'), 'A class restating the root font yields it to Global Styles: ' . json_encode($unconditionalFonts($css, 'banner')));
$assert(array() === $unconditionalFonts($css, 'kicker'), 'A context rule restating the root font yields it to Global Styles: ' . json_encode($unconditionalFonts($css, 'kicker')));
// No control carries the class, so no rule keeps the font for one.
$assert(!str_contains($css, 'textarea'), 'A class never on a form control states no font for one: ' . $css);
// A control carrying it renders its own font and keeps the class font; `code`
// already renders the root font through its own rule, which stays.
[$css] = $compile('.banner{color:#e8e2d8;background:#101010;font-family:var(--mono);letter-spacing:.2em}.card .kicker{color:#d9381c;font-family:var(--mono);text-transform:uppercase}', '<form method="post"><textarea class="banner" name="m"></textarea><button>Send</button></form>');
$assert(1 === preg_match('/\.banner:where\(([^)]*)\)[^{]*\{font-family:/', $css, $keepers) && !str_contains($keepers[1], 'h2') && str_contains($keepers[1], 'textarea') && !str_contains($keepers[1], 'code'), 'Only elements that would not inherit the font keep the class font: ' . ($keepers[1] ?? ''));
$assert(1 === preg_match('/(?:^|[}\s])code[^{]*\{font-family:/', $css), 'The rule giving code the root font stays');
$assert(str_contains($css, 'letter-spacing:.2em') && str_contains($css, 'text-transform:uppercase'), 'The rules keep their other declarations');

// Another author font could reach the text by inheritance: keep the rule.
[$css] = $compile('.banner{color:#e8e2d8;background:#101010;font-family:var(--mono)}.card .kicker{font-family:var(--mono)}main{font-family:Georgia,serif}');
$assert(array() !== $unconditionalFonts($css, 'kicker'), 'A context rule keeps the root font when another author font can be inherited');

// Generated content holds no blocks, in either pseudo-element spelling.
foreach (array(':after', '::after') as $pseudo) {
    [$css] = $compile('.card .kicker{font-family:var(--mono)}.banner' . $pseudo . '{content:"x";font-family:Icons}');
    $assert(array() === $unconditionalFonts($css, 'kicker'), "An icon font on $pseudo does not keep the class font: " . json_encode($unconditionalFonts($css, 'kicker')));
}

// Fonts that never meet an element stating the root font: an icon font on
// empty elements, a label's own font. The rules beside them yield, inside a
// width condition too, and so do the ones reaching a heading.
$icons = '.card .kicker{font-family:var(--mono)}@media (min-width:600px){.card .kicker{font-family:var(--mono);font-size:20px}}.fas{font-family:"Icon Free";font-weight:900}';
$iconPage = static function (string $css, string $markup, ?string &$delivered = null) use ($unconditionalFonts): array {
    $html = '<!doctype html><html><head><style>:root{--mono:"Helvetica Neue",Helvetica,Arial,sans-serif}body{font-family:var(--mono)}' . $css . '</style></head><body><main><h1>Hats</h1>' . $markup . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $delivered = implode("\n", array_column($plan['assets'], 'content'));
    return $unconditionalFonts($delivered, 'kicker');
};
$card = static fn(string $icon): string => '<article class="card"><p class="kicker">This week ' . $icon . '</p><h2 class="kicker">Offers</h2></article>';
$pinned = $iconPage($icons, $card('<i class="fas"></i>'));
$assert(array() === $pinned, 'An icon font on empty elements keeps no root font restatement: ' . json_encode($pinned));
$assert(array() !== $iconPage($icons, '<div class="fas">' . $card('') . '</div>'), 'The same font around the text keeps it');
$assert(array() !== $iconPage($icons . '.card:hover{font-family:"Icon Free"}', $card('<i class="fas"></i>')), 'The same font on a hovered ancestor keeps it');
$iconPage($icons . 'h2{font-family:Georgia,serif}', $card('<i class="fas"></i>') . '<h2>Other</h2><h2>Third</h2>', $css);
$assert(1 === preg_match('/\.kicker:where\(h2[,)][^{]*\{font-family:/', $css), 'A heading level with another element font keeps the root font: ' . $css);

// A page wrapper around all body content (a builder canvas) sets the font
// every text run renders; body only has a reset family. The wrapper's font is
// the root Global Styles font, and its class yields it even though other
// class fonts exist, since nothing else carries that class.
$wrapped = static function (string $extra = ''): array {
    $html = '<!doctype html><html><head><style>body{font-family:sans-serif;margin:0}.canvas{color:#50504e;font-family:arial}'
        . '.title{font-family:Georgia,serif}.label{font-family:"Courier New",monospace}</style></head>'
        . '<body><div class="canvas"><main><h2 class="title">Awards</h2><p>First paragraph of body text.</p><p class="label">Contact</p><p>Second paragraph of body text.</p>' . $extra . '</main></div></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = null;
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    }
    return array(implode("\n", array_column($plan['assets'], 'content')), $theme);
};
[$css, $theme] = $wrapped();
$families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
$root = str_replace('var:preset|font-family|', '', (string) ($theme['styles']['typography']['fontFamily'] ?? ''));
$assert('arial' === ($families[$root] ?? null), 'The page wrapper font is the root Global Styles default: ' . json_encode($theme['styles']['typography'] ?? null));
$assert(array() === $unconditionalFonts($css, 'canvas'), 'The page wrapper class yields the root font to Global Styles: ' . json_encode($unconditionalFonts($css, 'canvas')));
$assert(array() !== $unconditionalFonts($css, 'label'), 'Text with its own class font keeps it');
// The same class on an element inside the page could inherit another font.
[$css] = $wrapped('<div class="title"><p class="canvas">Nested</p></div>');
$assert(array() !== $unconditionalFonts($css, 'canvas'), 'A wrapper class also used inside the page keeps its font');

// A utility class restating the body font on page wrappers yields it although
// the site has other class fonts: every element carrying it would inherit the
// same font. One element inside another font keeps it for all of them.
$utility = static function (string $aboutExtra = '', ?string &$css = null) use ($assert): array {
    $page = static fn(string $content): string => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body>' . $content . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'site.css' => 'body{font-family:Jost,sans-serif;margin:0}.font-sans{font-family:Jost,sans-serif}.font-serif{font-family:Georgia,serif}.home{color:#222}',
        'index.html' => $page('<div class="home font-sans"><header><a href="/">Shop</a></header><main><h1 class="font-serif">Hats</h1><p>First paragraph of body text.</p><p>Badge <span class="badge font-sans">1</span></p></main></div>'),
        'about.html' => $page('<div class="font-sans"><header><a href="/">Shop</a></header><main><h1 class="font-serif">About</h1><p>Second paragraph of body text.</p>' . $aboutExtra . '</main></div>'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    // The author stylesheet; every arm of a rule must yield.
    $css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => str_ends_with((string) ($asset['target_path'] ?? ''), '/site.css')), 'content'));
    $assert(str_contains($css, '.font-serif'), 'The author stylesheet is delivered');
    preg_match_all('/([^{}]+)\{([^}]*font-family:[^}]*)\}/', $css, $rules, PREG_SET_ORDER);
    // Rules giving the body font to every element they match.
    return array_values(array_filter(array_map(static fn(array $rule): string => trim($rule[1]) . '{' . $rule[2] . '}', $rules), static fn(string $rule): bool => !str_contains($rule, ':where(h1') && 1 === preg_match('/font-family:[^;}]*(?:Jost|font-family--body)/', $rule)));
};
$pinned = $utility();
$assert(array() === $pinned, 'A class that only restates the inherited body font yields it to Global Styles: ' . json_encode($pinned));
// Inside another font the class is what sets the body font (a badge in a
// display heading): the rule stays there, and the wrappers still yield it.
$pinned = $utility('<h2 class="font-serif"><span class="badge font-sans">1</span> Choose a style</h2>', $css);
$assert(array() === $pinned, 'A class also used inside another font still yields it on the wrappers: ' . json_encode($pinned));
$assert(1 === preg_match('/\.font-sans[^{},]*:where\([^{}]*\.font-serif \*\)[^{}]*\{font-family:/', $css), 'The class keeps the body font inside the other font: ' . $css);
// Another font no class sets has no selector to keep the rule for.
$pinned = $utility('<div style="font-family:Georgia,serif"><p class="font-sans">Set back to the body font.</p></div>');
$assert(array() !== $pinned, 'A class set back inside a font without a class keeps its font everywhere');

// The class may also beat another author font on its own elements: a stylesheet
// only one route loads states it, and the shared one after it wins. Without the
// class font that losing rule would paint the text, so the class keeps it.
$route = static function (string $crewCss) use ($assert): string {
    $page = static fn(string $sheets, string $content): string => '<!doctype html><html><head>' . $sheets . '</head><body><main>' . $content . '</main></body></html>';
    [$base, $crew, $theme] = array_map(static fn(string $path): string => '<link rel="stylesheet" href="/' . $path . '">', array('base.css', 'crew/crew.css', 'theme.css'));
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'base.css' => 'body{margin:0;font:1rem Jost,sans-serif}button{font:inherit}.quote{font-family:Lora,serif}',
        'crew/crew.css' => $crewCss,
        'theme.css' => 'h1,h2,.label{font-family:Jost,sans-serif;font-weight:600}',
        'index.html' => $page($base . $theme, '<h1>Harbour</h1><p>First paragraph of body text.</p><p class="quote">Quoted text</p><p class="label">Boats</p>'),
        'crew/index.html' => $page($base . $crew . $theme, '<h1>Crew</h1><p>Second paragraph of body text.</p><button type="button"><span class="label">First mate</span></button>'),
    )))->toArray()['source_reports']['wordpress_site_plan'];
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
    }
    $assert('var:preset|font-family|body' === ($theme['styles']['typography']['fontFamily'] ?? null), 'Global Styles own the root font');
    $css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => str_ends_with((string) ($asset['target_path'] ?? ''), '/theme.css')), 'content'));
    $assert(str_contains($css, '.label'), 'The shared stylesheet is delivered');
    return $css;
};
$sharedFonts = static function (string $css): array {
    preg_match_all('/([^{}]*\.label[^{}]*)\{[^}]*font-family:[^}]*\}/', $css, $rules);
    return array_values(array_filter($rules[1], static fn(string $selector): bool => !str_contains($selector, ':where(h1') || str_contains($selector, ':not(:where(h1')));
};
foreach (array('shorthand' => '.label{font:2rem/1.05 Lora,serif}', 'longhand' => '.label{font-family:Lora,serif}', 'type selector' => 'span{font-family:Lora,serif}') as $kind => $losing) {
    $css = $route($losing);
    $assert(array() !== $sharedFonts($css), "A class font that beats another font ($kind) on one route stays: " . $css);
    $assert(1 !== preg_match('/(?:^|[},])h1[^{}]*\{[^}]*font-family/', $css), "The headings beside it still yield their font ($kind): " . $css);
}
$css = $route('.label{letter-spacing:-.02em}');
$assert(array() === $sharedFonts($css), 'Without a losing font the class font still yields to Global Styles: ' . $css);

echo "Root font restatement yields to Global Styles passed\n";
