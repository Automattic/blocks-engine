<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An icon font's `[class^="…"]{font-family:…!important}` reaches only the
// elements whose class attribute holds that text. It must not keep every
// other heading's font out of the block's own typography setting.
$compile = static function (string $rule, string $class): array {
    $html = '<!doctype html><html><head><style>
body{font-family:Arial,sans-serif;color:#222;background:#fff}
h1,h2,h3{font-family:Georgia,serif}
' . $class . '{font-family:Arial,sans-serif;font-size:30px}
' . $rule . '
</style></head><body><main><h1>Title</h1><h2>Second</h2><h2>Third</h2><h2 class="' . ltrim(str_replace('.', ' ', $class)) . '">Subject heading</h2><p>Copy</p></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    $markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
    if (!preg_match('/<!-- wp:heading(?: (\{[^<]*\}))? --><h2\b([^>]*)>Subject heading<\//', $markup, $match)) throw new RuntimeException("The heading stays native.\n" . $markup);
    return array('' === $match[1] ? array() : json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};

$icons = static fn(string $selector): string => $selector . '{font-family:icons!important}';
foreach (array(
    'prefix and infix' => $icons('[class^="w-icon-"],[class*=" w-icon-"]'),
    'suffix' => $icons('[class$="-glyph"]'),
    'word' => $icons('[class~="glyph"]'),
    'dash' => $icons('[class|="glyph"]'),
    'exact' => $icons('[class="glyph"]'),
    'unquoted' => $icons('[class*=w-icon-]'),
    'one of two pieces' => $icons('[class*="hero w-icon-"]'),
) as $case => $rule) {
    [$attrs, $tag] = $compile($rule, '.hero-heading');
    $slug = $attrs['fontFamily'] ?? null;
    if (null === $slug || !str_contains($tag, 'has-' . $slug . '-font-family')) throw new RuntimeException('An icon rule that cannot reach the heading must not keep its font out of the block: ' . $case . ' ' . json_encode($attrs));
}

// Whatever may still match keeps the font with the stylesheet.
foreach (array(
    'prefix matches' => $icons('[class^="hero-"]'),
    'infix matches' => $icons('[class*="head"]'),
    'other letter case' => $icons('[class*="HERO-" i]'),
    'presence only' => $icons('[class]'),
    'empty value' => $icons('[class*=""]'),
    'escaped value' => $icons('[class*="\\68 ero"]'),
    'source class matches' => '.x{color:red}' . $icons('[class^="hero-h"]'),
    'negated' => $icons('h2:not([class*="w-icon-"])'),
    'alternative' => $icons(':is([class*="w-icon-"],h2)'),
) as $case => $rule) {
    [$attrs, $tag] = $compile($rule, '.hero-heading');
    if (isset($attrs['fontFamily']) || 1 === preg_match('/\bhas-[\w-]+-font-family\b/', $tag)) throw new RuntimeException('A rule that may reach the heading keeps its font in the stylesheet: ' . $case . ' ' . json_encode($attrs));
}
echo "Preset class-attribute important rule passed.\n";
