<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\FontPresetReads;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RestyleCoverage;

$compiler = new ArtifactCompiler();
$styleCase = static function (string $name, array $files, Closure $expect) use ($compiler): void {
    $plan = $compiler->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $theme = array();
    foreach ($plan['writes'] as $write) {
        if ('theme.json' === $write['target_path']) {
            $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
        }
    }
    $assert = static function (bool $condition, string $message) use ($name): void {
        if (!$condition) throw new RuntimeException($name . ': ' . $message);
    };
    $expect($plan, $theme, $assert);
};

// Reduced page from #5949: retained author rules and lowered control rules.
$borderCss = 'body{margin:0;font-family:sans-serif;background:#fff;color:#1e293b}.bar{--tw-border-opacity:1;border-bottom:4px solid rgb(200 32 50/var(--tw-border-opacity,1));padding:16px}.hero{background:#073b83;color:#fff;padding:24px}.cta{background:#c82032;color:#fff;padding:8px 16px;display:inline-block}.card{--tw-border-opacity:1;border:1px solid #e2e8f0;border-top:4px solid rgb(7 59 131/var(--tw-border-opacity,1));padding:24px;margin:24px}.outline{--tw-text-opacity:1;color:rgb(7 59 131/var(--tw-text-opacity,1));border:2px solid #073b83;padding:8px 16px;display:inline-block}';
$borderPage = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tokens</title><style>' . $borderCss . '%s</style></head><body><div class="bar"><p>Top bar</p></div><section class="hero"><h1>Heading</h1><a class="cta" href="#a">Primary action</a></section><div class="card"><h3>Card title</h3><p>Card text.</p><a class="outline" href="#b">Outline action</a></div></body></html>';
$sideRules = '';
foreach (array('top', 'right', 'bottom', 'left') as $side) {
    $sideRules .= '.bar:hover{border-' . $side . ':3px dashed #073b83;border-' . $side . '-color:#c82032!important}';
}
$sideRules .= '.bar:focus{border-color:#073b83 #c82032 #073b83 #c82032}';
foreach (array(
    'author and control border colors' => array('', array(',rgb(200 32 50/var(--tw-border-opacity,1)))', ',#073b83)')),
    'physical side and multi-color border longhands' => array($sideRules, array()),
) as $name => [$extraCss, $fallbacks]) {
    $styleCase($name, array('index.html' => sprintf($borderPage, $extraCss)), static function (array $plan, array $theme, Closure $assert) use ($fallbacks): void {
        $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'slug', 'color');
        $assert(isset($palette['#c82032'], $palette['#073b83']), 'Both issue colours are palette entries.');
        $css = implode("\n", array_column($plan['assets'], 'content'));
        // Remove balanced preset calls, including nested Tailwind opacity fallbacks.
        $outside = preg_replace('/var\(--wp--preset--color--[a-z0-9-]+,(?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/i', 'PRESET', $css);
        preg_match_all('/border(?:-(?:top|right|bottom|left))?(?:-color)?\s*:[^;}]*/i', $outside, $declarations);
        foreach ($declarations[0] as $declaration) {
            $assert(!preg_match('/#c82032|#073b83|rgb\(\s*200\s+32\s+50|rgb\(\s*7\s+59\s+131/i', $declaration), 'No palette literal outside a preset fallback: ' . $declaration);
        }
        foreach ($fallbacks as $fallback) {
            $assert(str_contains($css, $fallback), 'Missing exact border rendering fallback: ' . $fallback);
        }
    });
}

$edgeBlock = '<!-- wp:group {"className":"edge"} --><div></div><!-- /wp:group -->';
foreach (array(
    'literal stylesheet border' => array($edgeBlock, '.edge{border:2px solid #073b83}', array('borders' => 1, 'borders_preset' => 0, 'share' => 0.0)),
    'preset stylesheet border' => array($edgeBlock, '.edge{border:2px solid var(--wp--preset--color--secondary,#073b83)}', array('borders' => 1, 'borders_preset' => 1, 'share' => 1.0)),
    'block-owned side border preset' => array('<!-- wp:group {"style":{"border":{"top":{"color":"var:preset|color|secondary"}}}} /-->', '', array('borders_preset' => 1)),
) as $name => [$markup, $css, $expected]) {
    $assets = '' === $css ? array() : array(array('kind' => 'css', 'content' => $css));
    $coverage = RestyleCoverage::measure(array($markup), $assets, false);
    foreach ($expected as $key => $value) {
        if ($value !== $coverage[$key]) throw new RuntimeException($name . ': unexpected border coverage metric ' . $key);
    }
}

