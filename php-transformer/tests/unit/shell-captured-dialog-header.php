<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Three routes share one header and footer inside the captured document's
// wrapper, where the capture's dialogs are mounted too. One route also opens a
// captured image viewer, whose panel has a header and a footer of its own.
// Those belong to the dialog, not to the site.
$panel = 'data-blocks-engine-capture-dialog-0';
$viewer = '<button type="button" id="enlarge" aria-controls="' . $panel . '" data-blocks-engine-capture-dialog-trigger="' . $panel . '">Enlarge</button>'
    . '<dialog id="viewer" aria-label="Image viewer" data-blocks-engine-capture-dialog-panel="' . $panel . '"><header class="viewer-bar"><p>Viewer title</p></header>'
    . '<p>Enlarged picture</p><footer class="viewer-end"><p>Viewer caption</p></footer>'
    . '<button type="button" data-blocks-engine-capture-dialog-close="' . $panel . '">Close</button></dialog>';
$page = static fn(string $title, string $extra = ''): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><div class="frame">'
    . '<header class="site-bar"><p>Example Studio</p><nav><a href="/">Home</a> <a href="/about/">About</a> <a href="/lamp/">Lamp</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>About the ' . strtolower($title) . '.</p>' . $extra . '</main>'
    . '<footer class="site-end"><p>Example Studio, Main Street 1</p></footer></div></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => array(
    array('path' => 'website/index.html', 'content' => $page('Home')),
    array('path' => 'website/about/index.html', 'content' => $page('About')),
    array('path' => 'website/lamp/index.html', 'content' => $page('Lamp', $viewer)),
)))->toWordPressSitePlanView()['wordpress_site_plan'];

foreach (array('header' => 'site-bar', 'footer' => 'site-end') as $area => $class) {
    $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']));
    $assert(array($area) === array_column($parts, 'slug'), "one shared $area part, got: " . implode(', ', array_column($parts, 'slug')));
    $assert(3 === count($parts[0]['provenance']['sources'] ?? array()), "the $area part serves every route");
    $assert(!str_contains($parts[0]['canonical_block_markup'], 'viewer-'), "the $area part holds nothing of the dialog");
    foreach (array_merge($plan['pages'], $plan['templates']) as $document) {
        $assert(!str_contains($document['canonical_block_markup'], $class), $document['slug'] . ": no copy of the $area");
    }
}
$lamp = implode('', array_column(array_filter(array_merge($plan['pages'], $plan['templates']), static fn(array $document): bool => str_contains($document['canonical_block_markup'], '"blocksEngineDialog"')), 'canonical_block_markup'));
foreach (array('Viewer title', 'Enlarged picture', 'Viewer caption') as $text) $assert(1 === substr_count($lamp, $text), "the dialog keeps: $text");
echo "shell-captured-dialog-header: ok\n";
