<?php
declare(strict_types=1);

/**
 * A call-to-action in a collapsing header menu, hidden at rest and shown by a
 * desktop media rule, defines the theme's button element: a new button looks
 * like it. Its label is an inner element that states its own text style, so
 * the element takes the label's text style and not the link's.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = 'body{font-family:Georgia,serif;font-size:16px;color:#222}a{color:#007bff;text-decoration:none}a:hover{color:#0056b3}'
    . '.menu{display:none}@media(min-width:992px){.menu{display:flex!important}}'
    . '.cta{display:inline-block;border-radius:21px;padding:10px 24px;background-color:#b3440c}.cta:hover{background-color:#7a2e08}'
    . '.cta div{color:#fff;font-size:14px;font-weight:500}';
$files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'work/index.html' => 'Work') as $path => $name) {
    $files[] = array('path' => $path, 'kind' => 'html', 'content' => '<html><head><title>' . $name . '</title><link rel="stylesheet" href="/s.css"></head><body>'
        . '<header><div class="menu"><a class="cta" href="/contact/"><div>Contact</div></a></div></header>'
        . '<main><h1>' . $name . '</h1><p>About ' . strtolower($name) . '.</p></main></body></html>');
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$presets = array();
foreach (array('color' => $theme['settings']['color']['palette'] ?? array(), 'font-size' => $theme['settings']['typography']['fontSizes'] ?? array()) as $kind => $entries) {
    foreach ($entries as $entry) $presets['var:preset|' . $kind . '|' . $entry['slug']] = $entry['color'] ?? $entry['size'];
}
$button = $theme['styles']['elements']['button'] ?? array();
$value = static fn (?string $value): ?string => $presets[$value ?? ''] ?? $value;
$actual = array(
    'radius' => $button['border']['radius'] ?? null,
    'background' => $value($button['color']['background'] ?? null),
    'hover background' => $value($button[':hover']['color']['background'] ?? null),
    'text' => $value($button['color']['text'] ?? null),
    'hover text' => $value($button[':hover']['color']['text'] ?? null),
    'size' => $value($button['typography']['fontSize'] ?? null),
    'weight' => $button['typography']['fontWeight'] ?? null,
);
$expected = array('radius' => '21px', 'background' => '#b3440c', 'hover background' => '#7a2e08', 'text' => '#ffffff', 'hover text' => null, 'size' => '14px', 'weight' => '500');
if ($expected !== $actual) {
    fwrite(STDERR, 'collapsed-menu-button-look: ' . json_encode($actual) . "\n");
    exit(1);
}
echo "collapsed-menu-button-look: ok\n";
