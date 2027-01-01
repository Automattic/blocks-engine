<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compiler = new ArtifactCompiler();
$compile = static fn(array $files): array => $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => $files,
))->toArray()['source_reports']['wordpress_site_plan'];

$check = static function (string $name, array $files, Closure $expect) use ($compile): array {
    $plan = $compile($files);
    $markup = $plan['pages'][0]['canonical_block_markup'];
    $entries = array();
    // Use the declared theme write rather than inferring preset slugs.
    foreach ($plan['writes'] as $write) {
        if ('theme.json' !== $write['target_path']) continue;
        $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
        $entries = $theme['settings']['color']['palette'] ?? array();
    }
    $palette = array_column($entries, 'slug', 'color');
    $assert = static function (bool $condition, string $message) use ($name): void {
        if (!$condition) throw new RuntimeException($name . ': ' . $message);
    };
    $expect($markup, $palette, $plan, $assert, array_column($entries, 'color', 'slug'));
    return $palette;
};

$lightParagraph = static function (string $markup, Closure $assert): array {
    $assert(1 === preg_match('/<!-- wp:paragraph (\{.*?\}) -->(<p[^>]*>)Light copy<\/p>/', $markup, $match), 'Light copy remains a native paragraph.');
    return array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};

// Shared typography classes do not imply shared paint. In the state-guarded
// case, a preset class would mask the state rule, so binding must stay inline.
$literalFiles = array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><p class="body" style="color:rgb(255, 255, 255)">Light copy</p><p class="body" style="color:rgb(26, 10, 13)">Dark copy</p><h2 style="color:rgb(26, 10, 13)">Heading</h2><a class="action" href="https://example.test/" style="background-color:rgb(0, 0, 0);color:rgb(255, 255, 255)">Continue</a></main></body></html>',
    'site.css' => '.body{font-size:18px;line-height:1.5}.action{display:inline-block;padding:12px 24px;border-radius:8px;background:#000;color:#fff}',
);
$baselinePalette = $check('exact inline literal, mixed class paint', $literalFiles, static function (string $markup, array $palette, array $plan, Closure $assert) use ($lightParagraph): void {
    $white = $palette['#ffffff'] ?? null;
    $assert(is_string($white), 'The source produces an exact white palette token.');
    [$attrs, $tag] = $lightParagraph($markup, $assert);
    $assert($white === ($attrs['textColor'] ?? null), 'The exact literal binds despite differing paint on the same class.');
    $assert(!isset($attrs['style']['color']['text']) && !str_contains($tag, 'color:') && str_contains($tag, 'has-text-color') && str_contains($tag, 'has-' . $white . '-color'), 'Core preset attributes and classes replace the inline text declaration.');
});
$white = $baselinePalette['#ffffff'];
foreach (array(
    'reachable hover rule' => array('.body:hover{color:#fff}', static function (string $markup, array $palette, array $plan, Closure $assert) use ($lightParagraph, $white): void {
        [$attrs, $tag] = $lightParagraph($markup, $assert);
        $assert('var:preset|color|' . $white === ($attrs['style']['color']['text'] ?? null) && str_contains($tag, 'style="color:var(--wp--preset--color--' . $white . ')"') && !str_contains($tag, 'has-' . $white . '-color'), 'The literal binds to an inline preset variable, not a preset class.');
        $assert(0 === $plan['theme']['design_system']['metrics']['refusal_reasons']['state_variant'], 'No state-guarded palette literal is refused.');
    }),
    'inline color presence selector' => array('.body[style*="color:"]{font-weight:700}', static function (string $markup, array $palette, array $plan, Closure $assert) use ($lightParagraph, $white): void {
        [$attrs, $tag] = $lightParagraph($markup, $assert);
        $assert('var:preset|color|' . $white === ($attrs['style']['color']['text'] ?? null) && str_contains($tag, 'style="color:var(--wp--preset--color--' . $white . ')"') && !isset($attrs['textColor']), 'The palette reference keeps the inline color declaration visible to the selector.');
        $css = implode("\n", array_column($plan['assets'], 'content'));
        $assert(str_contains($css, '[style*="color:"]') && str_contains($css, 'font-weight:700'), 'The stylesheet still reads the color declaration.');
    }),
    'value-sensitive inline color selector' => array('.body[style*="color:rgb(255"]{font-weight:700}', static function (string $markup, array $palette, array $plan, Closure $assert) use ($lightParagraph): void {
        [$attrs, $tag] = $lightParagraph($markup, $assert);
        $assert('rgb(255, 255, 255)' === ($attrs['style']['color']['text'] ?? null) && str_contains($tag, 'style="color:rgb(255, 255, 255)"'), 'A reader of the literal value still prevents binding.');
    }),
    'overriding author rule' => array('.body{color:#fff!important}', static function (string $markup, array $palette, array $plan, Closure $assert): void {
        preg_match_all('/<!-- wp:paragraph .*?<\/p>/', $markup, $paragraphs);
        $assert(2 === count($paragraphs[0]) && !preg_match('/color:rgb\(|textColor/', implode('', $paragraphs[0])), 'Neither overridden inline colour is projected.');
        $assert($plan['theme']['design_system']['metrics']['refusal_reasons']['important'] > 0, 'The important refusal remains reported.');
    }),
) as $name => [$extraCss, $expect]) {
    $files = $literalFiles;
    $files['site.css'] .= $extraCss;
    $check($name, $files, $expect);
}
foreach (array(
    'ordinary breakpoint' => array('@media(max-width:600px){.body{color:#000}}', false),
    'important breakpoint' => array('@media(max-width:600px){.body{color:#000!important}}', true),
) as $name => [$extraCss, $keepsLiteral]) {
    $files = $literalFiles;
    $files['site.css'] .= $extraCss;
    $check($name, $files, static function (string $markup, array $palette, array $plan, Closure $assert) use ($keepsLiteral): void {
        $assert($keepsLiteral === str_contains($markup, 'style="color:rgb(255, 255, 255)"'), 'Only a breakpoint that can override the inline colour prevents binding.');
    });
}

