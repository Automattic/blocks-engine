<?php
declare(strict_types=1);

/**
 * A capture records the boxes of a dialog it opened in the `stateBoxTrees`
 * table of `interaction-states.json`. Verified against the state's markup,
 * they fold a neutral wrapper inside the projected dialog, whether its content
 * comes from the report or from the page's unnumbered replay copy. Evidence
 * that is not proven changes nothing, and no node id reaches the output.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';
require __DIR__ . '/../fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};
$json = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$unnumbered = static fn (string $html): string => (string) preg_replace('/ data-blocks-engine-node-id="[^"]*"/', '', $html);

$id = static fn (int $index): string => ' data-blocks-engine-node-id="state-0a1b2c:n' . $index . '"';
$content = '<div class="outer"' . $id(1) . '><div class="inner"' . $id(2) . '><p' . $id(3) . '>First line</p><p' . $id(4) . '>Second line</p></div></div>'
    . '<div class="card"' . $id(5) . '><div class="body"' . $id(6) . '><p' . $id(7) . '>Third line</p><p' . $id(8) . '>Fourth line</p></div></div>';
$markup = '<dialog id="panel" aria-label="Panel" open=""' . $id(0) . '>' . $content . '</dialog>';

/** The capture's entry for the opened dialog: `.outer` is neutral, `.card` paints a background. */
$tree = static function (string $describes, array $viewports = BOX_TREE_FIXTURE_VIEWPORTS): array {
    $nodes = array();
    foreach (range(0, 8) as $index) $nodes['state-0a1b2c:n' . $index] = array('box' => array(100, 100 + 100 * intdiv($index, 5), 300, 80));
    $nodes['state-0a1b2c:n5']['box'] = array(90, 190, 320, 100);
    $nodes['state-0a1b2c:n5']['styles'] = array('background-color' => 'rgb(200, 0, 0)');
    return json_decode(box_tree_fixture_v3(box_tree_fixture_sidecar('interaction-states.json', $describes, $nodes, '', $viewports))['content'], true, 512, JSON_THROW_ON_ERROR);
};

/**
 * @param string $source Where the dialog's content comes from: the `report`, the page's `replay` copy, or a replay
 *        copy with a separate `resting` copy that the page numbered.
 * @param array{ref?: string, tree?: array<string, mixed>} $evidence
 * @return array{path: string, content: string}[]
 */
$files = static function (string $source, array $evidence) use ($markup, $json, $unnumbered): array {
    $plain = $unnumbered($markup);
    $trigger = '<button id="opener" type="button" aria-haspopup="dialog"';
    if ('report' === $source) {
        $body = $trigger . '>Open</button>';
    } else {
        $index = 0;
        $closed = str_replace(' open=""', '', 'resting' === $source
            ? (string) preg_replace_callback('/state-0a1b2c:n/', static function () use (&$index): string { ++$index; return 'n'; }, $markup) : $plain);
        $body = $trigger . ' data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $plain, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog')) . '"'
            . ' data-blocks-engine-capture-disclosure-label="Open" data-blocks-engine-capture-dialog-trigger="key" aria-controls="key" aria-expanded="false">Open</button>'
            . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="key" data-blocks-engine-capture-dialog-panel="key" data-blocks-engine-capture-existing-panel="'
            . $json(array('resting' => array('html' => $closed, 'style' => null, 'class' => null, 'hidden' => true))) . '">' . $closed . '</div>';
    }
    $html = '<!doctype html><html lang="en"><head><style>.outer{font-family:serif}.outer .inner{color:#111}.card{background:#c80000}.card .body{color:#222}</style></head><body><main><h1>Title</h1>' . $body . '</main></body></html>';
    // At rest the page shows nothing of the dialog.
    $hidden = array('box' => array(0, 0, 0, 0));
    $sidecar = box_tree_fixture_sidecar('website/index.html', $html, array_fill_keys(array_map(static fn (int $n): string => 'n' . $n, range(0, 8)), $hidden), 'box-tree/website/index.json');

    $components = captured_components(array(array(
        'status' => 'captured',
        'trigger' => array('selector' => '#opener', 'tag' => 'button', 'id' => 'opener', 'label' => 'Open', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
        'dialog' => array('selector' => '#panel', 'tag' => 'dialog', 'id' => 'panel', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $markup, 'htmlBytes' => strlen($markup), 'htmlTruncated' => false),
    )));
    if (isset($evidence['ref'])) $components[0]['states'][1]['boxTree'] = array('ref' => $evidence['ref']);
    $report = array(
        'schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA,
        'sharedComponents' => array('shared' => $components[0]),
        'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => array(array('ref' => 'shared')))),
    );
    if (isset($evidence['tree'])) $report['stateBoxTrees'] = array('sha256:entry' => $evidence['tree']);

    return array(
        array('path' => 'website/index.html', 'content' => $html),
        $sidecar,
        array('path' => 'capture-receipt.json', 'role' => ArtifactNormalizer::CAPTURE_REPORT_ROLE, 'content' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'role' => ArtifactNormalizer::CAPTURE_REPORT_ROLE, 'content' => (string) json_encode($report, JSON_THROW_ON_ERROR)),
    );
};
$compile = static function (string $source, array $evidence, bool $staged = false) use ($files): array {
    $artifact = array('entrypoint' => 'website/index.html', 'files' => $files($source, $evidence));
    $compiler = new ArtifactCompiler();
    if (! $staged) return $compiler->compile($artifact)->toArray();
    $shared = $compiler->prepareShared($artifact);
    return $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)))->toArray();
};
$groups = static fn (string $blocks, string $class): int => preg_match_all('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\b' . $class . '\b/', $blocks);

