<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A custom property's `var()` references are substituted on the element that
// declares it; descendants inherit the result. `--ink: var(--fg)` set on a
// section keeps the section's `--fg` below a panel that redefines `--fg` for
// its own colour scheme. Expanding the reference at the reader instead picks
// up the panel's `--fg` and paints the text in the panel's colour.
$html = '<!doctype html><html><head><style>
body{background:#121212;font-family:Arial,sans-serif}
.scope{--fg:#ffffff;color:var(--fg)}
.panel{--fg:#12080c;color:var(--fg)}
.label{color:var(--ink)}
.own{--fg:#4b3a97;--ink:var(--fg)}
.site-header{--fg:#ffffff;display:flex;color:var(--fg)}
.menu-link{color:var(--menu-color);text-decoration:none}
</style></head><body>
<header class="site-header"><nav class="menu" style="--menu-color: var(--fg)"><div class="panel"><a class="menu-link" href="/a">About</a> <a class="menu-link" href="/b">Contact</a></div></nav></header>
<main>
<section class="scope" style="--ink: var(--fg)"><div class="panel"><p class="label">Shadowed scope label</p></div></section>
<section class="scope" style="--ink: var(--fg)"><p class="label">Direct scope label</p></section>
<section class="scope"><div class="panel own"><p class="label">Own scope label</p></div></section>
</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$css = implode("\n", array_map(
    static fn (array $asset): string => (string) ($asset['content'] ?? ''),
    array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))
));
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
}
$paragraphColour = static function (string $text) use ($markup, $palette): string {
    if (!preg_match('/<!-- wp:paragraph (\{[^<]*\}) --><p\b[^>]*>' . preg_quote($text, '/') . '<\//', $markup, $match)) throw new RuntimeException('Paragraph stays native: ' . $text . "\n" . $markup);
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    return strtolower((string) ($palette[$attrs['textColor'] ?? ''] ?? $attrs['style']['color']['text'] ?? ''));
};

foreach (array(
    'Shadowed scope label' => array('#ffffff', 'a custom property keeps the value its declaring section resolved, below a panel that redefines the referenced token'),
    'Direct scope label' => array('#ffffff', 'an unshadowed reference still resolves through the declaring scope'),
    'Own scope label' => array('#4b3a97', 'a reference to a token the same element redefines resolves to that element\'s own value'),
) as $text => [$expected, $message]) {
    $actual = $paragraphColour($text);
    if ($expected !== $actual) throw new RuntimeException($message . ': ' . $text . ' got ' . json_encode($actual));
}

// The same scoping decides a header link: the nav's `--menu-color` is its
// own `--fg` (white), not the dark `--fg` of the colour-scheme panel the
// links sit in. No compiled output may bake the panel's colour onto them.
if (str_contains($markup, '"customTextColor":"#12080c"') || preg_match('/item__content\{color:#12080c\}/', $css)) {
    throw new RuntimeException("Header links read the nav's custom property, not the panel's redefined token.\n" . $markup);
}

echo "Custom property declaring scope passed.\n";
