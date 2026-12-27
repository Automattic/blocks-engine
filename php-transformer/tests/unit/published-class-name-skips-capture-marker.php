<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A capture marks elements with engine classes of its own (an element only the
// desktop document has). A published class is named for what its element is, so
// the marker names nothing: its text would only be repeated in every selector.
$css = '.stage p{color:#234}.stage p:hover{color:#456}.stage>div{padding:4px}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>'
    . '<section class="data-blocks-engine-capture-desktop-only stage"><div class="data-blocks-engine-capture-desktop-only"><p class="data-blocks-engine-capture-desktop-only">One</p><p>Two</p></div></section>'
    . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => 'sample', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
$published = array();
foreach ($plan['writes'] as $write) {
    if (is_string($write['payload']['data'] ?? null)) preg_match_all('/(?<![\w-])sample-[\w-]+/', $write['payload']['data'], $names) && $published = array_merge($published, $names[0]);
}
foreach ($plan['pages'] as $page) preg_match_all('/(?<![\w-])sample-[\w-]+/', $page['canonical_block_markup'], $names) && $published = array_merge($published, $names[0]);
$published = array_values(array_unique($published));
if (array() === $published) throw new RuntimeException('The fixture publishes class names');
$marked = preg_grep('/capture/', $published);
if (array() !== $marked) throw new RuntimeException('No published class is named after a capture marker: ' . implode(' ', $marked));
echo "Published class names skip capture markers\n";
