<?php

declare(strict_types=1);

require_once __DIR__ . '/../ImagePaintContract.php';

$imageHash = '0123456789abcdef0123456789abcdef01234567';

$scenegraph = array(
    'name'   => 'Fixture Site',
    'blobs'  => array(
        array('bytes' => $vectorCommandBlob),
    ),
    'assets' => array(
        'hero-image' => array(
            'name'      => 'Hero Image',
            'mime_type' => 'image/svg+xml',
            'content'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></svg>',
        ),
        'remote-image' => array(
            'url' => 'https://cdn.example.com/remote.png',
        ),
        $imageHash => array(
            'name'      => 'Fixture Photo',
            'mime_type' => 'image/jpeg',
            'content'   => 'fixture image bytes',
        ),
    ),
    'nodes'  => array(
        array(
            'id'              => '1:1',
            'type'            => 'FRAME',
            'name'            => 'Hero section',
            'width'           => 1200,
            'height'          => 600,
            'backgroundColor' => '#ffffff',
            'layoutMode'      => 'VERTICAL',
            'primaryAxisAlignItems' => 'CENTER',
            'counterAxisAlignItems' => 'MIN',
            'paddingTop'      => 40,
            'paddingRight'    => 32,
            'paddingBottom'   => 40,
            'paddingLeft'     => 32,
            'itemSpacing'     => 24,
            'children'        => array(
                array(
                    'id'         => '1:2',
                    'type'       => 'TEXT',
                    'name'       => 'Hero title',
                    'text'       => 'Hello Figma',
                    'fontSize'   => 48,
                    'fontWeight' => 700,
                    'color'      => array('r' => 0.1, 'g' => 0.2, 'b' => 0.3),
                ),
                array(
                    'id'         => '1:3',
                    'type'       => 'GROUP',
                    'name'       => 'Cards group',
                    'children'   => array(
                        array(
                            'id'       => '1:4',
                            'type'     => 'RECTANGLE',
                            'name'     => 'Hero image rectangle',
                            'absoluteRenderBounds' => array('width' => 320, 'height' => 180),
                            'x'        => 10,
                            'y'        => 20,
                            'layoutPositioning' => 'ABSOLUTE',
                            'fill'     => array('r' => 1, 'g' => 0, 'b' => 0),
                            'asset_id' => 'hero-image',
                        ),
                        array(
                            'id'         => '1:5',
                            'type'       => 'ROUNDED_RECTANGLE',
                            'name'       => 'Nested image paint',
                            'width'      => 160,
                            'height'     => 90,
                            'fillPaints' => array(
                                array(
                                    'type'  => 'IMAGE',
                                    'image' => array('hash' => hex2bin($imageHash), 'name' => 'fixture-photo-source'),
                                ),
                            ),
                        ),
                        array(
                            'id'           => '1:6',
                            'type'         => 'VECTOR',
                            'name'         => 'Blob vector',
                            'width'        => 10,
                            'height'       => 10,
                            'fillPaints'   => array(
                                array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)),
                            ),
                            'fillGeometry' => array(
                                array('commandsBlob' => 0, 'windingRule' => 'NONZERO'),
                            ),
                        ),
                    ),
                ),
            ),
        ),
        array('id' => '1:2', 'type' => 'TEXT', 'name' => 'Duplicate title', 'text' => 'Duplicate'),
    ),
);

$result = blocks_engine_figma_transformer_transform_scenegraph($scenegraph);
$sameResult = blocks_engine_figma_transformer_transform_scenegraph($scenegraph);

$html = $fileContent($result, 'index.html');
$css = $fileContent($result, 'style.css');
$diagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $result['diagnostics'] ?? array()
);

$assert('blocks-engine/figma-transformer/result/v1' === ($result['schema'] ?? null), 'result-schema');
$assert('success' === ($result['status'] ?? null), 'scenegraph-transform-success');
$assert(6 === ($result['metrics']['node_count'] ?? null), 'node-count');
$assert(2 === ($result['metrics']['asset_count'] ?? null), 'asset-count');
$assert(str_contains($html, 'Hello Figma'), 'html-contains-text');
$assert(str_contains($html, '<section class="figma-node-1-1-hero-section"'), 'frame-emits-section');
$assert(str_contains($html, '<h2 class="figma-node-1-2-hero-title"'), 'title-emits-heading');
$assert(str_contains($html, '<div class="figma-node-1-3-cards-group"'), 'group-emits-div');
$assert(! str_contains($html, '<FRAME') && ! str_contains($html, '<GROUP') && ! str_contains($html, '<TEXT') && ! str_contains($html, '<RECTANGLE'), 'html-avoids-custom-tags');
$assert(! str_contains($html, 'cdn.example.com') && ! str_contains($css, 'cdn.example.com'), 'html-css-avoid-external-cdn');
$heroSectionRule = blocks_engine_figma_transformer_contract_css_rule($css, '.figma-node-1-1-hero-section');
$assert(str_contains($heroSectionRule, 'width:100%') && ! str_contains($heroSectionRule, 'max-width:1200px') && str_contains($heroSectionRule, 'min-height:600px') && str_contains($heroSectionRule, 'background:#ffffff') && str_contains($heroSectionRule, 'display:flex') && str_contains($heroSectionRule, 'gap:24px'), 'css-frame-layout-style');
$assert(str_contains($css, '.figma-node-1-2-hero-title{font-size:48px;font-weight:700;color:#1a334d;flex-shrink:0}'), 'css-text-style');

blocks_engine_figma_transformer_run_image_paint_contract($assert, $result, $css, $fileContent);

$assert(str_contains($html, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"'), 'html-vector-blob-svg');
$assert(str_contains($html, 'd="M0 0L10 0 10 10Z"'), 'html-vector-blob-path');
$assert(str_contains($css, 'body{margin:0}'), 'css-static-page-body-shell');
$assert(str_contains($css, '.figma-root{position:relative;width:100%;display:flex;flex-direction:column;align-items:center}'), 'css-static-page-root-shell');
$assert(! str_contains($css, 'width:max-content'), 'css-static-page-root-shell-not-fixed-canvas');
$assert(str_contains($heroSectionRule, 'width:100%') && ! str_contains($heroSectionRule, 'max-width:1200px') && str_contains($heroSectionRule, 'min-height:600px'), 'css-page-root-frame-fills-viewport-without-implicit-canvas-cap');
$assert(! str_contains($css, 'overflow-x:hidden'), 'css-preserves-horizontal-scroll');
$assert(! str_contains($css, 'order:'), 'css-avoids-source-order');
$assert(! str_contains($css, 'font-family:Inter') && ! str_contains($css, 'body{margin:0;background') && ! str_contains($css, 'body{margin:0;color'), 'css-avoids-hardcoded-theme-style');

$assetPaths = array_map(static fn (array $asset): string => (string) ($asset['path'] ?? ''), $result['assets'] ?? array());
$assert(in_array('assets/hero-image.svg', $assetPaths, true), 'asset-report-path');
$assert(in_array('external_asset_omitted', $diagnosticCodes, true), 'external-asset-diagnostic');
$assert(in_array('scenegraph_node_id_duplicate', $diagnosticCodes, true), 'duplicate-node-diagnostic');
$assert(($result['files'] ?? array()) === ($sameResult['files'] ?? array()), 'deterministic-files');
$assert('blocks-engine/figma-transformer/parity-report/v1' === ($result['parity']['schema'] ?? null), 'parity-schema');
$assert('not_run' === ($result['parity']['status'] ?? null), 'parity-default-not-run');
