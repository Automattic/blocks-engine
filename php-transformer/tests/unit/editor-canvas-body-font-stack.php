<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page's body `font` shorthand names a font stack that shares its first
// family with a site preset but not its fallbacks. The front end keeps the
// authored stack: a defined preset with a different stack would change the
// rendered family list. The editor canvas restates the same body rule, so it
// must render the same stack, not the preset's.
$shared = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><main><h1>' . $title . '</h1><p>Text</p></main></body></html>';
$files = array(
    'style.css' => 'body{margin:0;background:#faf8f2;color:#192b2b;font-family:Arial,sans-serif}h1{font-family:Georgia,"Times New Roman",serif}',
    'index.html' => $shared('Home'),
    'about/index.html' => $shared('About'),
    'notes/index.html' => $shared('Notes'),
    'landing/index.html' => '<!doctype html><html><head><title>Landing</title><style>body{margin:0;background:#f6f4ee;color:#202a36;font:18px/1.7 Georgia,serif}</style></head><body><main><h1>Landing</h1><p>Own design</p></main></body></html>',
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->sourceReports['wordpress_site_plan'];

$presets = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    foreach (json_decode($write['payload']['data'], true)['settings']['typography']['fontFamilies'] ?? array() as $family) $presets[$family['slug']] = $family['fontFamily'];
}
$georgia = array_search('Georgia,"Times New Roman",serif', $presets, true);
if (false === $georgia) throw new RuntimeException('the shared heading stack needs a font-family preset: ' . json_encode($presets));

// The restatement may move to an editor-only extract or stay in the page's
// own sheet, so read every stylesheet the page compiles.
$css = implode("\n", array_map(static fn(array $asset): string => (string) $asset['content'], array_filter($plan['assets'] ?? array(), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
if (!preg_match('/body:not\([^)]*\)\{[^}]*#f6f4ee[^}]*\}/', $css, $frontend) || !str_contains($frontend[0], 'Georgia,serif') || str_contains($frontend[0], '--font-family--' . $georgia)) throw new RuntimeException('the front end keeps the authored body stack: ' . $css);

// Every editor-canvas body family the page states must render the authored stack.
preg_match_all('/body\.editor-styles-wrapper[^{]*\{([^}]*)\}/', $css, $rules);
$stated = false;
foreach ($rules[1] as $body) {
    if (!preg_match('/(?:^|;)\s*font(?:-family)?\s*:([^;]*)/', $body, $font)) continue;
    $stated = true;
    if (str_contains($font[1], '--font-family--' . $georgia)) throw new RuntimeException('the editor canvas renders the preset stack instead of the authored body stack: ' . $body);
    if (!str_contains($font[1], 'Georgia,serif')) throw new RuntimeException('the editor canvas body font lost the authored stack: ' . $body);
}
if (!$stated) throw new RuntimeException('the editor canvas restates the page body font: ' . $css);

fwrite(STDOUT, "Editor canvas body font stack: passed\n");
