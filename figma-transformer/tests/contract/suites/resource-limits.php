<?php

declare(strict_types=1);

use Automattic\BlocksEngine\FigmaTransformer\Compression\ZstdCapability;
use Automattic\BlocksEngine\FigmaTransformer\Compression\ZstdCommandDecoder;
use Automattic\BlocksEngine\FigmaTransformer\FigFile\FigArchiveReader;
use Automattic\BlocksEngine\FigmaTransformer\FigFile\FigKiwiDecoder;
use Automattic\BlocksEngine\FigmaTransformer\Html\ChildLayerCompositionResolver;
use Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlAssetRegistry;
use Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlValueFormatter;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphFrameInspector;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphIndex;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphPagePlanner;

require_once __DIR__ . '/../SyntheticFigKiwiFixtureBuilder.php';

$codes = static fn (array $result): array => array_column($result['diagnostics'], 'code');
// Exclude one-time class loading from the parser's memory measurement.
blocks_engine_figma_transformer_transform_file('');
foreach ( array(
    array(SyntheticFigKiwiFixtureBuilder::zlibChunk(str_repeat(' ', 4194304)), array('max_zlib_inflated_bytes' => 1024), 'figma_transformer_kiwi_zlib_inflate_limit'),
    array(SyntheticFigKiwiFixtureBuilder::zlibChunk(str_repeat(' ', 1025)), array('max_zlib_inflated_bytes' => 1024), 'figma_transformer_kiwi_zlib_inflate_limit'),
    array(str_repeat(pack('V', 0), 32768), array(), 'figma_transformer_kiwi_chunk_count_limit'),
) as [$chunkTable, $options, $expected] ) {
    $path = SyntheticFigKiwiFixtureBuilder::figArchive(SyntheticFigKiwiFixtureBuilder::canvas(array($chunkTable)));
    try {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $result = blocks_engine_figma_transformer_transform_file($path, $options);
        $assert(memory_get_peak_usage() - $before < 2097152, $expected . '-bounded-peak');
        $assert('decode_failed' === $result['status'] && in_array($expected, $codes($result), true), $expected);
        $assert(count($result['diagnostics']) <= 34, $expected . '-bounded-diagnostics');
    } finally {
        unlink($path);
    }
}

$decoder = new FigKiwiDecoder();
foreach ( array(
    array('array-count', 'MESSAGE', 'Empty', true, "\x01" . SyntheticFigKiwiFixtureBuilder::wireVarint(0xffffffff) . "\x00"),
    array('zero-width', 'MESSAGE', 'Empty', true, "\x01\x01\x00"),
    array('struct-cycle', 'STRUCT', 'Message', false, ''),
    array('message-depth', 'MESSAGE', 'Message', false, str_repeat("\x01", 70) . str_repeat("\x00", 71)),
) as [$rule, $kind, $type, $array, $payload] ) {
    $schema = array('definitions' => array(
        array('name' => 'Message', 'kind' => $kind, 'fields' => array(array('name' => 'nodeChanges', 'type' => $type, 'is_array' => $array, 'value' => 1))),
        array('name' => 'Empty', 'kind' => 'STRUCT', 'fields' => array()),
    ));
    foreach ( array('decodeMessage' => 'message', 'decodeMessageSelective' => 'message', 'inventorySkippedFieldsSelective' => 'inventory', 'inspectNodeGate' => 'gate') as $method => $key ) {
        $result = $decoder->$method($payload, $schema);
        $assert(null === $result[$key] && in_array('figma_transformer_kiwi_message_decode_failed', $codes($result), true), $method . '-' . $rule);
    }
    $skip = $decoder->decodeMessageSelective($payload, $schema, 'Message', array('Message' => array()));
    $assert(null === $skip['message'] && in_array('figma_transformer_kiwi_message_decode_failed', $codes($skip), true), 'skip-' . $rule);
}

$canvas = SyntheticFigKiwiFixtureBuilder::canvas(array());
$inner = SyntheticFigKiwiFixtureBuilder::wrapperArchive($canvas);
$outer = SyntheticFigKiwiFixtureBuilder::figArchive($canvas, array('nested.fig' => file_get_contents($inner)));
try {
    $result = blocks_engine_figma_transformer_transform_file($outer);
    $assert('decode_failed' === $result['status'] && in_array('figma_transformer_nested_fig_depth_limit', $codes($result), true), 'archive-wrapper-depth');
    $assert(null === (new FigArchiveReader())->hydrateAssetContent($outer, array('id' => 'synthetic')), 'archive-hydration-wrapper-depth');
} finally {
    unlink($inner);
    unlink($outer);
}

$source = array('nodes' => array(array('id' => 'page', 'type' => 'FRAME', 'width' => 320, 'height' => 240, 'children' => array(
    array('id' => 'rect-a', 'type' => 'RECTANGLE', 'asset_id' => 'a', 'width' => 30, 'height' => 30),
    array('id' => 'rect-b', 'type' => 'RECTANGLE', 'asset_id' => 'b', 'x' => 32, 'width' => 30, 'height' => 30),
))));
$path = SyntheticFigKiwiFixtureBuilder::wrapperArchive(SyntheticFigKiwiFixtureBuilder::canvas(array(SyntheticFigKiwiFixtureBuilder::jsonZlibChunk($source))), array(
    'images/00-unused' => 'unused', 'images/a' => 'first!', 'images/b' => 'second',
));
try {
    $result = blocks_engine_figma_transformer_transform_file($path, array('max_archive_asset_content_bytes' => 10, 'max_archive_asset_hydration_bytes' => 8));
    $assert(array('assets/a.bin') === array_column($result['assets'], 'path') && in_array('archive_asset_content_omitted', $codes($result), true), 'archive-lazy-aggregate-limit');
} finally {
    unlink($path);
}

