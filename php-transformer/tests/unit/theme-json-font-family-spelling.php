<?php
declare(strict_types=1);

// theme.json holds a font's family name, but WordPress prints the @font-face
// and quotes the name only when it contains a space. Whatever name the source
// declares, the printed rule must be valid CSS naming that same family.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeJsonProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = array();
$assert = static function (bool $condition, string $message, mixed $detail = null) use (&$failures): void {
    if (!$condition) $failures[] = $message . ': ' . json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};

// WP_Font_Face_Resolver::maybe_parse_name_from_comma_separated_list(), then
// WP_Font_Face::build_font_face_css().
$printedFamily = static function (string $fontFamily): string {
    if (str_contains($fontFamily, ',')) $fontFamily = explode(',', $fontFamily)[0];
    $fontFamily = trim($fontFamily, "\"'");
    return str_contains($fontFamily, ' ') && !str_contains($fontFamily, '"') && !str_contains($fontFamily, "'") ? '"' . $fontFamily . '"' : $fontFamily;
};

// The name a CSS <family-name> stands for, or null when it is not valid CSS.
$familyName = static function (string $css): ?string {
    $escape = '\\\\(?:[0-9a-fA-F]{1,6}[ \t\r\n\f]?|[^0-9a-fA-F\r\n\f])';
    $ident = '(?:--|-?(?:[a-zA-Z_\x80-\xff]|' . $escape . '))(?:[\w\x80-\xff-]|' . $escape . ')*';
    if (1 === preg_match('/^"(?:[^"\\\\\r\n\f]|' . $escape . ')*"$/D', $css)) $css = substr($css, 1, -1);
    elseif (1 !== preg_match('/^' . $ident . '(?: +' . $ident . ')*$/D', $css)) return null;
    return preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/s', static fn(array $match): string => '' !== $match[1] ? mb_chr((int) hexdec($match[1]), 'UTF-8') : $match[2], $css);
};

$compile = static function (string $css, string $markup = ''): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><h1>Title</h1><p>Text</p>' . $markup . '</main></body></html>',
        'site.css' => $css,
        'my-font.woff2' => 'font payload',
    )))->toArray();
    $theme = array();
    $styles = '';
    foreach ((new WordPressSitePlan())->fromCompilerResult($result)['writes'] as $write) {
        $data = $write['payload']['data'] ?? '';
        if ('theme.json' === $write['target_path']) $theme = is_string($data) ? json_decode($data, true, 512, JSON_THROW_ON_ERROR) : $data;
        elseif (str_ends_with((string) $write['target_path'], '.css') && is_string($data)) $styles .= $data;
    }
    $registered = array_values(array_filter($theme['settings']['typography']['fontFamilies'] ?? array(), static fn(array $family): bool => isset($family['fontFace'])));
    return array($theme, $registered, $styles);
};