$copyPage = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
    . str_repeat('<p class="copy">Copy</p>', 6)
    . '<nav class="menu"><a class="item uniform" href="/one">One</a><a class="item uniform" href="/two">Two</a></nav>'
    . '<div class="card"><a class="item" href="/three">Three</a></div></main></body></html>';
foreach (array(
    'scoped color fallback' => array('.menu{--txt:var(--color_15)}.card{--txt:255,255,255}', false),
    'undefined color fallback' => array('', true),
) as $name => [$scope, $bindItem]) {
    $css = ':root{--color_15:47,46,46}' . $scope
        . '.copy{color:rgb(var(--color_15))}'
        . '.uniform{color:rgb(var(--txt,var(--color_15)))}'
        . '.item{color:rgb(var(--txt,var(--color_15)))}';
    $styleCase($name, array('index.html' => $copyPage, 'site.css' => $css), static function (array $plan, array $theme, Closure $assert) use ($bindItem): void {
        $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'slug', 'color');
        $slug = $palette['#2f2e2e'] ?? null;
        $assert(is_string($slug), 'Rendered copy supplies an exact palette token.');
        $output = implode("\n", array_column($plan['assets'], 'content'));
        $fallback = 'rgb(var(--txt,var(--color_15)))';
        $bound = 'color:var(--wp--preset--color--' . $slug . ',' . $fallback . ')';
        $assert(str_contains($output, 'color:var(--wp--preset--color--' . $slug . ',rgb(var(--color_15)))'), 'Root-resolved binding is unchanged.');
        $assert(1 === preg_match('/\.uniform[^{}]*\{[^{}]*' . preg_quote($bound, '/') . '/', $output), 'The uniform rule binds with the original fallback.');
        $item = $bindItem ? $bound : 'color:' . $fallback;
        $assert(1 === preg_match('/\.item[^{}]*\{[^{}]*' . preg_quote($item, '/') . '/', $output), 'Expected .item declaration: ' . $item);
    });
}

$stack = 'Example Light,Example,sans-serif';
$html = '<!doctype html><html><head><style>:root{--t:normal normal normal 18px/1.6em ' . $stack
    . ';--spaced:italic  700 18px / 1.6em ' . $stack . '!important'
    . ';--near:18px Example Light,serif;--unmatched:italic 700 21px / 1.4 Unknown Face,serif;--c:47,46,46;--sh:0 0 2px #2f2e2e}'
    . '.copy{font:var(--t);color:rgb(var(--c))}'
    // Unread inventory tokens are pruned; a reader keeps each observed token.
    . '.copy{--observed:var(--spaced) var(--near) var(--unmatched) var(--sh)}</style></head><body><main>'
    . str_repeat('<p class="copy">Body copy with a typography token.</p>', 6) . '</main></body></html>';
$styleCase('font shorthand custom properties', array('index.html' => $html), static function (array $plan, array $theme, Closure $assert) use ($stack): void {
    $css = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css')) $css .= $write['payload']['data'];
    }
    $families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
    $slug = array_search($stack, $families, true);
    $colorSlug = array_search('#2f2e2e', $palette, true);
    $assert(is_string($slug), 'The rendered stack has an exactly matching preset.');
    $assert(is_string($colorSlug), 'The rendered colour has an exactly matching preset.');
    foreach (array(
        'unmatched shorthand stays literal' => '--unmatched:italic 700 21px / 1.4 Unknown Face,serif',
        'partial family match stays literal' => '--near:18px Example Light,serif',
        'spacing and priority survive family binding' => '--spaced:italic  700 18px / 1.6em var(--wp--preset--font-family--' . $slug . ')!important',
        'color variable keeps its original fallback' => 'color:var(--wp--preset--color--' . $colorSlug . ',rgb(var(--c)))',
        'non-font custom property keeps its color binding' => '--sh:0 0 2px var(--wp--preset--color--' . $colorSlug . ',#2f2e2e)',
        'matching shorthand family binds in place' => '--t:normal normal normal 18px/1.6em var(--wp--preset--font-family--' . $slug . ')',
    ) as $name => $declaration) {
        $assert(str_contains($css, $declaration), $name . '; expected ' . $declaration);
    }
});

