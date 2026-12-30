<?php
declare(strict_types=1);

/**
 * A box-tree sidecar belongs to one page, so a site with more evidence than
 * the report total allows still opens a painted disclosure on every page. The
 * report total keeps bounding everything else, and each sidecar keeps its own
 * size limit and its binding to the exact document it describes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;

$failures = array();
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1>'
    . '<div class="filter" data-blocks-engine-node-id="root"><button type="button" data-blocks-engine-node-id="toggle" aria-expanded="false" aria-controls="panel">Category</button>'
    . '<div data-blocks-engine-node-id="wrap"><div id="panel" data-blocks-engine-node-id="panel"><p>Hardware (1)</p><p>Labels (4)</p></div></div></div></main></body></html>';
$sidecar = static function (string $path, string $html): string {
    $nodes = array();
    foreach (array('root' => 217, 'toggle' => 51, 'wrap' => 166, 'panel' => 166) as $id => $height) {
        $box = array('border_box' => array('x' => 0.0, 'y' => 0.0, 'width' => 264.0, 'height' => (float) $height), 'used_styles' => array('display' => 'block', 'visibility' => 'visible', 'position' => 'static'));
        $nodes[$id] = array('children' => array(), 'viewports' => array('desktop' => $box, 'mobile' => $box));
    }
    return json_encode(array('schema' => 'blocks-engine/box-tree/v2', 'source_path' => $path, 'source_hash' => hash('sha256', $html), 'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)), 'nodes' => $nodes), JSON_THROW_ON_ERROR);
};
$names = array('index', 'goods/labels', 'goods/tools');
$files = array();
foreach ($names as $name) {
    $files["website/$name.html"] = $page(ucfirst(basename($name)));
    $files["website/box-tree/$name.json"] = $sidecar("website/$name.html", $files["website/$name.html"]);
}
$artifactOf = static function (array $files, bool $referenced = false, array $limits = array('max_report_total_bytes' => 1), array $extra = array()): array {
    $rows = array();
    foreach ($files as $path => $content) {
        $rows[] = array('path' => $path) + ($referenced
            ? array('payload_reference' => array('schema' => 'blocks-engine/payload-reference/v1', 'id' => $path, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)))
            : array('content' => $content)) + $extra;
    }
    return array('entrypoint' => 'website/index.html', 'compiler_limits' => $limits, 'files' => $rows);
};
$readerOf = static fn (array $files): PayloadReader => new class($files) implements PayloadReader {
    /** @var list<string> */
    public array $reads = array();
    public function __construct(private array $files) {}
    public function read(array $reference): string
    {
        $this->reads[] = $reference['id'];
        return $this->files[$reference['id']];
    }
};
$staged = static function (array $artifact, ?PayloadReader $reader): array {
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($artifact, $reader);
    $receipts = array();
    foreach ($compiler->preparePages($artifact, $shared, $reader) as $plan) {
        foreach ((new ArtifactCompiler())->compilePreparedPages($shared, array($plan), $reader) as $receipt) $receipts[] = $receipt;
    }
    return array($compiler->compose($shared, $receipts, $reader)->toArray(), $shared, $receipts);
};
$openPages = static function (array $result): array {
    $open = array();
    foreach ($result['source_reports']['compiled_site']['pages'] ?? array() as $document) {
        $blocks = (string) ($document['block_markup'] ?? '');
        $open[(string) ($document['source_path'] ?? '')] = str_contains($blocks, '"showContent":true');
    }
    ksort($open);
    return $open;
};
$codes = static fn (array $result): array => array_count_values(array_column($result['diagnostics'] ?? array(), 'code'));
$everyPage = array_fill_keys(array('website/goods/labels.html', 'website/goods/tools.html', 'website/index.html'), true);

