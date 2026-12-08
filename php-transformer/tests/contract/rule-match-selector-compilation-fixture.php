<?php
declare(strict_types=1);

// Compiles the captured rule-match fixture (tests/fixtures/rule-match-capture,
// a data-liberation-agent capture whose box-tree sidecar carries a
// `blocks-engine/rule-matches/v1` table) twice: with the sidecar, and without
// it. Prints both renderings and their shipped CSS for the browser check.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$root = dirname(__DIR__) . '/fixtures/rule-match-capture/';
$compile = static function (bool $withTable) use ($root): array {
    $files = array(
        array('path' => 'website/index.html', 'kind' => 'html', 'content' => (string) file_get_contents($root . 'website/index.html')),
        array('path' => 'website/assets/site.css', 'kind' => 'css', 'content' => (string) file_get_contents($root . 'website/assets/site.css')),
    );
    if ($withTable) {
        $files[] = array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => (string) file_get_contents($root . 'website/box-tree/index.json'));
    } else {
        // The same capture without its `rule_matches` table: only the
        // compilation this fixture tests differs between the two runs.
        $tree = json_decode((string) file_get_contents($root . 'website/box-tree/index.json'), true);
        unset($tree['rule_matches']);
        $files[] = array('path' => 'website/box-tree/index.json', 'kind' => 'json', 'content' => json_encode($tree));
    }
    $result = (new ArtifactCompiler())->compile(array('files' => $files, 'entry' => 'website/index.html'))->toArray();
    $css = '';
    foreach ($result['assets'] as $asset) {
        if (str_ends_with((string) ($asset['path'] ?? ''), '.css')) $css .= $asset['content'] . "\n";
    }
    return array('css' => $css, 'blocks' => $result['serialized_blocks']);
};

$tree = json_decode((string) file_get_contents($root . 'website/box-tree/index.json'), true);
echo json_encode(array(
    'viewports' => $tree['viewports'],
    'compiled' => $compile(true),
    'baseline' => $compile(false),
));
