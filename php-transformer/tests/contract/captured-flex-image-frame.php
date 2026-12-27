<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $extra = '', array $hostBox = array(), string $hostAttrs = ''): array {
    $html = '<html><head><link rel="stylesheet" href="tiles.css"></head><body><main>'
        . '<div class="tile-frame" data-blocks-engine-node-id="f"><photo-renderer class="photo-host" data-blocks-engine-node-id="h" ' . $hostAttrs . '>'
        . '<img src="bread.jpg" alt="Sourdough" data-blocks-engine-node-id="i"></photo-renderer></div></main></body></html>';
    $css = '.tile-frame{display:flex;width:240px;height:160px;overflow:hidden;border-radius:6px}'
        . '.photo-host{display:block;width:100%;height:100%;overflow:hidden}.tile-frame .photo-host{opacity:.8}'
        . '.photo-host img{width:100%;height:100%;max-width:100%;object-fit:cover}' . $extra;
    $box = array(0, 0, 240, 160);
    return (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'tiles.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'f' => array('box' => $box, 'styles' => array('display' => 'flex', 'border-radius' => '6px', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden')),
            'h' => $hostBox + array('box' => $box, 'styles' => array('opacity' => '0.8', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden')),
            'i' => array('box' => $box, 'styles' => array('object-fit' => 'cover', 'display' => 'inline')),
        )),
    )))->toArray();
};
$folded = static fn (array $result): bool => 1 === preg_match('/<figure\b[^>]*class="[^"]*\btile-frame\b/', $result['serialized_blocks']);
$result = $compile();
if (!$folded($result)) throw new RuntimeException('The captured clipping frame should become the editable image figure.');
$css = implode("\n", array_column($result['assets'], 'content'));
foreach (array('opacity:.8', 'max-width:100%') as $declaration) {
    if (!preg_match('/[^{}]*blocks-engine-attribute-[^{}]*>\s*(?:img|:where\(img\))[^{}]*\{[^{}]*' . preg_quote($declaration, '/') . '/', $css)) {
        throw new RuntimeException('The flattened host rule did not reach the image: ' . $declaration);
    }
}
foreach (array(
    $compile('@media(max-width:450px){.photo-host{padding:5px}}'),
    $compile('.photo-host::before{content:"Decoration"}'),
    $compile('.tile-frame > img{opacity:.4}'),
    $compile('.photo-host img{opacity:.5}'),
    $compile('', array('viewports' => array('mobile' => array('box' => array(0, 0, 220, 160))))),
    $compile('', array(), 'role="button"'),
) as $kept) {
    if ($folded($kept)) throw new RuntimeException('A host with an independent box, paint, or identity cannot share the figure.');
}

echo "captured-flex-image-frame: passed\n";