$adapter = new ZstdCapability(static fn (): string => 'decoded test bytes');
$result = $adapter->uncompress('', 'Contract', 0, array('max_decoded_bytes' => 4));
$assert(null === $result['data'] && in_array('figma_transformer_zstd_inflate_limit', $codes($result), true), 'zstd-adapter-output-cap');
$command = new ZstdCapability(new ZstdCommandDecoder(array(PHP_BINARY, '-r', 'echo str_repeat("x", 262144);')));
$result = $command->uncompress('', 'Contract', 0, array('max_decoded_bytes' => 1024));
$assert(null === $result['data'] && in_array('figma_transformer_zstd_command_output_preflight_failed', $codes($result), true), 'zstd-command-output-cap');
$assert(1025 === ($result['diagnostics'][1]['context']['decoded_bytes'] ?? null), 'zstd-command-stops-at-overflow-sentinel');

// A streaming Zstandard sample without a declared decoded size.
$streamingFrame = hex2bin('28b52ffd04384d00001030300100fbf70116b6bf066f');
$native = new ZstdCapability();
if ( 'ext-zstd' === $native->status()['provider'] ) {
    foreach ( array(zstd_compress(str_repeat('x', 4096)), $streamingFrame) as $frame ) {
        $result = $native->uncompress($frame, 'Contract', 0, array('max_decoded_bytes' => 1024));
        $assert(null === $result['data'] && in_array('figma_transformer_zstd_inflate_limit', $codes($result), true), 'zstd-native-output-cap');
    }
}

$inspector = new ScenegraphFrameInspector();
$planner = new ScenegraphPagePlanner();
foreach ( array('FRAME', 'SECTION', 'COMPONENT', 'INSTANCE', 'pair') as $type ) {
    $nodes = array(
        array('id' => 'a', 'type' => 'pair' === $type ? 'SECTION' : $type, 'parent' => 'pair' === $type ? 'b' : 'a'),
        array('id' => 'b', 'type' => 'pair' === $type ? 'SECTION' : 'FRAME', 'parent' => 'a', 'width' => 1200, 'height' => 800),
    );
    foreach ( array($inspector->inspect(array('nodes' => $nodes)), $planner->plan(array('nodes' => $nodes))) as $result ) {
        $assert(in_array('scenegraph_parent_cycle', $codes($result), true), 'parent-cycle-' . $type);
    }
}
$chain = array();
for ( $i = 0; $i < 20000; ++$i ) {
    $chain[] = array('id' => 'n:' . $i, 'parent' => 'n:' . ($i - 1), 'type' => 'GROUP');
}
$index = (new ScenegraphIndex())->build(array('nodes' => $chain));
$assert(count($index['nodes']) === count($chain) && in_array('scenegraph_depth_limit', $codes($index), true), 'index-bounds-deep-parent-chains');
unset($index, $chain);

$components = array();
for ( $i = 0; $i < 7; ++$i ) {
    $children = array();
    if ( $i < 6 ) {
        for ( $j = 0; $j < 3; ++$j ) {
            $children[] = array('id' => 'nested:' . $i . ':' . $j, 'type' => 'INSTANCE', 'componentId' => 'master:' . ($i + 1));
        }
    }
    $components[] = array('id' => 'master:' . $i, 'type' => 'COMPONENT', 'children' => $children);
}
$result = (new ScenegraphNormalizer())->normalize(array('nodes' => $components), array('max_instance_expansion_nodes' => 50));
$assert(in_array('figma_instance_expansion_limit', $codes($result), true), 'instance-expansion-node-budget');

$frames = array(array('id' => 'page', 'type' => 'CANVAS'));
for ( $i = 0; $i < 330; ++$i ) {
    $frames[] = array('id' => 'frame:' . $i, 'type' => 'FRAME', 'name' => str_repeat('sample ', 512) . $i, 'parent' => 'page', 'width' => 1200, 'height' => 800);
}
$result = $inspector->inspect(array('nodes' => $frames));
$assert(in_array('responsive_sibling_comparison_limit', $codes($result), true), 'responsive-comparison-budget');

$formatter = new StaticHtmlValueFormatter();
$registry = new StaticHtmlAssetRegistry($formatter);
$registry->register(array('mask-img'), array('path' => 'assets/mask.svg'));
$resolver = new ChildLayerCompositionResolver($registry, $formatter);
$children = array();
for ( $i = 0; $i < 300; ++$i ) {
    $children[] = array('id' => 'image:' . $i, 'asset_id' => 'mask-img', 'box' => array('x' => 0.99, 'width' => 16, 'height' => 16));
    $children[] = array('id' => 'overlay:' . $i, 'box' => array('x' => 0.01, 'width' => 16, 'height' => 16), 'paints' => array(array('type' => 'SOLID')));
}
$diagnostics = array();
$maps = $resolver->resolveChildMaps($children, $diagnostics);
$assert(empty($maps['image_mask_paths']) && in_array('image_mask_comparison_limit', array_column($diagnostics, 'code'), true), 'image-mask-dense-box-budget');
