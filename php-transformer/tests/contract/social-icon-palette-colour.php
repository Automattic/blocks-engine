<?php
declare(strict_types=1);

/**
 * Social icons painted in a palette colour follow that palette colour: the
 * block names the preset, which core renders as a class over the inline copy
 * of the value. A colour outside the palette, and one an `!important` source
 * rule could still decide, stay literal.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$icon = '<svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor"><path d="M4 4h16v16H4z"/></svg>';
$compile = static function (string $iconColor, string $extra = '') use ($icon): array {
    $links = '';
    foreach (array('instagram', 'facebook') as $service) $links .= '<li class="mark"><a href="https://www.' . $service . '.com/studio" aria-label="' . ucfirst($service) . '">' . $icon . '</a></li>';
    $html = '<!doctype html><html><head><style>body{background:#fff;color:#222}h2{color:#db6c10}.act{background:#db6c10;color:#fff;padding:10px}'
        . '.marks{display:flex;gap:12px;list-style:none;margin:0;padding:0}.marks a{color:' . $iconColor . '}' . $extra . '</style></head><body><main><h1>Studio</h1><h2>Prices</h2><p>Text</p><h2>Hours</h2><p>Text</p>'
        . '<a class="act" href="/book">Book</a><ul class="marks">' . $links . '</ul></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
    if (1 !== preg_match('/<!-- wp:social-links (\{.*?\}) -->/s', $plan['pages'][0]['canonical_block_markup'], $match)) throw new RuntimeException('The icon row is a social links block.');
    foreach ($plan['writes'] as $write) if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    return array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), array_column($theme['settings']['color']['palette'], 'color', 'slug'));
};

$failures = array();
[$attributes, $palette] = $compile('#db6c10');
if ('#db6c10' !== ($palette[$attributes['iconColor'] ?? ''] ?? null)) $failures[] = 'a palette colour names no preset: ' . json_encode($attributes);
if (isset($attributes['customIconColor']) || '#db6c10' !== ($attributes['iconColorValue'] ?? null)) $failures[] = 'the preset is not saved as the colour picker saves it: ' . json_encode($attributes);
foreach (array(
    'a colour outside the palette' => array('#1b5a5e', ''),
    'a colour an important rule could still decide' => array('#db6c10', '@media(max-width:600px){.mark{color:#222!important}}'),
) as $case => [$color, $extra]) {
    [$attributes] = $compile($color, $extra);
    if (isset($attributes['iconColor']) || $color !== ($attributes['customIconColor'] ?? null)) $failures[] = $case . ' does not stay literal: ' . json_encode($attributes);
}

if (array() !== $failures) {
    fwrite(STDERR, "social-icon-palette-colour:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "social-icon-palette-colour: ok\n";
