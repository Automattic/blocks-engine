<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Reports layout offsets, geometry, and clipping.
 *
 * @internal
 */
final class StaticHtmlGeometryReport
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     * @return array<string, mixed>|null
     */
    public function largeAbsoluteOffsetDiagnostic(array $node, array $parentNode): ?array
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($node, $parentNode) || ('absolute' !== ($layout['positioning'] ?? null) && ! $this->context->layoutIntentClassifier()->isFreeformContainer($parentNode)) ) {
            return null;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $parentBox = is_array($parentNode['box'] ?? null) ? $parentNode['box'] : array();
        $offsets = $this->context->cssPositioningResolver()->effectiveOffsets($box, $parentNode, $node);
        $left = $offsets['x'];
        $top = $offsets['y'];
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : 0.0;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : 0.0;
        $parentWidth = isset($parentBox['width']) && is_numeric($parentBox['width']) ? (float) $parentBox['width'] : null;
        $parentHeight = isset($parentBox['height']) && is_numeric($parentBox['height']) ? (float) $parentBox['height'] : null;
        $offCanvas = (null !== $left && ($left < -100.0 || (null !== $parentWidth && $left > $parentWidth + 100.0) || $left + $width < -100.0))
            || (null !== $top && ($top < -100.0 || (null !== $parentHeight && $top > $parentHeight + 100.0) || $top + $height < -100.0));

        if ( ! $offCanvas ) {
            return null;
        }

        $sample = $this->diagnosticGeometrySample(
            $this->diagnosticNodeSample($node) + array('parent_id' => (string) ($parentNode['id'] ?? '')),
            array('x' => $left, 'y' => $top, 'width' => $width, 'height' => $height),
            array('x' => 0.0, 'y' => 0.0, 'width' => $parentWidth, 'height' => $parentHeight)
        );
        $this->applyDiagnosticReason($sample, $this->largeGeometryIntentClassification($node, array(), $parentNode), 'large_absolute_offset');

        return $sample;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @return array{nodes: array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>}, emitted_css: array<string, array<string, float>>, visual_by_id: array<string, array<string, mixed>>, visual_by_class: array<string, array<string, mixed>>}
     */
    public function diagnosticGeometryIndexes(array $nodes, array $visualNodeMap, string $css): array
    {
        return array(
            'nodes' => $this->nodeDiagnosticIndex($nodes),
            'emitted_css' => $this->cssBaseGeometryIndex($css),
            'visual_by_id' => $this->visualNodeMapIndex($visualNodeMap),
            'visual_by_class' => $this->visualNodeMapClassIndex($visualNodeMap),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>}
     */
    private function nodeDiagnosticIndex(array $nodes): array
    {
        $index = array('by_id' => array(), 'by_class' => array());
        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $this->appendNodeDiagnosticIndex($node, $index);
            }
        }

        return $index;
    }

    /**
     * @param array<string, mixed> $node
     * @param array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>} $index
     */
    private function appendNodeDiagnosticIndex(array $node, array &$index): void
    {
        $entry = $this->diagnosticNodeSample($node) + array(
            'empty_visible_container' => null !== $this->context->coverage->emptyVisibleContainerDiagnostic($node),
            'component_clone_geometry' => StaticHtmlNodeInspector::hasComponentCloneGeometry($node),
        );
        if ( '' !== $entry['node_id'] ) {
            $index['by_id'][$entry['node_id']] = $entry;
        }
        if ( '' !== $entry['class'] ) {
            $index['by_class'][$entry['class']] = $entry;
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $this->appendNodeDiagnosticIndex($child, $index);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    public function nodeDiagnosticClass(array $node): string
    {
        return 'figma-node-' . $this->context->valueFormatter()->slug((string) ($node['id'] ?? '') . '-' . (string) ($node['name'] ?? ''));
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    public function diagnosticNodeSample(array $node): array
    {
        return array_filter(array(
            'node_id' => (string) ($node['id'] ?? ''),
            'name' => (string) ($node['name'] ?? ''),
            'type' => strtoupper((string) ($node['type'] ?? '')),
            'class' => $this->nodeDiagnosticClass($node),
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @return array<string, array<string, mixed>>
     */
    private function visualNodeMapIndex(array $visualNodeMap): array
    {
        $byId = array();
        foreach ( $visualNodeMap as $entry ) {
            if ( is_array($entry) && isset($entry['id']) && is_scalar($entry['id']) ) {
                $byId[(string) $entry['id']] = $entry;
            }
        }

        return $byId;
    }

    /**
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @return array<string, array<string, mixed>>
     */
    private function visualNodeMapClassIndex(array $visualNodeMap): array
    {
        $byClass = array();
        foreach ( $visualNodeMap as $entry ) {
            if ( is_array($entry) && isset($entry['emitted_class']) && is_scalar($entry['emitted_class']) ) {
                $byClass[(string) $entry['emitted_class']] = $entry;
            }
        }

        return $byClass;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $rect
     * @param array<string, mixed> $parentRect
     * @param array<string, mixed>|null $sourceRect
     * @return array<string, mixed>
     */
    private function diagnosticGeometrySample(array $base, array $rect, array $parentRect, ?array $sourceRect = null, string $geometrySource = ''): array
    {
        $sample = array_filter($base + array(
            'left' => $this->diagnosticRectDelta($rect, $parentRect, 'x'),
            'top' => $this->diagnosticRectDelta($rect, $parentRect, 'y'),
            'x' => $this->diagnosticRectValue($rect, 'x'),
            'y' => $this->diagnosticRectValue($rect, 'y'),
            'width' => $this->diagnosticRectValue($rect, 'width'),
            'height' => $this->diagnosticRectValue($rect, 'height'),
            'parent_width' => $this->diagnosticRectValue($parentRect, 'width'),
            'parent_height' => $this->diagnosticRectValue($parentRect, 'height'),
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);

        if ( '' !== $geometrySource ) {
            $sample['geometry_source'] = $geometrySource;
        }
        if ( null !== $sourceRect ) {
            $sample['source_left'] = $this->diagnosticRectDelta($sourceRect, $parentRect, 'x');
            $sample['source_top'] = $this->diagnosticRectDelta($sourceRect, $parentRect, 'y');
        }

        return array_filter($sample, static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * @param array<string, mixed> $rect
     */
    private function diagnosticRectValue(array $rect, string $key): mixed
    {
        return isset($rect[$key]) && is_numeric($rect[$key]) ? $this->context->coverage->reportNumericValue((float) $rect[$key]) : null;
    }

    /**
     * @param array<string, mixed> $rect
     * @param array<string, mixed> $parentRect
     */
    private function diagnosticRectDelta(array $rect, array $parentRect, string $key): mixed
    {
        if ( ! isset($rect[$key], $parentRect[$key]) || ! is_numeric($rect[$key]) || ! is_numeric($parentRect[$key]) ) {
            return null;
        }

        return $this->context->coverage->reportNumericValue((float) $rect[$key] - (float) $parentRect[$key]);
    }

    /**
     * @param array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>} $nodeIndex
     * @return array<int, array<string, mixed>>
     */
    public function cssAbsoluteOffsetDiagnostics(string $css, array $nodeIndex, array $visualNodeMapByClass = array(), array $visualNodeMapById = array()): array
    {
        $samples = array();
        if ( ! preg_match_all('/\.(figma-node-[A-Za-z0-9_-]+)\{([^}]*)\}/s', $css, $rules, PREG_SET_ORDER) ) {
            return $samples;
        }

        foreach ( $rules as $rule ) {
            $className = (string) ($rule[1] ?? '');
            $body = (string) ($rule[2] ?? '');
            if ( $this->isDecorativeHairlineOffsetRule($body) ) {
                continue;
            }
            $left = $this->cssPixelDeclarationValue($body, 'left');
            $top = $this->cssPixelDeclarationValue($body, 'top');
            if ( (null === $left || abs($left) < 1000.0) && (null === $top || abs($top) < 1000.0) ) {
                continue;
            }

            $node = is_array($nodeIndex['by_class'][$className] ?? null) ? $nodeIndex['by_class'][$className] : array();
            $visualEntry = is_array($visualNodeMapByClass[$className] ?? null) ? $visualNodeMapByClass[$className] : array();
            if ( $this->isContainedCssOffset($className, $visualNodeMapByClass, $visualNodeMapById) ) {
                continue;
            }
            if ( $this->isPlausibleInCanvasCssOffset($left, $top, $body) ) {
                continue;
            }
            $sample = array_filter(array(
                'node_id' => (string) ($node['node_id'] ?? ''),
                'name' => (string) ($node['name'] ?? ''),
                'type' => (string) ($node['type'] ?? ''),
                'class' => $className,
                'left' => null === $left ? null : $this->context->coverage->reportNumericValue($left),
                'top' => null === $top ? null : $this->context->coverage->reportNumericValue($top),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value);
            $classification = $this->largeCssOffsetClassification($node, $visualEntry);
            if ( '' === $classification && $this->hasCssBackgroundImageEvidence($body) ) {
                $classification = 'intended_image_crop_bleed';
            }
            $this->applyDiagnosticReason($sample, $classification, 'large_css_offset');
            $samples[] = $sample;
        }

        return array_values($samples);
    }

    private function isPlausibleInCanvasCssOffset(?float $left, ?float $top, string $body): bool
    {
        if ( null !== $left && $left < 0.0 ) {
            return false;
        }
        if ( null !== $top && $top < 0.0 ) {
            return false;
        }

        $width = $this->cssPixelDeclarationValue($body, 'width');
        if ( null !== $left && $left > 1440.0 ) {
            return false;
        }
        if ( null !== $left && null !== $width && ($left + $width) > 2560.0 ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $visualNodeMapByClass
     * @param array<string, array<string, mixed>> $visualNodeMapById
     */
    private function isContainedCssOffset(string $className, array $visualNodeMapByClass, array $visualNodeMapById): bool
    {
        $entry = is_array($visualNodeMapByClass[$className] ?? null) ? $visualNodeMapByClass[$className] : array();
        $parentId = isset($entry['parent_id']) && is_scalar($entry['parent_id']) ? (string) $entry['parent_id'] : '';
        $parent = '' !== $parentId && is_array($visualNodeMapById[$parentId] ?? null) ? $visualNodeMapById[$parentId] : array();
        $rect = is_array($entry['rect'] ?? null) ? $entry['rect'] : array();
        $parentRect = is_array($parent['rect'] ?? null) ? $parent['rect'] : array();
        foreach ( array('x', 'y', 'width', 'height') as $key ) {
            if ( ! is_numeric($rect[$key] ?? null) || ! is_numeric($parentRect[$key] ?? null) ) {
                return false;
            }
        }

        $epsilon = 0.5;
        $rectLeft = (float) $rect['x'];
        $rectRight = $rectLeft + (float) $rect['width'];
        $parentLeft = (float) $parentRect['x'];
        $parentRight = $parentLeft + (float) $parentRect['width'];
        $rectTop = (float) $rect['y'];
        $rectBottom = $rectTop + (float) $rect['height'];
        $parentTop = (float) $parentRect['y'];
        $parentBottom = $parentTop + (float) $parentRect['height'];

        return $rectLeft >= $parentLeft - $epsilon
            && $rectRight <= $parentRight + $epsilon
            && $rectTop >= $parentTop - $epsilon
            && $rectBottom <= $parentBottom + $epsilon;
    }

    private function isDecorativeHairlineOffsetRule(string $body): bool
    {
        $height = $this->cssPixelDeclarationValue($body, 'height');
        $left = $this->cssPixelDeclarationValue($body, 'left');
        if ( null === $height || abs($height) > 1.0 || null === $left || abs($left) > 0.5 ) {
            return false;
        }

        return $this->cssDeclarationValue($body, 'position') === 'absolute';
    }

    /**
     * @return array<string, array<string, float>>
     */
    private function cssBaseGeometryIndex(string $css): array
    {
        $baseCss = preg_split('/@media\\b/', $css, 2)[0] ?? $css;
        if ( ! preg_match_all('/\\.(figma-node-[A-Za-z0-9_-]+)\\{([^}]*)\\}/s', $baseCss, $rules, PREG_SET_ORDER) ) {
            return array();
        }

        $index = array();
        foreach ( $rules as $rule ) {
            $className = (string) ($rule[1] ?? '');
            $body = (string) ($rule[2] ?? '');
            $geometry = array();
            foreach ( array('left', 'top', 'width', 'height') as $property ) {
                $value = $this->cssPixelDeclarationValue($body, $property);
                if ( null !== $value ) {
                    $geometry[$property] = $value;
                }
            }
            if ( array() !== $geometry ) {
                $index[$className] = $geometry;
            }
        }

        return $index;
    }

    private function cssPixelDeclarationValue(string $body, string $property): ?float
    {
        return preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . ':\s*(-?\d+(?:\.\d+)?)px(?:;|$)/', $body, $match)
            ? (float) $match[1]
            : null;
    }

    private function cssDeclarationValue(string $body, string $property): ?string
    {
        return preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . ':\s*([^;]+)(?:;|$)/', $body, $match)
            ? trim((string) $match[1])
            : null;
    }

    /**
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @param array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>} $nodeIndex
     * @param array<string, array<string, float>> $cssGeometryIndex
     * @return array<int, array<string, mixed>>
     */
    public function visualOffCanvasDiagnostics(array $visualNodeMap, array $visualNodeMapById, array $nodeIndex, array $cssGeometryIndex): array
    {
        $samples = array();
        foreach ( $visualNodeMap as $entry ) {
            if ( ! is_array($entry) || ! isset($entry['parent_id']) || '' === (string) $entry['parent_id'] || ! is_array($entry['rect'] ?? null) ) {
                continue;
            }
            $parent = $visualNodeMapById[(string) $entry['parent_id']] ?? null;
            if ( ! is_array($parent) || ! is_array($parent['rect'] ?? null) ) {
                continue;
            }
            $rect = $entry['rect'];
            $parentRect = $parent['rect'];
            foreach ( array('x', 'y', 'width', 'height') as $key ) {
                if ( ! is_numeric($rect[$key] ?? null) || ! is_numeric($parentRect[$key] ?? null) ) {
                    continue 2;
                }
            }

            $node = is_array($nodeIndex['by_id'][(string) ($entry['id'] ?? '')] ?? null) ? $nodeIndex['by_id'][(string) $entry['id']] : array();
            $className = isset($entry['emitted_class']) && is_scalar($entry['emitted_class']) ? (string) $entry['emitted_class'] : (string) ($node['class'] ?? '');
            $cssGeometry = '' !== $className && is_array($cssGeometryIndex[$className] ?? null) ? $cssGeometryIndex[$className] : array();
            $sourceRect = $rect;
            if ( array() !== $cssGeometry ) {
                if ( isset($cssGeometry['left']) ) {
                    $rect['x'] = (float) $parentRect['x'] + (float) $cssGeometry['left'];
                }
                if ( isset($cssGeometry['top']) ) {
                    $rect['y'] = (float) $parentRect['y'] + (float) $cssGeometry['top'];
                }
                if ( isset($cssGeometry['width']) ) {
                    $rect['width'] = (float) $cssGeometry['width'];
                }
                if ( isset($cssGeometry['height']) ) {
                    $rect['height'] = (float) $cssGeometry['height'];
                }
            }

            $offCanvas = (float) $rect['x'] < (float) $parentRect['x'] - 100.0
                || (float) $rect['x'] > (float) $parentRect['x'] + (float) $parentRect['width'] + 100.0
                || (float) $rect['x'] + (float) $rect['width'] < (float) $parentRect['x'] - 100.0
                || (float) $rect['y'] < (float) $parentRect['y'] - 100.0
                || (float) $rect['y'] > (float) $parentRect['y'] + (float) $parentRect['height'] + 100.0
                || (float) $rect['y'] + (float) $rect['height'] < (float) $parentRect['y'] - 100.0;
            if ( ! $offCanvas ) {
                continue;
            }

            $sample = $this->diagnosticGeometrySample(
                array(
                    'node_id' => (string) ($entry['id'] ?? ''),
                    'name' => (string) ($entry['name'] ?? ($node['name'] ?? '')),
                    'type' => (string) ($entry['type'] ?? ($node['type'] ?? '')),
                    'class' => $className,
                    'parent_id' => (string) ($entry['parent_id'] ?? ''),
                ),
                $rect,
                $parentRect,
                array() !== $cssGeometry ? $sourceRect : null,
                array() !== $cssGeometry ? 'emitted_css' : ''
            );
            $this->applyDiagnosticReason($sample, $this->visualOffCanvasClassification($entry, $parent), 'off_canvas_visual_node');
            $samples[] = $sample;
        }

        return array_values($samples);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function largeCssOffsetClassification(array $node, array $visualEntry = array()): string
    {
        if ( true === ($node['component_clone_geometry'] ?? false) ) {
            return 'component_clone_geometry_leak';
        }

        if ( true === ($node['empty_visible_container'] ?? false) ) {
            return 'empty_visible_container';
        }

        $intent = $this->largeGeometryIntentClassification($node, $visualEntry);
        if ( '' !== $intent ) {
            return $intent;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $sample
     */
    private function applyDiagnosticReason(array &$sample, string $classification, string $fallbackReason): void
    {
        if ( '' !== $classification ) {
            $sample['classification'] = $classification;
        }
        $sample['reason_code'] = '' !== $classification ? $classification : $fallbackReason;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $parent
     */
    private function visualOffCanvasClassification(array $entry, array $parent): string
    {
        $parentLayout = is_array($parent['layout'] ?? null) ? $parent['layout'] : array();
        $entryLayout = is_array($entry['layout'] ?? null) ? $entry['layout'] : array();
        if ( in_array((string) ($parentLayout['display'] ?? ''), array('flex', 'inline-flex'), true) && 'absolute' !== ($entryLayout['positioning'] ?? null) ) {
            return 'flex_flow_overflow';
        }

        if ( true === ($entry['component_clone_geometry'] ?? false) ) {
            return 'component_clone_geometry_leak';
        }

        $intent = $this->largeGeometryIntentClassification($entry, $entry, $parent);
        if ( '' !== $intent ) {
            return $intent;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $visualEntry
     * @param array<string, mixed>|null $parent
     */
    private function largeGeometryIntentClassification(array $node, array $visualEntry = array(), ?array $parent = null): string
    {
        if ( $this->hasBackgroundArtNameHint($node) || $this->hasBackgroundArtNameHint($visualEntry) ) {
            return 'intended_background_bleed';
        }

        if ( $this->context->assets->hasImagePaintEvidence($node) || $this->context->assets->hasImagePaintEvidence($visualEntry) ) {
            return 'intended_image_crop_bleed';
        }

        if ( $this->isClippedDecorativeGeometry($node, $visualEntry, $parent) ) {
            return 'intended_clipped_decorative_art';
        }

        return '';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function hasBackgroundArtNameHint(array $node): bool
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        if ( '' === $name ) {
            return false;
        }

        foreach ( array('background', 'bg ', 'bg-', 'bg_', 'gradient', 'underlay', 'artwork', 'illustration', 'blob') as $hint ) {
            if ( str_contains($name, $hint) ) {
                return true;
            }
        }

        return false;
    }

    private function hasCssBackgroundImageEvidence(string $cssBody): bool
    {
        $backgroundImage = $this->cssDeclarationValue($cssBody, 'background-image');

        return null !== $backgroundImage && str_contains(strtolower($backgroundImage), 'url(');
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $visualEntry
     * @param array<string, mixed>|null $parent
     */
    private function isClippedDecorativeGeometry(array $node, array $visualEntry, ?array $parent): bool
    {
        $clip = is_array($visualEntry['clip'] ?? null) ? $visualEntry['clip'] : array();
        $parentLayout = is_array($parent['layout'] ?? null) ? $parent['layout'] : array();
        $isClipped = 'parent_clips_content' === ($clip['source'] ?? null) || true === ($parentLayout['clips_content'] ?? false);
        if ( ! $isClipped ) {
            return false;
        }

        if ( $this->hasBackgroundArtNameHint($node) || $this->hasBackgroundArtNameHint($visualEntry) || $this->context->assets->hasImagePaintEvidence($node) || $this->context->assets->hasImagePaintEvidence($visualEntry) ) {
            return true;
        }

        $type = strtoupper((string) ($visualEntry['type'] ?? ($node['type'] ?? '')));
        return in_array($type, array('VECTOR', 'RECTANGLE', 'ROUNDED_RECTANGLE', 'ELLIPSE', 'BOOLEAN_OPERATION'), true)
            && '' === trim((string) ($visualEntry['text']['characters'] ?? $node['characters'] ?? ''));
    }

    /**
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @param array{by_id: array<string, array<string, mixed>>, by_class: array<string, array<string, mixed>>} $nodeIndex
     * @return array<string, mixed>
     */
    public function visualClipDiagnostics(array $visualNodeMap, array $nodeIndex): array
    {
        $samples = array();
        $sourceArea = 0.0;
        $visibleArea = 0.0;
        $visualNodeMapById = $this->visualNodeMapIndex($visualNodeMap);

        foreach ( $visualNodeMap as $entry ) {
            if ( ! is_array($entry) || ! is_array($entry['rect'] ?? null) || ! is_array($entry['visible_rect'] ?? null) ) {
                continue;
            }

            $rect = $entry['rect'];
            $visibleRect = $entry['visible_rect'];
            foreach ( array('width', 'height') as $key ) {
                if ( ! is_numeric($rect[$key] ?? null) || ! is_numeric($visibleRect[$key] ?? null) ) {
                    continue 2;
                }
            }

            $entryArea = max(0.0, (float) $rect['width']) * max(0.0, (float) $rect['height']);
            $entryVisibleArea = max(0.0, (float) $visibleRect['width']) * max(0.0, (float) $visibleRect['height']);
            if ( $entryArea <= 0.0 || $entryVisibleArea >= $entryArea ) {
                continue;
            }

            $sourceArea += $entryArea;
            $visibleArea += $entryVisibleArea;
            $node = is_array($nodeIndex['by_id'][(string) ($entry['id'] ?? '')] ?? null) ? $nodeIndex['by_id'][(string) $entry['id']] : array();
            $parentId = isset($entry['parent_id']) && is_scalar($entry['parent_id']) ? (string) $entry['parent_id'] : '';
            $parent = '' !== $parentId && is_array($visualNodeMapById[$parentId] ?? null) ? $visualNodeMapById[$parentId] : null;
            $sample = array_filter(array(
                'node_id' => (string) ($entry['id'] ?? ''),
                'name' => (string) ($entry['name'] ?? ($node['name'] ?? '')),
                'type' => (string) ($entry['type'] ?? ($node['type'] ?? '')),
                'class' => (string) ($node['class'] ?? ''),
                'parent_id' => $parentId,
                'source_area_px' => $this->context->coverage->reportNumericValue($entryArea),
                'visible_area_px' => $this->context->coverage->reportNumericValue($entryVisibleArea),
                'clipped_area_px' => $this->context->coverage->reportNumericValue($entryArea - $entryVisibleArea),
                'clipped_area_ratio' => round(($entryArea - $entryVisibleArea) / $entryArea, 3),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value);
            $this->applyDiagnosticReason($sample, $this->largeGeometryIntentClassification($node, $entry, $parent), 'clipped_visual_area');
            $samples[] = $sample;
        }

        usort($samples, static fn (array $a, array $b): int => ((float) ($b['clipped_area_px'] ?? 0.0) <=> (float) ($a['clipped_area_px'] ?? 0.0)) ?: strcmp((string) ($a['node_id'] ?? ''), (string) ($b['node_id'] ?? '')));
        $clippedArea = max(0.0, $sourceArea - $visibleArea);

        return array(
            'clipped_visual_node_count' => count($samples),
            'clipped_visual_area_px' => $this->context->coverage->reportNumericValue($clippedArea),
            'visible_visual_area_px' => $this->context->coverage->reportNumericValue($visibleArea),
            'source_visual_area_px' => $this->context->coverage->reportNumericValue($sourceArea),
            'clipped_visual_area_ratio' => $sourceArea > 0.0 ? round($clippedArea / $sourceArea, 3) : 0.0,
            'clipped_visual_nodes' => array_slice($samples, 0, 25),
        );
    }
}
