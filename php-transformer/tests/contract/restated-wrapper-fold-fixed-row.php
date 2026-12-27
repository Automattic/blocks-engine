<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $extraCss = '', bool $differentMobileBox = false): array {
    $html = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>'
        . '<h1>Workshop schedule</h1><div class="slot" data-blocks-engine-node-id="p">'
        . '<span class="badge-row" data-blocks-engine-node-id="w"><span class="badge-box" data-blocks-engine-node-id="c">'
        . '<span class="badge-face" data-blocks-engine-node-id="f"><img src="badge.png" alt="Evening class"></span></span></span></div>'
        . '<p>Reserve a seat.</p></main></body></html>';
    $css = '.slot{display:block;width:36px}.badge-row{display:flex;align-items:center;color:#345}'
        . '.badge-box{display:inline-block;width:36px;height:36px;position:relative}'
        . '.badge-face{display:block;width:100%;height:100%;overflow:hidden;border-radius:50%}' . $extraCss;
    $box = array(8, 64, 36, 36);
    $nodes = array(
        'p' => array('box' => $box),
        'w' => array('box' => $box, 'styles' => array('display' => 'flex', 'flex-direction' => 'row', 'align-items' => 'center')),
        'c' => array('box' => $box, 'styles' => array('width' => '36px', 'height' => '36px', 'position' => 'relative')),
        'f' => array('box' => $box, 'styles' => array('width' => '36px', 'height' => '36px', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden', 'border-radius' => '50%')),
    );
    if ($differentMobileBox) $nodes['w']['viewports']['mobile']['box'] = array(8, 64, 38, 36);
    return (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'site.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray();
};

$folded = static fn (array $result): bool => 1 === preg_match('/<div class="(?=[^"]*\bbadge-row\b)(?=[^"]*\bbadge-box\b)[^"]*"/', (string) $result['serialized_blocks']);
$result = $compile();
if (! $folded($result) || ! str_contains(json_encode($result['source_reports'], JSON_THROW_ON_ERROR), 'display:flow-root!important')) {
    fwrite(STDERR, "A fixed-size sole item should take the row's hooks and retain its formatting context.\n");
    exit(1);
}
foreach (array(
    $compile('@media (min-width: 500px) and (max-width: 800px){.badge-box{width:48px}}'),
    $compile('.badge-row::before{content:"New"}'),
    $compile('', true),
) as $result) {
    if ($folded($result)) {
        fwrite(STDERR, "A row with unproven geometry or a second item should keep its wrapper.\n");
        exit(1);
    }
}
echo "restated-wrapper-fold-fixed-row: ok\n";