// Reduced sole-button paragraph from #4618 and outline link from #4643.
foreach (array(
    'sole-button paragraph' => array(
        str_replace('class="btn btn--primary"', 'class="btn btn--primary" style="background:#b9276b;color:#ffffff"', file_get_contents(dirname(__DIR__) . '/fixtures/button-in-paragraph.html')),
        array('backgroundColor' => '#b9276b', 'textColor' => '#ffffff'),
    ),
    'outline anchor' => array(
        '<!doctype html><html><body><main><a href="/contact/" class="btn" style="display:inline-block;padding:8px 24px;border:2px solid #b9276b;background:transparent;color:#b9276b">Contact</a></main></body></html>',
        array('borderColor' => '#b9276b'),
    ),
) as $name => [$html, $expected]) {
    $check($name, array('index.html' => $html), static function (string $markup, array $palette, array $plan, Closure $assert) use ($expected): void {
        $assert(1 === preg_match('/<!-- wp:button (\{.*?\}) -->(.*?)<!-- \/wp:button -->/s', $markup, $button), 'The control remains a native button.');
        $attrs = json_decode($button[1], true, 512, JSON_THROW_ON_ERROR);
        foreach ($expected as $attribute => $color) {
            [$section, $key, $property] = array(
                'borderColor' => array('border', 'color', 'border-color'),
                'backgroundColor' => array('color', 'background', 'background-color'),
                'textColor' => array('color', 'text', 'color'),
            )[$attribute];
            $assert(isset($palette[$color]) && $palette[$color] === ($attrs[$attribute] ?? null), $attribute . ' binds to its palette token.');
            $assert(!isset($attrs['style'][$section][$key]) && !str_contains($button[2], $property . ':' . $color), 'The button removes the literal ' . $property . '.');
            $assert(str_contains($button[2], 'has-' . $palette[$color] . '-' . $property), 'The button saves the core preset class for ' . $property . '.');
        }
    });
}