$page = static fn(string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><main><h1>' . $title . '</h1><h2>Section</h2><p>Body copy for ' . $title . '</p></main></body></html>';
$fontFiles = array(
    'index.html' => $page('Home'),
    'about.html' => $page('About'),
    'style.css' => "body{font-family:poppins,sans-serif}h1{font-family:'Open Sans',sans-serif;font-size:48px;font-family:Libre Caslon Display;font-weight:400}h2{font-family:Libre Caslon Display;font-size:32px}",
);
foreach (array(
    'universally loaded element font' => array(array(), true),
    'partially loaded element font' => array(array('listing.html' => '<!doctype html><html><head><style>main{margin:0}</style></head><body><main><h1>Listing</h1><p>Listing copy</p></main></body></html>'), false),
    // A page that authors no styles has no say; it gets the browser's font back.
    'element font beside a page that authors no styles' => array(array('listing.html' => '<!doctype html><html><head></head><body><main><h1>Listing</h1><p>Listing copy</p></main></body></html>'), true),
) as $name => [$extraFiles, $globalStylesOwnFont]) {
    $styleCase($name, $fontFiles + $extraFiles, static function (array $plan, array $theme, Closure $assert) use ($globalStylesOwnFont, $extraFiles): void {
        $css = '';
        foreach ($plan['assets'] as $asset) {
            if ('css' === ($asset['kind'] ?? null)) $css .= $asset['content'] ?? '';
        }
        preg_match_all('/(?<![\w.#:-])h1\{([^}]*)\}/', $css, $rules);
        $rule = FontPresetReads::resolve(implode(';', $rules[1]), $plan);
        $family = $theme['styles']['elements']['h1']['typography']['fontFamily'] ?? $theme['styles']['elements']['heading']['typography']['fontFamily'] ?? null;
        $assert($globalStylesOwnFont === (null !== $family), 'Unexpected ownership of heading font in Global Styles.');
        if ($globalStylesOwnFont) {
            $assert(!str_contains($rule, 'font-family:'), 'The element font yields its stylesheet declaration to Global Styles.');
            $restoring = array_filter($plan['assets'], static fn(array $asset): bool => 1 === preg_match('/h1[^{},]*\{[^}]*font-family:revert/', (string) ($asset['content'] ?? '')));
            $assert(array_keys($extraFiles) === array_merge(...array_map(static fn(array $asset): array => array_column($asset['scopes'], 'source_path'), array_values($restoring))), 'Only a page that authors no styles gets the browser font back.');
        } else {
            $assert(1 === preg_match('/font-family:[^;]*Libre Caslon Display/', $rule), 'The scoped h1 rule retains its winning source font family.');
        }
    });
}

// Wix section dividers carry ~100 KB SVG data URLs in custom properties.
$svg = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 10 10'><path d='" . str_repeat('M1 1h1v1h-1z', 8000) . "'/></svg>";
$edge = '--edge:url("data:image/svg+xml,' . rawurlencode($svg) . '")';
$html = '<!doctype html><html><head><style>#a{' . $edge . ';--edge-color:#FFFFFF}#a::before{content:"";display:block;height:50px;background-image:var(--edge)}</style></head><body><section id="a"><p>A</p></section></body></html>';
$styleCase('large quoted divider value', array('index.html' => $html), static function (array $plan, array $theme, Closure $assert) use ($edge): void {
    $sheets = array_filter($plan['assets'] ?? array(), static fn(array $asset): bool => str_contains((string) ($asset['content'] ?? ''), '--edge-color'));
    $assert(array() !== $sheets, 'The site plan emits a stylesheet for the divider rule.');
    foreach ($sheets as $sheet) {
        $assert(str_contains($sheet['content'], $edge), 'The emitted divider stylesheet keeps the full data URL.');
    }
});

echo "Preset binding stylesheet contracts passed.\n";
