<?php

declare(strict_types=1);

require_once __DIR__ . '/../EffectsContract.php';

$stylePaintResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Style Paint Fixture',
    'nodes' => array(
        array(
            'guid'       => array('sessionID' => 10, 'localID' => 1),
            'type'       => 'ROUNDED_RECTANGLE',
            'name'       => 'Primary-500',
            'styleType'  => 'FILL',
            'fillPaints' => array(
                array('type' => 'SOLID', 'color' => array('r' => 0.1, 'g' => 0.8, 'b' => 0.5, 'a' => 1)),
            ),
        ),
        array(
            'id'             => 'style:button',
            'type'           => 'RECTANGLE',
            'name'           => 'Styled button',
            'width'          => 100,
            'height'         => 40,
            'styleIdForFill' => array('guid' => array('sessionID' => 10, 'localID' => 1)),
            'fillPaints'     => array(
                array('type' => 'SOLID', 'color' => array('r' => 0.5, 'g' => 0.2, 'b' => 0.1, 'a' => 1)),
            ),
        ),
    ),
));
$stylePaintCss = $fileContent($stylePaintResult, 'style.css');
$stylePaintDiagnostics = array_values(array_filter(
    $stylePaintResult['diagnostics'] ?? array(),
    static fn (array $diagnostic): bool => 'figma_local_style_paint_conflict' === ($diagnostic['code'] ?? null)
));
$assert(str_contains($stylePaintCss, '.figma-node-style-button-styled-button{width:100px;height:40px;background:#1acc80}'), 'style-paint-overrides-stale-inline-fill');
$assert('style' === ($stylePaintDiagnostics[0]['context']['precedence'] ?? null), 'style-paint-conflict-diagnostic-precedence');

$outsideStrokeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Outside Stroke Fixture',
    'nodes' => array(
        array(
            'id'          => 'stroke:outside',
            'type'        => 'RECTANGLE',
            'name'        => 'Outside stroke image',
            'width'       => 100,
            'height'      => 80,
            'strokeAlign' => 'OUTSIDE',
            'strokeWeight'=> 8,
            'strokes'     => array(
                array('type' => 'SOLID', 'color' => array('r' => 1, 'g' => 1, 'b' => 1, 'a' => 1)),
            ),
        ),
    ),
));
$outsideStrokeCss = $fileContent($outsideStrokeResult, 'style.css');
$assert(str_contains($outsideStrokeCss, '.figma-node-stroke-outside-outside-stroke-image{width:100px;height:80px;box-shadow:0 0 0 8px #ffffff}'), 'outside-stroke-emits-non-shrinking-shadow');
$assert(! str_contains($outsideStrokeCss, 'border:8px solid #ffffff'), 'outside-stroke-does-not-shrink-border-box');

// Stroke geometry (#328): an INSIDE stroke must render at the design weight (3px),
// not the stale 1px default, and stay inside the box via box-sizing.
$insideStrokeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Inside Stroke Fixture',
    'nodes' => array(
        array(
            'id'           => 'stroke:inside',
            'type'         => 'RECTANGLE',
            'name'         => 'Inside stroke box',
            'width'        => 120,
            'height'       => 90,
            'strokeAlign'  => 'INSIDE',
            'strokeWeight' => 3,
            'strokes'      => array(
                array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)),
            ),
        ),
    ),
));
$insideStrokeCss = $fileContent($insideStrokeResult, 'style.css');
$assert(str_contains($insideStrokeCss, '.figma-node-stroke-inside-inside-stroke-box{width:120px;height:90px;border:3px solid #000000;box-sizing:border-box}'), 'inside-stroke-emits-design-width-border');
$assert(! str_contains($insideStrokeCss, 'border:1px solid'), 'inside-stroke-does-not-default-to-1px');

// A non-empty dashPattern degrades to a dashed border at the design weight.
$dashedStrokeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Dashed Stroke Fixture',
    'nodes' => array(
        array(
            'id'           => 'stroke:dashed',
            'type'         => 'RECTANGLE',
            'name'         => 'Dashed stroke box',
            'width'        => 80,
            'height'       => 60,
            'strokeAlign'  => 'INSIDE',
            'strokeWeight' => 2,
            'dashPattern'  => array(4, 2),
            'strokes'      => array(
                array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)),
            ),
        ),
    ),
));
$dashedStrokeCss = $fileContent($dashedStrokeResult, 'style.css');
$assert(str_contains($dashedStrokeCss, 'border-style:dashed'), 'dashed-stroke-emits-dashed-border-style');
$assert(str_contains($dashedStrokeCss, 'border-width:2px'), 'dashed-stroke-emits-design-width');

$gradientPaintResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Gradient Paint Fixture',
    'nodes' => array(
        array(
            'id'     => 'gradient:linear',
            'type'   => 'RECTANGLE',
            'name'   => 'Linear gradient',
            'width'  => 100,
            'height' => 80,
            'fills'  => array(
                array(
                    'type'          => 'GRADIENT_LINEAR',
                    'gradientStops' => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 0, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:linear-h',
            'type'   => 'RECTANGLE',
            'name'   => 'Horizontal gradient',
            'width'  => 120,
            'height' => 80,
            'fills'  => array(
                array(
                    'type'              => 'GRADIENT_LINEAR',
                    // Identity gradientTransform: the gradient runs along the
                    // shape's x-axis, i.e. left-to-right => CSS 90deg.
                    'gradientTransform' => array(
                        array(1, 0, 0),
                        array(0, 1, 0),
                    ),
                    'gradientStops'     => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 0, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:linear-v',
            'type'   => 'RECTANGLE',
            'name'   => 'Vertical gradient',
            'width'  => 110,
            'height' => 80,
            'fills'  => array(
                array(
                    'type'              => 'GRADIENT_LINEAR',
                    // A real top-to-bottom Figma transform; the formula must
                    // still resolve this to CSS 180deg.
                    'gradientTransform' => array(
                        array(0, 1, 0),
                        array(-1, 0, 1),
                    ),
                    'gradientStops'     => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 0, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:radial',
            'type'   => 'RECTANGLE',
            'name'   => 'Radial gradient',
            'width'  => 90,
            'height' => 70,
            'fills'  => array(
                array(
                    'type'          => 'GRADIENT_RADIAL',
                    'opacity'       => 0.5,
                    'gradientStops' => array(
                        array('position' => 0.25, 'color' => array('r' => 0, 'g' => 1, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'           => 'gradient:stroke',
            'type'         => 'RECTANGLE',
            'name'         => 'Gradient stroke',
            'width'        => 70,
            'height'       => 60,
            'strokeWeight' => 3,
            'strokes'      => array(
                array(
                    'type'          => 'GRADIENT_LINEAR',
                    'gradientStops' => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 1, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 1, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:angular',
            'type'   => 'RECTANGLE',
            'name'   => 'Angular gradient',
            'width'  => 100,
            'height' => 100,
            'fills'  => array(
                array(
                    'type'              => 'GRADIENT_ANGULAR',
                    // Identity gradientTransform: the angular seam (t=0) runs
                    // along the shape's +x axis (3 o'clock) => CSS conic
                    // `from 90deg`, centered at 50% 50%.
                    'gradientTransform' => array(
                        array(1, 0, 0),
                        array(0, 1, 0),
                    ),
                    'gradientStops'     => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 0, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:angular-top',
            'type'   => 'RECTANGLE',
            'name'   => 'Angular gradient top',
            'width'  => 100,
            'height' => 100,
            'fills'  => array(
                array(
                    'type'              => 'GRADIENT_ANGULAR',
                    // A transform whose canonical +u axis maps to the shape's
                    // -y (up) direction: the seam starts at the top (12 o'clock)
                    // => CSS conic `from 0deg`, still centered at 50% 50%.
                    'gradientTransform' => array(
                        array(0, -1, 1),
                        array(1, 0, 0),
                    ),
                    'gradientStops'     => array(
                        array('position' => 0, 'color' => array('r' => 0, 'g' => 1, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:angular-default',
            'type'   => 'RECTANGLE',
            'name'   => 'Angular gradient default',
            'width'  => 100,
            'height' => 100,
            'fills'  => array(
                array(
                    // No gradientTransform: emit a deterministic centered conic
                    // gradient with its seam at the top.
                    'type'          => 'GRADIENT_ANGULAR',
                    'gradientStops' => array(
                        array('position' => 0, 'color' => array('r' => 1, 'g' => 1, 'b' => 0, 'a' => 1)),
                        array('position' => 1, 'color' => array('r' => 1, 'g' => 0, 'b' => 1, 'a' => 1)),
                    ),
                ),
            ),
        ),
        array(
            'id'     => 'gradient:malformed',
            'type'   => 'RECTANGLE',
            'name'   => 'Malformed gradient',
            'width'  => 50,
            'height' => 40,
            'fills'  => array(
                array('type' => 'GRADIENT_DIAMOND'),
            ),
        ),
    ),
));
$gradientPaintCss = $fileContent($gradientPaintResult, 'style.css');
$gradientDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $gradientPaintResult['diagnostics'] ?? array()
);
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-linear-linear-gradient{width:100px;height:80px;background:linear-gradient(180deg,#ff0000 0%,#0000ff 100%)}'), 'linear-gradient-background-emits');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-linear-h-horizontal-gradient{width:120px;height:80px;background:linear-gradient(90deg,#ff0000 0%,#0000ff 100%)}'), 'linear-gradient-horizontal-transform-emits-90deg');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-linear-v-vertical-gradient{width:110px;height:80px;background:linear-gradient(180deg,#ff0000 0%,#0000ff 100%)}'), 'linear-gradient-vertical-transform-emits-180deg');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-radial-radial-gradient{width:90px;height:70px;background:radial-gradient(circle,rgba(0,255,0,0.5) 25%,rgba(0,0,0,0.5) 100%)}'), 'radial-gradient-background-emits');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-stroke-gradient-stroke{width:70px;height:60px;border:3px solid transparent;border-image:linear-gradient(180deg,#ffff00 0%,#ff00ff 100%) 1}'), 'linear-gradient-stroke-emits-border-image');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-angular-angular-gradient{width:100px;height:100px;background:conic-gradient(from 90deg at 50% 50%,#ff0000 0%,#0000ff 100%)}'), 'angular-gradient-identity-transform-emits-from-90deg');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-angular-top-angular-gradient-top{width:100px;height:100px;background:conic-gradient(from 0deg at 50% 50%,#00ff00 0%,#000000 100%)}'), 'angular-gradient-top-seam-transform-emits-from-0deg');
$assert(str_contains($gradientPaintCss, '.figma-node-gradient-angular-default-angular-gradient-default{width:100px;height:100px;background:conic-gradient(from 0deg at 50% 50%,#ffff00 0%,#ff00ff 100%)}'), 'angular-gradient-no-transform-emits-centered-default');
$assert(in_array('unsupported_figma_paint_type', $gradientDiagnosticCodes, true), 'unsupported-malformed-gradient-diagnostic');

// Node-level blendMode → CSS mix-blend-mode. A non-default Figma blend mode
// (MULTIPLY) must surface as `mix-blend-mode:multiply`, while the default
// compositing modes (NORMAL / PASS_THROUGH) emit no mix-blend-mode at all.
$blendModeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Blend Mode Fixture',
    'nodes' => array(
        array(
            'id'        => 'blend:1',
            'type'      => 'FRAME',
            'name'      => 'Multiply layer',
            'width'     => 100,
            'height'    => 80,
            'blendMode' => 'MULTIPLY',
        ),
        array(
            'id'        => 'blend:2',
            'type'      => 'FRAME',
            'name'      => 'Normal layer',
            'width'     => 100,
            'height'    => 80,
            'blendMode' => 'NORMAL',
        ),
        array(
            'id'        => 'blend:3',
            'type'      => 'FRAME',
            'name'      => 'Pass through layer',
            'width'     => 100,
            'height'    => 80,
            'blendMode' => 'PASS_THROUGH',
        ),
    ),
));
$blendModeCss = $fileContent($blendModeResult, 'style.css');
$assert(str_contains($blendModeCss, '.figma-node-blend-1-multiply-layer{') && str_contains($blendModeCss, 'mix-blend-mode:multiply'), 'node-blend-mode-multiply-emits');
$assert(1 === substr_count($blendModeCss, 'mix-blend-mode'), 'node-blend-mode-normal-and-pass-through-omit');

// Paint-level blendMode maps to CSS background-blend-mode for image layers.
// NORMAL remains omitted, while mixed image layers keep one blend token per
// background-image layer so CSS applies the non-default mode to the right layer.
$paintBlendModeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'   => 'Paint Blend Mode Fixture',
    'assets' => array(
        'blend-top'    => array('mime_type' => 'image/png', 'content' => 'top image'),
        'blend-bottom' => array('mime_type' => 'image/png', 'content' => 'bottom image'),
        'blend-normal' => array('mime_type' => 'image/png', 'content' => 'normal image'),
    ),
    'nodes'  => array(
        array(
            'id'         => 'paint-blend:mixed',
            'type'       => 'RECTANGLE',
            'name'       => 'Mixed paint blends',
            'width'      => 100,
            'height'     => 80,
            'fillPaints' => array(
                array('type' => 'IMAGE', 'imageRef' => 'blend-bottom', 'blendMode' => 'NORMAL'),
                array('type' => 'IMAGE', 'imageRef' => 'blend-top', 'blendMode' => 'MULTIPLY'),
            ),
        ),
        array(
            'id'         => 'paint-blend:normal',
            'type'       => 'RECTANGLE',
            'name'       => 'Normal paint blend',
            'width'      => 100,
            'height'     => 80,
            'fillPaints' => array(
                array('type' => 'IMAGE', 'imageRef' => 'blend-normal', 'blendMode' => 'NORMAL'),
            ),
        ),
    ),
));
$paintBlendModeCss = $fileContent($paintBlendModeResult, 'style.css');
$assert(str_contains($paintBlendModeCss, '.figma-node-paint-blend-mixed-mixed-paint-blends{width:100px;height:80px;background-image:url("assets/blend-top.png"),url("assets/blend-bottom.png");background-blend-mode:multiply,normal;background-size:cover;background-position:center}'), 'paint-blend-mode-image-layers-emit-background-blend');
$assert(1 === substr_count($paintBlendModeCss, 'background-blend-mode'), 'paint-blend-mode-normal-omits-background-blend');

blocks_engine_figma_transformer_run_effects_contract($assert, $fileContent);

// ──────────────────────────────────────────────────────────────────────────────
// PARITY FIX 1 — Multi-layer image fills: comma-separated background-image,
// topmost Figma paint first, matching CSS stacking order.
// A node with two IMAGE fills should emit both paths as a comma-separated
// background-image list, with the topmost (last in the fills array) first.
// ──────────────────────────────────────────────────────────────────────────────
$multiLayerImageResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'   => 'Multi-Layer Image Fixture',
    'assets' => array(
        'placeholder-id' => array(
            'name'      => 'placeholder.png',
            'mime_type' => 'image/png',
            'content'   => 'placeholder bytes',
        ),
        'real-photo-id' => array(
            'name'      => 'real-photo.png',
            'mime_type' => 'image/png',
            'content'   => 'real photo bytes',
        ),
    ),
    'nodes' => array(
        array(
            'id'     => 'multi:card',
            'type'   => 'RECTANGLE',
            'name'   => 'Photo Card',
            'width'  => 400,
            'height' => 300,
            // fills[0] = bottom layer (placeholder), fills[1] = topmost (real photo).
            // Figma stores fills bottom→top; CSS background-image is top→bottom.
            'fills' => array(
                array('type' => 'IMAGE', 'ref' => 'placeholder-id'),
                array('type' => 'IMAGE', 'ref' => 'real-photo-id'),
            ),
        ),
    ),
));
$multiLayerImageCss = $fileContent($multiLayerImageResult, 'style.css');
$assert('success' === ($multiLayerImageResult['status'] ?? null), 'multi-layer-image-transform-success');
// Both asset blobs must be emitted (both marked used).
$assert(2 === ($multiLayerImageResult['metrics']['asset_count'] ?? null), 'multi-layer-image-both-assets-emitted');
// The CSS must carry a comma-separated background-image, topmost fill first.
// Asset names like "real-photo.png" are slugified to "real-photo-png.png" by
// the path normalizer (dots become dashes, then extension is re-appended).
$assert(
    str_contains($multiLayerImageCss, 'background-image:url("assets/real-photo-png.png"),url("assets/placeholder-png.png")'),
    'multi-layer-image-comma-separated-topmost-first'
);