// Browser-serialized sRGB becomes an exact preset; zero alpha becomes transparent.
$check('CSS color function literals', array(
    'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
        . '<section class="band" style="background-color:color(srgb 1 1 1)"><h2>Light</h2><p>Copy one</p></section>'
        . '<section class="band" style="background-color:rgba(255, 255, 255, 0)"><h2>Clear</h2><p>Copy two</p></section>'
        . '<p class="ink" style="color:color(srgb 0.411765 0.309804 0.137255)">Brown</p>'
        . '</main></body></html>',
    'site.css' => 'body{background:#ffffff;color:#694f23}.band{padding:24px}.ink{font-size:18px}',
), static function (string $markup, array $palette, array $plan, Closure $assert): void {
    $white = $palette['#ffffff'] ?? null;
    $brown = $palette['#694f23'] ?? null;
    $assert(is_string($white) && is_string($brown), 'The source produces exact white and brown palette tokens.');
    foreach (array(
        'Light' => array('group', static function (array $attrs, string $tag) use ($white, $assert): void {
            $assert($white === ($attrs['backgroundColor'] ?? null), 'The sRGB background binds to white.');
            $assert(!isset($attrs['style']['color']['background']) && !str_contains($tag, 'color(srgb') && str_contains($tag, 'has-' . $white . '-background-color'), 'The preset class replaces the inline sRGB background.');
        }),
        'Brown' => array('paragraph', static function (array $attrs, string $tag) use ($brown, $assert): void {
            $assert($brown === ($attrs['textColor'] ?? null) && !str_contains($tag, 'color(srgb'), 'The sRGB text colour binds to brown.');
        }),
        'Clear' => array('group', static function (array $attrs, string $tag) use ($assert): void {
            $assert('transparent' === ($attrs['style']['color']['background'] ?? null), 'The zero-alpha background becomes transparent.');
            $assert(str_contains($tag, 'background-color:transparent') && !str_contains($tag, 'rgba(255, 255, 255, 0)') && !isset($attrs['backgroundColor']), 'The transparent declaration stays inline without a preset.');
        }),
    ) as $text => [$block, $expect]) {
        $assert(1 === preg_match('/<!-- wp:' . $block . ' (\{(?:(?!-->).)*\}) -->(<[a-z0-9]+[^>]*>)(?:(?!<!-- wp:' . $block . ' ).)*?' . $text . '/s', $markup, $match), $text . ' remains a native ' . $block . '.');
        $expect(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
    }
});

// Resolving a custom property must not weaken direct inline paint evidence.
foreach (array(
    'mixed class evidence' => array('.copy{font-size:18px}', 'Orange copy', true, '#d9381c'),
    'mixed class evidence with hover' => array('.copy{font-size:18px}.copy:hover{color:#fff}', 'Orange copy', true, '#d9381c'),
    'mixed class evidence with important breakpoint' => array('.copy{font-size:18px}@media(min-width:700px){.copy{color:#fff!important}}', 'Orange copy', true, '#d9381c'),
    'consistent class evidence' => array('.copy{color:hsl(var(--ink));background-color:hsl(var(--ink))}', 'Consistent copy', false, null),
) as $name => [$css, $text, $mixedPaint, $inlinePresetColor]) {
    $html = '<!doctype html><html><head><style>:root{--ink:9 77% 48%}' . $css . '</style></head><body><main>'
        . '<p class="copy" style="color:hsl(var(--ink));background-color:hsl(var(--ink))">' . $text . '</p>'
        . ($mixedPaint ? '<p class="copy" style="color:#123456">Blue copy</p>' : '') . '</main></body></html>';
    $check('resolved inline colour, ' . $name, array('index.html' => $html), static function (string $markup, array $palette, array $plan, Closure $assert, array $colorsBySlug) use ($text, $inlinePresetColor): void {
        $assert(1 === preg_match('/<!-- wp:paragraph (\{.*?\}) -->(<p[^>]*>)' . $text . '<\/p>/', $markup, $match), 'The paragraph remains native.');
        $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        if (null === $inlinePresetColor) {
            $assert(isset($attrs['textColor'], $attrs['backgroundColor']) && !isset($attrs['style']['color']), 'Consistent resolved paint uses ordinary core presets.');
            return;
        }
        $token = $attrs['style']['color']['text'] ?? '';
        $slug = str_starts_with($token, 'var:preset|color|') ? substr($token, strlen('var:preset|color|')) : '';
        $assert($inlinePresetColor === ($colorsBySlug[$slug] ?? null) && !isset($attrs['textColor']) && str_contains($match[2], 'color:var(--wp--preset--color--' . $slug . ')'), 'Resolved text paint binds without changing its inline cascade slot.');
        $assert('hsl(var(--ink))' === ($attrs['style']['color']['background'] ?? null) && !isset($attrs['backgroundColor']) && str_contains($match[2], 'background-color:hsl(var(--ink))'), 'Conflicting background paint stays literal and inline.');
    });
}

// Print-only important rules do not override screen paint.
$printPage = '<html><head><link rel="stylesheet" href="s.css"%s></head><body><main><h1>Title</h1><p style="color:black">One.</p><p style="color:black">Two.</p><p><a href="/x">Link</a></p></main></body></html>';
$reset = '*,*::before,*::after{background:transparent!important;color:#000!important}';
foreach (array(
    'no print rules' => array('', '', 2, false),
    '@media print reset' => array('@media print{' . $reset . '}', '', 2, false),
    'print stylesheet' => array($reset, ' media="print"', 2, false),
) as $name => [$extraCss, $media, $contrastCount, $keepsBlack]) {
    $check($name, array(
        array('path' => 'index.html', 'content' => sprintf($printPage, $media)),
        array('path' => 's.css', 'content' => 'body{background:#fff;color:#333;font-family:Georgia}h1{color:#000}a{color:#0077b5}' . $extraCss),
    ), static function (string $markup, array $palette, array $plan, Closure $assert) use ($contrastCount, $keepsBlack): void {
        $markup = implode('', array_map(static fn(array $page): string => (string) ($page['canonical_block_markup'] ?? ''), $plan['pages']));
        $assert($contrastCount === substr_count($markup, '"textColor":"contrast"'), 'Both black paragraphs bind to the contrast preset.');
        $assert($keepsBlack === str_contains($markup, '"text":"black"'), 'No paragraph keeps the literal black.');
    });
}

// The wrapper's paint is serialized on the block even though its children
// render a different text color, so usage alone cannot supply the wrapper token.
$check('block-only text on a class-styled wrapper', array(
    'index.html' => '<style>body{background:#fff;color:#345}.card{color:#c04}.card:hover{color:#04c}.card p{color:#345}</style><main><div class="card" style="color:#c04"><p style="color:#345">Copy</p></div></main>',
), static function (string $markup, array $palette, array $plan, Closure $assert): void {
    $slug = $palette['#cc0044'] ?? null;
    $assert(is_string($slug), 'The wrapper color has an exact palette entry.');
    $assert(1 === preg_match('/<!-- wp:group (\{.*?\}) -->(<div[^>]*>)/', $markup, $match), 'The card remains a native group.');
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $assert('var:preset|color|' . $slug === ($attrs['style']['color']['text'] ?? null)
        && !isset($attrs['textColor']) && str_contains($match[2], 'color:var(--wp--preset--color--' . $slug . ')'),
        'The wrapper binds the preset in the same inline cascade slot, without a preset class.');
});
// A literal its class declares otherwise is not that class's paint: it stays.
$check('block-only text overriding its class paint', array(
    'index.html' => '<style>body{background:#fff;color:#345}.card{color:#04c}.card p{color:#345}</style><main><div class="card" style="color:#c04"><p style="color:#345">Copy</p></div></main>',
), static function (string $markup, array $palette, array $plan, Closure $assert): void {
    $assert(1 === preg_match('/<!-- wp:group (\{.*?\}) -->/', $markup, $match), 'The card remains a native group.');
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $assert('#c04' === ($attrs['style']['color']['text'] ?? null), 'The overriding literal stays as authored.');
});

// The palette stops at twelve colours, the most painted first. A shade beyond
// them keeps its exact paint: the class rule that repeats it, untouched.
$colors = array();
$html = '<!doctype html><html><head><style>.stateful{color:#bb1234}.stateful:hover{color:#1234bb}</style></head><body><main>';
$rules = '';
for ($i = 0; $i < 20; ++$i) {
    $color = sprintf('#%02x%02x%02x', 20 + $i * 11, 200 - $i * 9, ($i * 37) % 256);
    $colors[] = $color;
    $html .= '<p class="shade-' . $i . '" style="color:' . $color . '">' . str_repeat('Painted copy ', 20 - $i) . '</p>';
    $rules .= '.shade-' . $i . '{color:' . $color . '}';
}
$html .= '<p class="stateful" style="color:#bb1234">Stateful paint</p></main></body></html>';
$lastColor = end($colors);
$gradient = 'linear-gradient(rgba(' . implode(',', sscanf($lastColor, '#%02x%02x%02x')) . ',.5),transparent)';
$html = str_replace('</style>', $rules . '.shade-19{background-image:' . $gradient . '}</style>', $html);
$check('painted palette cap', array('index.html' => $html), static function (string $markup, array $palette, array $plan, Closure $assert, array $colorsBySlug) use ($colors, $lastColor, $gradient): void {
    $css = implode("\n", array_column($plan['assets'], 'content'));
    preg_match_all('/<!-- wp:paragraph (\{.*?\}) -->/', $markup, $paragraphs);
    $assert(count($paragraphs[1]) === count($colors) + 1, 'Every source paragraph remains native.');
    foreach ($colors as $index => $color) {
        $attrs = json_decode($paragraphs[1][$index], true, 512, JSON_THROW_ON_ERROR);
        if (in_array($color, $colorsBySlug, true)) $assert($color === ($colorsBySlug[$attrs['textColor'] ?? ''] ?? null) && !isset($attrs['style']['color']['text']), 'Shade ' . $index . ' (' . $color . ') binds to its own exact preset.');
        else $assert(!isset($attrs['textColor']) && $color === ($attrs['style']['color']['text'] ?? $color) && 1 === preg_match('/\.shade-' . $index . '(?!\d)[^{}]*\{color:' . $color . '\}/', $css), 'Shade ' . $index . ' (' . $color . ') beyond the palette keeps its exact source paint (' . json_encode($attrs) . ').');
    }
    $assert(12 === count($colorsBySlug) && array_slice($colors, 0, 10) === array_values(array_intersect($colorsBySlug, $colors)), 'The twelve palette colours are the page roles and the ten most painted shades (' . json_encode($colorsBySlug) . ').');
    $stateful = json_decode(end($paragraphs[1]), true, 512, JSON_THROW_ON_ERROR);
    $assert(!isset($stateful['textColor']), 'The stateful paragraph does not gain a preset class that freezes hover paint.');
    $assert(str_contains($css, ':hover') && str_contains($css, '#1234bb'), 'Authored hover paint remains reachable.');
    $assert(1 === preg_match('/\.shade-19[^{}]*\{color:' . preg_quote($lastColor, '/') . '\}/', $css), 'The bounded palette leaves the long-tail stylesheet rule intact.');
    $assert(str_contains($css, 'background-image:' . $gradient), 'The translucent utility paint does not bind through the opaque token.');
});

echo "Preset binding block palette contracts passed.\n";
