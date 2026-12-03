<?php

declare(strict_types=1);

require_once __DIR__ . '/../SiteGenerationContract.php';

blocks_engine_figma_transformer_run_site_generation_quality_contract($assert, $fileContent, $artifactQualitySignalCodes, $artifactQualitySignal);

blocks_engine_figma_transformer_run_site_generation_planning_contract($assert, $fileContent, $externalizedVectorPath);

// DOCUMENT-MODE MULTI-PAGE ORIGIN REBASE (#360): emitSite resolves each page
// frame from scenegraph['node_map'], so render_document normalization must write
// page-localized frames back into node_map instead of only rebasing render nodes.
$documentModeNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$documentModeEmitter = new \Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter();
$documentModeScenegraph = array(
    'name'  => 'Document Mode Canvas-Global Override Fixture',
    'nodes' => array(
        array(
            'id'       => 'mpoc:canvas',
            'type'     => 'CANVAS',
            'name'     => 'Site Pages',
            'children' => array(
                array(
                    'id'       => 'mpoc:component',
                    'type'     => 'COMPONENT',
                    'name'     => 'Footer component',
                    'key'      => 'mpoc-footer-key',
                    'absoluteBoundingBox' => array('x' => 12000, 'y' => 700, 'width' => 1440, 'height' => 200),
                    'children' => array(
                        array('id' => 'mpoc:logo', 'type' => 'RECTANGLE', 'name' => 'Logo', 'width' => 160, 'height' => 60),
                    ),
                ),
                array(
                    'id'                  => 'mpoc:home',
                    'type'                => 'FRAME',
                    'name'                => 'Home',
                    'absoluteBoundingBox' => array('x' => 12000, 'y' => 0, 'width' => 1440, 'height' => 900),
                    'children'            => array(
                        array(
                            'id'          => 'mpoc:home-instance',
                            'type'        => 'INSTANCE',
                            'name'        => 'Footer',
                            'componentId' => 'mpoc-footer-key',
                            'absoluteBoundingBox' => array('x' => 12000, 'y' => 700, 'width' => 1440, 'height' => 200),
                            'overrides'   => array(
                                array('nodeId' => 'mpoc:logo', 'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 12120, 'm10' => 0, 'm11' => 1, 'm12' => 860)),
                            ),
                        ),
                    ),
                ),
                array(
                    'id'                  => 'mpoc:about',
                    'type'                => 'FRAME',
                    'name'                => 'About',
                    'absoluteBoundingBox' => array('x' => 24000, 'y' => 0, 'width' => 1440, 'height' => 900),
                    'children'            => array(
                        array(
                            'id'          => 'mpoc:about-instance',
                            'type'        => 'INSTANCE',
                            'name'        => 'Footer',
                            'componentId' => 'mpoc-footer-key',
                            'absoluteBoundingBox' => array('x' => 24000, 'y' => 700, 'width' => 1440, 'height' => 200),
                            'overrides'   => array(
                                array('nodeId' => 'mpoc:logo', 'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 24150, 'm10' => 0, 'm11' => 1, 'm12' => 860)),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
);
$documentModeNormalized = $documentModeNormalizer->normalize($documentModeScenegraph, array(
    'render_document' => true,
    'document_frame_ids' => array('mpoc:home', 'mpoc:about'),
));
$documentModeNodeMap = is_array($documentModeNormalized['node_map'] ?? null) ? $documentModeNormalized['node_map'] : array();
$documentModeHomeFrame = is_array($documentModeNodeMap['mpoc:home'] ?? null) ? $documentModeNodeMap['mpoc:home'] : array();
$documentModeAboutFrame = is_array($documentModeNodeMap['mpoc:about'] ?? null) ? $documentModeNodeMap['mpoc:about'] : array();
$documentModeHomeInstance = is_array($documentModeHomeFrame['children'][0] ?? null) ? $documentModeHomeFrame['children'][0] : array();
$documentModeAboutInstance = is_array($documentModeAboutFrame['children'][0] ?? null) ? $documentModeAboutFrame['children'][0] : array();
$documentModeHomeLogo = is_array($documentModeHomeInstance['children'][0] ?? null) ? $documentModeHomeInstance['children'][0] : array();
$documentModeAboutLogo = is_array($documentModeAboutInstance['children'][0] ?? null) ? $documentModeAboutInstance['children'][0] : array();
$assert(0.0 === ($documentModeHomeFrame['box']['x'] ?? null) && 0.0 === ($documentModeHomeFrame['box']['y'] ?? null), 'document-mode-home-page-root-origin-zero');
$assert(0.0 === ($documentModeAboutFrame['box']['x'] ?? null) && 0.0 === ($documentModeAboutFrame['box']['y'] ?? null), 'document-mode-about-page-root-origin-zero');
$assert('local' === ($documentModeHomeFrame['box']['coordinate_space'] ?? null) && 'page' === ($documentModeHomeFrame['box']['local_origin'] ?? null), 'document-mode-home-page-root-marked-page-local');
$assert('local' === ($documentModeAboutFrame['box']['coordinate_space'] ?? null) && 'page' === ($documentModeAboutFrame['box']['local_origin'] ?? null), 'document-mode-about-page-root-marked-page-local');
$assert(0.0 === ($documentModeHomeInstance['box']['x'] ?? null) && 700.0 === ($documentModeHomeInstance['box']['y'] ?? null), 'document-mode-home-instance-subtracts-page-origin');
$assert(0.0 === ($documentModeAboutInstance['box']['x'] ?? null) && 700.0 === ($documentModeAboutInstance['box']['y'] ?? null), 'document-mode-about-instance-subtracts-page-origin');
$assert(120.0 === ($documentModeHomeLogo['box']['x'] ?? null) && 860.0 === ($documentModeHomeLogo['box']['y'] ?? null), 'document-mode-home-override-child-subtracts-page-origin');
$assert(150.0 === ($documentModeAboutLogo['box']['x'] ?? null) && 860.0 === ($documentModeAboutLogo['box']['y'] ?? null), 'document-mode-about-override-child-subtracts-page-origin');
$documentModeSite = $documentModeEmitter->emitSite($documentModeNormalized, array(
    'pages' => array(
        array('frame_id' => 'mpoc:home', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true),
        array('frame_id' => 'mpoc:about', 'name' => 'About', 'path' => 'about.html'),
    ),
));
$documentModeCss = $fileContent($documentModeSite, 'style.css');
preg_match('/figma-node-mpoc-home-instance-mpoc-logo[^{]*\{[^}]*left:([\d.]+)px/', $documentModeCss, $documentModeHomeLogoLeft);
preg_match('/figma-node-mpoc-about-instance-mpoc-logo[^{]*\{[^}]*left:([\d.]+)px/', $documentModeCss, $documentModeAboutLogoLeft);
$documentModeHomeLogoLeftPx = isset($documentModeHomeLogoLeft[1]) ? (float) $documentModeHomeLogoLeft[1] : -1.0;
$documentModeAboutLogoLeftPx = isset($documentModeAboutLogoLeft[1]) ? (float) $documentModeAboutLogoLeft[1] : -1.0;
$assert($documentModeHomeLogoLeftPx >= 0.0 && $documentModeHomeLogoLeftPx < 1440.0, 'document-mode-multi-page-overridden-instance-child-localizes-home-x');
$assert($documentModeAboutLogoLeftPx >= 0.0 && $documentModeAboutLogoLeftPx < 1440.0, 'document-mode-multi-page-overridden-instance-child-localizes-about-x');
$assert(! str_contains($documentModeCss, 'left:12120px') && ! str_contains($documentModeCss, 'left:24150px'), 'document-mode-multi-page-css-omits-canvas-global-lefts');

$documentModeLimitedChildren = static function (string $prefix): array {
    $children = array();
    for ( $i = 0; $i < 4; $i++ ) {
        $children[] = array(
            'id'         => $prefix . ':text:' . $i,
            'type'       => 'TEXT',
            'name'       => 'Text ' . $i,
            'characters' => strtoupper($prefix) . ' text ' . $i,
        );
    }

    return $children;
};
$documentModeLimitedNormalized = $documentModeNormalizer->normalize(array(
    'name'  => 'Document Mode Limited Multi-Root Fixture',
    'nodes' => array(
        array(
            'id'       => 'dml:canvas',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                array(
                    'id'       => 'dml:home',
                    'type'     => 'FRAME',
                    'name'     => 'Home',
                    'width'    => 1440,
                    'height'   => 1200,
                    'children' => $documentModeLimitedChildren('dml:home'),
                ),
                array(
                    'id'       => 'dml:about',
                    'type'     => 'FRAME',
                    'name'     => 'About',
                    'width'    => 1440,
                    'height'   => 1200,
                    'children' => $documentModeLimitedChildren('dml:about'),
                ),
            ),
        ),
    ),
), array(
    'render_document' => true,
    'document_frame_ids' => array('dml:home', 'dml:about'),
    'max_nodes' => 3,
));
$documentModeLimitedNodeMap = is_array($documentModeLimitedNormalized['node_map'] ?? null) ? $documentModeLimitedNormalized['node_map'] : array();
$assert(isset($documentModeLimitedNodeMap['dml:home:text:1']), 'document-mode-limit-keeps-home-selected-subtree');
$assert(isset($documentModeLimitedNodeMap['dml:about:text:1']), 'document-mode-limit-keeps-about-selected-subtree');
$documentModeLimitedLimitDiagnostic = null;
foreach ( is_array($documentModeLimitedNormalized['diagnostics'] ?? null) ? $documentModeLimitedNormalized['diagnostics'] : array() as $diagnostic ) {
    if ( is_array($diagnostic) && 'scenegraph_node_limit_applied' === ($diagnostic['code'] ?? null) ) {
        $documentModeLimitedLimitDiagnostic = $diagnostic;
        break;
    }
}
$documentModeLimitedPreferredRoots = is_array($documentModeLimitedLimitDiagnostic['context']['preferred_root_ids'] ?? null)
    ? $documentModeLimitedLimitDiagnostic['context']['preferred_root_ids']
    : array();
$assert(in_array('dml:home', $documentModeLimitedPreferredRoots, true) && in_array('dml:about', $documentModeLimitedPreferredRoots, true), 'document-mode-limit-reports-all-preferred-roots');
