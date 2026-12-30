<?php
declare(strict_types=1);

/**
 * Captured pages keep text off a phone's edge with their own markup, often a
 * padded box around a column that states no inset itself. The templates the
 * import generates (new pages, listings, 404) keep the same gutter, unless a
 * box the theme already renders around them gives one (#9443).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$page = static fn(string $title, string $css, array $around = array('', '')): string => '<html><head><title>' . $title . '</title><style>*{box-sizing:border-box}body,h1,p{margin:0}.column{max-width:1040px;margin:0 auto}' . $css . '</style></head><body>' . $around[0]
    . '<header class="top"><nav><a href="/">Home</a><a href="/about/">About</a><a href="/team/">Team</a></nav></header>'
    . '<main><div class="outer"><div class="column"><h1>' . $title . '</h1><p>What ' . $title . ' tells its visitors in one sentence.</p></div></div></main><footer><p>Footer</p></footer>' . $around[1] . '</body></html>';
$paths = array('Home' => 'index.html', 'About' => 'about/index.html', 'Team' => 'team/index.html', 'Terms' => 'terms/index.html');
$compile = static function (array $css, array $around = array('', '')) use ($page, $paths): array {
    $files = array();
    foreach (array_keys($paths) as $i => $title) $files[$paths[$title]] = $page($title, $css[$i] ?? end($css), $around);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    // An owner edits the gutter with the preset captured content uses.
    $theme = json_decode((string) (array_column($plan['writes'], null, 'target_path')['theme.json']['payload']['data'] ?? '{}'), true);
    $presets = array();
    foreach ($theme['settings']['spacing']['spacingSizes'] ?? array() as $preset) $presets += array('var:preset|spacing|' . $preset['slug'] => $preset['size'], 'var(--wp--preset--spacing--' . $preset['slug'] . ')' => $preset['size']);
    return array('presets' => $presets, 'templates' => array_column($plan['templates'], 'canonical_block_markup', 'slug'));
};
$cases = array(
    'a gutter from the box around the column' => array('20px', null, array('.outer{padding:0 20px}')),
    'it combines with the header clearance' => array('20px', '90px', array('.outer{padding:0 20px}.top{position:absolute;top:0;left:0;right:0;height:90px;display:flex}')),
    'it shrinks on phones' => array('16px', null, array('.outer{padding:0 60px}@media(max-width:600px){.outer{padding:0 16px}}')),
    'the body already gives it' => array(null, null, array('body{padding:0 20px}')),
    'a padded box the theme renders around them gives it' => array(null, null, array('.cover{padding:16px 20px}'), array('<div class="cover">', '</div>')),
    'pages that reach the edge' => array(null, null, array('')),
    'the entry page alone keeps one' => array(null, null, array('.outer{padding:0 20px}', '')),
    'pages that share none' => array(null, null, array('', '.outer{padding:0 20px}', '.outer{padding:0 32px}', '')),
    'an inset on one side aligns the text' => array(null, null, array('.outer{padding:0 120px 0 0}')),
);
$failures = array();
foreach ($cases as $name => $case) {
    [$expected, $top, $css] = $case;
    ['templates' => $templates, 'presets' => $presets] = $compile($css, $case[3] ?? array('', ''));
    foreach (array('404', 'index', 'authored-page') as $slug) {
        $found = preg_match('~<!-- wp:group (\{[^\n]*?\}) -->\s*<(?:main|div) class="wp-block-group"(?: style="([^"]*)")?>~', $templates[$slug] ?? '', $group);
        $padding = $found ? json_decode($group[1], true)['style']['spacing']['padding'] ?? array() : null;
        $painted = array();
        foreach (array('top', 'right', 'bottom', 'left') as $side) if (preg_match('/(?:^|;)padding-' . $side . ':([^;]+)/', $group[2] ?? '', $value)) $painted[$side] = $value[1];
        $want = array_filter(array('top' => $top, 'right' => $expected, 'left' => $expected));
        $literals = array_intersect($presets, array($expected));
        if (null !== $expected && array() !== $literals && !isset($presets[$padding['left'] ?? ''])) $failures[] = "{$name}: {$slug} does not use the theme's {$expected} spacing preset";
        $resolve = static fn(array $sides): array => array_map(static fn(string $value): string => $presets[$value] ?? $value, $sides);
        $padding = null === $padding ? null : $resolve($padding);
        $painted = $resolve($painted);
        if ($want != $padding || $want != $painted) $failures[] = "{$name}: {$slug} has " . json_encode(array($padding, $painted)) . ', expected ' . json_encode($want);
    }
    if (!isset($case[3]) && str_contains($templates['page'] ?? '', 'padding-left')) $failures[] = "{$name}: the template of captured pages changed";
}
if (array() !== $failures) {
    fwrite(STDERR, "FAIL generated-template-page-gutter\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo "generated-template-page-gutter: passed\n";