// Every transport reads every page's evidence although the total is one byte.
$inline = (new ArtifactCompiler())->compile($artifactOf($files))->toArray();
$reader = $readerOf($files);
[$referenced, $shared, $receipts] = $staged($artifactOf($files, true), $reader);
[$stagedInline] = $staged($artifactOf($files), null);
foreach (array('inline' => $inline, 'staged inline' => $stagedInline, 'staged references' => $referenced) as $label => $result) {
    $check($everyPage === $openPages($result), "$label: every page must keep its painted panel open, got " . json_encode($openPages($result)));
    $check(!isset($codes($result)['artifact_report_total_too_large']), "$label: no page sidecar may be charged to the report total");
}
$markup = static fn (array $result): array => array_column($result['source_reports']['compiled_site']['pages'], 'block_markup', 'source_path');
$check($markup($inline) == $markup($referenced) && $markup($inline) == $markup($stagedInline), 'Every transport must emit the same markup.');

// Neither the shared plan nor a receipt keeps a page's node table.
$check(!str_contains(serialize($shared), '"border_box":{'), 'The shared plan must not hold page sidecar contents.');
$check(!str_contains(serialize($receipts), '"border_box":{'), 'A compiled receipt must not hold its sidecar contents.');

// The size of one sidecar is still bounded.
$limit = strlen($files['website/box-tree/index.json']) - 1;
foreach (array(false, true) as $byReference) {
    [$result] = $staged($artifactOf($files, $byReference, array('max_report_file_bytes' => $limit)), $byReference ? $readerOf($files) : null);
    $check(false === $openPages($result)['website/index.html'], 'A sidecar over the per-file limit must be refused' . ($byReference ? ' by reference.' : '.'));
}

// Anything that is not one page's own sidecar is still charged to the total.
$normalizer = new ArtifactNormalizer();
$dropped = static fn (array $artifact): array => array_values(array_map(static fn (array $row): string => $row['context']['path'], array_filter($normalizer->normalize($artifact)['diagnostics'], static fn (array $row): bool => 'artifact_report_total_too_large' === $row['code'])));
$strays = array(
    'no such page' => array('website/box-tree/missing.json', $sidecar('website/missing.html', '')),
    'names another page' => array('website/box-tree/goods/labels.json', $sidecar('website/index.html', $files['website/index.html'])),
    'second copy' => array('copy/box-tree/index.json', $files['website/box-tree/index.json']),
    'malformed' => array('website/box-tree/index.json', '{"source_path":'),
);
foreach ($strays as $label => [$path, $content]) {
    $check(array($path) === $dropped($artifactOf(array($path => $content) + $files)), "$label: must stay on the report total");
    // A caller cannot claim page ownership for it.
    $claimed = $artifactOf(array($path => $content) + $files, true, array('max_report_total_bytes' => 1), array('box_tree_document' => 'website/index.html'));
    $strayReader = $readerOf(array($path => $content) + $files);
    $plan = (new ArtifactCompiler())->prepareShared($claimed, $strayReader);
    $check(!isset($plan['analysis']['sidecar_sources'][$path]), "$label: a claimed owner must be ignored");
}
$reports = array('entrypoint' => 'website/index.html', 'reports' => array('a.json')) + $artifactOf(array('a.json' => '{"note":"evidence"}') + $files);
$check(array('a.json') === $dropped($reports), 'A declared report must stay on the report total.');

// Evidence for other bytes, or bytes that are not the referenced ones, is refused.
$stale = $files;
$stale['website/box-tree/index.json'] = $sidecar('website/index.html', 'other bytes');
[$result] = $staged($artifactOf($stale, true), $readerOf($stale));
$check(false === $openPages($result)['website/index.html'], 'Stale evidence must not open the panel.');
$swapped = $files;
$swapped['website/box-tree/index.json'] = str_replace('264', '265', $files['website/box-tree/index.json']);
$plans = (new ArtifactCompiler())->preparePages($artifactOf($files, true), $shared, $readerOf($files));
try {
    foreach ($plans as $plan) (new ArtifactCompiler())->compilePreparedPages($shared, array($plan), $readerOf($swapped));
    $check(false, 'Changed payload bytes must be refused.');
} catch (InvalidArgumentException $error) {
    $check(str_contains($error->getMessage(), 'do not match the payload reference'), 'Changed payload bytes: ' . $error->getMessage());
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Page sidecar beyond report total passed\n";