$scriptless = array('source_hash' => str_repeat('0', 64), BoxTree::SCRIPTLESS_HASH_KEY => BoxTree::scriptlessHash($markup));
$foreign = $tree($markup);
$foreign['nodes'] = array_combine(array_map(static fn (string $node): string => substr((string) strrchr($node, ':'), 1), array_keys($foreign['nodes'])), $foreign['nodes']);
$resized = array('mobile' => array('width' => 768, 'height' => 844)) + BOX_TREE_FIXTURE_VIEWPORTS;
$ref = 'sha256:entry';
$rows = array(
    'verified evidence' => array(array('ref' => $ref, 'tree' => $tree($markup)), true),
    'the scriptless hash' => array(array('ref' => $ref, 'tree' => array_replace($tree($markup), $scriptless)), true),
    'another markup hash' => array(array('ref' => $ref, 'tree' => $tree($unnumbered($markup))), false),
    'a reference without an entry' => array(array('ref' => 'sha256:missing', 'tree' => $tree($markup)), false),
    'an entry no state names' => array(array('tree' => $tree($markup)), false),
    'page ids in a state entry' => array(array('ref' => $ref, 'tree' => $foreign), false),
    'only one of the viewports' => array(array('ref' => $ref, 'tree' => $tree($markup, array_slice(BOX_TREE_FIXTURE_VIEWPORTS, 0, 1, true))), false),
    'a viewport of another size' => array(array('ref' => $ref, 'tree' => $tree($markup, $resized)), false),
);
foreach (array('report', 'replay', 'resting') as $source) {
    $without = $compile($source, array());
    $base = (string) $without['serialized_blocks'];
    $assert(1 === substr_count($base, '"blocksEngineDialog"') && 2 === $groups($base, '(?:outer|inner)'), "{$source}: without evidence the one dialog keeps both boxes", $base);
    foreach ($rows as $name => [$evidence, $folds]) {
        $result = $compile($source, $evidence);
        $blocks = (string) $result['serialized_blocks'];
        if ($folds) {
            $assert(1 === $groups($blocks, '(?:outer|inner)') && 1 === preg_match('/class="(?=[^"]*\bouter\b)[^"]*\binner\b/', $blocks), "{$source}, {$name}: the neutral wrapper folds into its child", $blocks);
            $assert(2 === $groups($blocks, '(?:card|body)'), "{$source}, {$name}: the painted wrapper stays", $blocks);
        } else {
            $assert($base === $blocks && $without['assets'] === $result['assets'], "{$source}, {$name}: the output is what it is without evidence", $blocks);
        }
        $assert(1 === substr_count($blocks, '"blocksEngineDialog"') && 1 === substr_count($blocks, 'First line') && ! str_contains($blocks, 'captured-dialog-'), "{$source}, {$name}: both states are one dialog", $blocks);
        $output = (string) json_encode(array_diff_key($result, array('source_reports' => true)), JSON_UNESCAPED_SLASHES);
        $assert(! str_contains($output, 'state-0a1b2c') && ! str_contains($blocks, BoxTree::NODE_ATTRIBUTE), "{$source}, {$name}: no node id reaches the output", $blocks);
    }
    $staged = (string) $compile($source, $rows['verified evidence'][0], true)['serialized_blocks'];
    $assert($staged === (string) $compile($source, $rows['verified evidence'][0])['serialized_blocks'], "{$source}: staged compilation reads the same evidence", $staged);
}

if (0 !== $failures) exit(1);
echo "box-tree-captured-dialog-state: ok\n";