// Source spelling in @font-face, source spelling in use, the family's name,
// and the theme.json value (null: any that prints that name).
$cases = array(
    'a plain name keeps its output' => array('Neutral', 'Neutral', 'Neutral', 'Neutral'),
    'a quoted plain name keeps its output' => array("'Neutral'", '"Neutral",serif', 'Neutral', '"Neutral",serif'),
    'a name with a space keeps its output' => array("'My Font'", "'My Font',serif", 'My Font', "'My Font',serif"),
    'a space and a dot keep their output' => array("'My Font.v2'", "'My Font.v2',serif", 'My Font.v2', "'My Font.v2',serif"),
    'a name the source escapes keeps its output' => array("'my-font.woff2'", 'my-font\\.woff2,serif', 'my-font.woff2', 'my-font\\.woff2,serif'),
    'a dot' => array("'my-font.woff2'", "'my-font.woff2'", 'my-font.woff2', 'my-font\\.woff2'),
    'a dot before fallbacks' => array("'my-font.woff2'", "'my-font.woff2', 'Other.Font', serif", 'my-font.woff2', "my-font\\.woff2, 'Other.Font', serif"),
    'a face the source escapes' => array('my-font\\.woff2', "'my-font.woff2'", 'my-font.woff2', null),
    'a leading digit' => array("'8bit'", "'8bit',monospace", '8bit', null),
    'a hyphen and a digit' => array("'-8bit'", "'-8bit'", '-8bit', null),
    'non-ASCII letters and a dot' => array("'خط.woff2'", "'خط.woff2'", 'خط.woff2', null),
    'a comma' => array("'A,B'", "'A,B',serif", 'A,B', null),
    'a comma and a space' => array("'Font, Bold'", "'Font, Bold',serif", 'Font, Bold', null),
    'an apostrophe' => array('"Rock\'n"', '"Rock\'n",serif', "Rock'n", null),
    'apostrophes and spaces' => array('"Rock \'n\' Roll"', '"Rock \'n\' Roll",serif', "Rock 'n' Roll", null),
    'a double quote and a space' => array("'The \"Font'", "'The \"Font',serif", 'The "Font', null),
    'a backslash' => array("'a\\\\b'", "'a\\\\b'", 'a\\b', null),
);
foreach ($cases as $label => [$declared, $used, $name, $expected]) {
    [$theme, $families, $styles] = $compile("@font-face{font-family:$declared;src:url(my-font.woff2) format('woff2')} body{font-family:$used} p{font-family:$used}");
    $assert(1 === count($families), "$label registers one family", $theme['settings']['typography'] ?? null);
    $value = (string) ($families[0]['fontFamily'] ?? '');
    $printed = $printedFamily($value);
    $assert($name === $familyName($printed), "$label prints a valid rule for the family", array($value, $printed));
    if (null !== $expected) $assert($expected === $value, "$label has the expected theme.json value", $value);
    // WordPress also prints the value as the preset's custom property, where
    // the first name must still be that family.
    $first = 1 === preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|(?:[^,\\\\]|\\\\.)+)/s', $value, $match) ? $match[0] : '';
    $assert($name === $familyName(str_starts_with($first, "'") ? '"' . substr($first, 1, -1) . '"' : $first), "$label leads the preset's stack", $value);
    $assert(!str_contains($styles, '@font-face'), "$label is not declared again in the stylesheet", $styles);
    $assert('var:preset|font-family|' . ($families[0]['slug'] ?? '') === ($theme['styles']['typography']['fontFamily'] ?? null), "$label is the body preset", $theme['styles'] ?? null);
    $assert(!str_contains((string) preg_replace('/var\([^)]*\)/', '', $styles), 'font-family:'), "$label binds every use to the preset", $styles);
}

// Uses that quote or escape the name differently are still one family,
// whether a rule, a `font` shorthand or an inline style states it.
[$theme, $families, $styles] = $compile("@font-face{font-family:'my-font.woff2';src:url(my-font.woff2)} body{font-family:'my-font.woff2',serif} h1{font-family:my-font\\.woff2, serif} p{font:16px \"my-font.woff2\",serif}", '<h2 style="font-family:my-font\\.woff2,serif">Inline</h2>');
$assert(1 === count($theme['settings']['typography']['fontFamilies'] ?? array()) && 1 === count($families), 'mixed spellings share one preset', $theme['settings']['typography'] ?? null);
$assert(!str_contains($styles, '@font-face') && !str_contains((string) preg_replace('/var\((?:[^()]|\([^)]*\))*\)/', '', $styles), 'my-font'), 'mixed spellings all bind to the preset', $styles);

// An unquoted name that is not CSS declares no font in the source either.
$project = static fn(string $css): array => (new ThemeJsonProjection())->project(array(
    array('kind' => 'css', 'source_path' => 'site.css', 'content' => $css),
    array('kind' => 'font', 'source_path' => 'my-font.woff2', 'target_path' => 'assets/my-font.woff2', 'mime_type' => 'font/woff2'),
));
foreach (array(
    'an invalid face' => "@font-face{font-family:8bit;src:url(my-font.woff2)}body{font-family:'8bit'}",
    'an invalid use' => "@font-face{font-family:'8bit';src:url(my-font.woff2)}body{font-family:8bit,serif}",
) as $label => $css) {
    $projection = $project($css);
    $assert(array() === array_filter(array_column($projection['theme']['settings']['typography']['fontFamilies'] ?? array(), 'fontFace')), "$label registers no face", $projection['theme']['settings'] ?? null);
    $assert($css === $projection['assets'][0]['content'], "$label stays in the stylesheet", $projection['assets'][0]['content']);
}

if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "Theme.json font family spelling passed\n");
