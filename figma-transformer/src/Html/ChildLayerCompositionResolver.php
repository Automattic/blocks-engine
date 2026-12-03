<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Resolves sibling-layer compositions that should be expressed on a target child
 * instead of emitted as separate visible DOM layers.
 */
final class ChildLayerCompositionResolver
{
    public function __construct(
        private readonly StaticHtmlAssetRegistry $assetRegistry,
        private readonly StaticHtmlValueFormatter $formatter,
    ) {
    }

    /**
     * @param array<int, mixed> $children
     * @return array{clip_paths: array<string, string>, image_mask_paths: array<string, string>, suppressed_child_ids: array<string, string>}
     */
    public function resolveChildMaps(array $children, array &$diagnostics = array()): array
    {
        $imageMaskComposition = $this->imageMaskComposition($children, $diagnostics);

        return array(
            'clip_paths' => $this->simpleMaskClipPathsByTargetId($children),
            'image_mask_paths' => $imageMaskComposition['mask_paths'],
            'suppressed_child_ids' => array_merge(
                $imageMaskComposition['source_ids'],
                $this->samePathVectorStateDuplicateSuppressedChildIds($children)
            ),
        );
    }

    /**
     * @param array<string, mixed> $child
     * @param array{clip_paths: array<string, string>, image_mask_paths: array<string, string>, suppressed_child_ids: array<string, string>} $compositionMaps
     * @return array<string, mixed>
     */
    public function applyToChild(array $child, string $childId, array $compositionMaps): array
    {
        if ( '' !== $childId && isset($compositionMaps['clip_paths'][$childId]) ) {
            $child['_figma_css_clip_path'] = $compositionMaps['clip_paths'][$childId];
        }
        if ( '' !== $childId && isset($compositionMaps['image_mask_paths'][$childId]) ) {
            $child['_figma_css_mask_image_path'] = $compositionMaps['image_mask_paths'][$childId];
        }

        return $child;
    }

    /** @param array<string, mixed> $node */
    public function isMaskOperatorNode(array $node): bool
    {
        $mask = is_array($node['figma_mask'] ?? null) ? $node['figma_mask'] : array();

        return true === ($mask['is_mask'] ?? null) || true === ($node['isMask'] ?? null) || true === ($node['mask'] ?? null);
    }

    /**
     * @param array<int, mixed> $children
     * @return array<string, string>
     */
    private function simpleMaskClipPathsByTargetId(array $children): array
    {
        $nodes = array_values(array_filter($children, 'is_array'));
        $targets = array();
        $masks = array();
        foreach ( $nodes as $index => $node ) {
            if ( ! is_numeric($node['_source_order'] ?? null) ) {
                continue;
            }
            $order = (int) $node['_source_order'];
            if ( $this->isMaskOperatorNode($node) ) {
                $masks[$index] = $order;
            } elseif ( $order < PHP_INT_MAX ) {
                $targets[$order] ??= $node;
            }
        }
        asort($masks, SORT_NUMERIC);
        ksort($targets, SORT_NUMERIC);
        $matches = array();
        foreach ( $masks as $index => $order ) {
            while ( null !== key($targets) && key($targets) <= $order ) {
                next($targets);
            }
            if ( null !== key($targets) ) {
                $matches[$index] = current($targets);
            }
        }
        ksort($matches, SORT_NUMERIC);
        $clipPaths = array();
        foreach ( $matches as $index => $targetNode ) {
            $maskNode = $nodes[$index];
            if ( ! $this->isMaskOperatorNode($maskNode) ) {
                continue;
            }
            $targetId = isset($targetNode['id']) && is_scalar($targetNode['id']) ? (string) $targetNode['id'] : '';
            $clipPath = $this->simpleMaskClipPath($maskNode, $targetNode);
            if ( '' !== $targetId && null !== $clipPath ) {
                $clipPaths[$targetId] = $clipPath;
            }
        }

        return $clipPaths;
    }

    /**
     * @param array<int, mixed> $children
     * @return array{mask_paths: array<string, string>, source_ids: array<string, string>}
     */
    private function imageMaskComposition(array $children, array &$diagnostics): array
    {
        $maskPaths = $sourceIds = array();
        if ( array() === $this->assetRegistry->index() ) {
            return array('mask_paths' => $maskPaths, 'source_ids' => $sourceIds);
        }
        $sources = $overlays = array();
        $steps = array(0.5, 0.5, 0.5, 0.5);
        foreach ( array_values($children) as $index => $node ) {
            if ( ! is_array($node) || $this->isMaskOperatorNode($node) ) {
                continue;
            }
            $assetPath = $this->assetRegistry->resolveNode($node);
            $box = $this->vectorStateBox($node);
            if ( null === $box ) {
                continue;
            }
            $cell = $this->boxCell($box, $steps);
            if ( null === $cell ) {
                continue;
            }
            $id = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
            if ( null !== $assetPath ) {
                $icon = $this->isIconName((string) ($node['name'] ?? '') . ' ' . basename($assetPath)) || 'svg' === strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
                $sources[implode(':', $cell)][(int) $icon][] = array($index, $box, $assetPath, $id);
            } elseif ( '' !== $id && $box['width'] <= 128.0 && $box['height'] <= 128.0 && $this->hasVisibleSolidFill($node) ) {
                $overlays[] = array($id, $box, $cell, $this->isIconName((string) ($node['name'] ?? '')));
            }
        }

        if ( array() === $sources ) {
            return array('mask_paths' => $maskPaths, 'source_ids' => $sourceIds);
        }
        // Bound dense neighboring cells as well as typical sparse layouts.
        $checks = 64 * count($children);
        foreach ( $overlays as [$id, $box, $cell, $icon] ) {
            $match = null;
            foreach ( $this->nearbyBoxCells($cell) as $key ) {
                foreach ( $icon ? array(0, 1) : array(1) as $group ) {
                    foreach ( $sources[$key][$group] ?? array() as $source ) {
                        if ( --$checks < 0 ) {
                            $diagnostics[] = array('severity' => 'warning', 'code' => 'image_mask_comparison_limit', 'message' => 'Image mask composition reached its comparison limit.');
                            break 4;
                        }
                        if ( null !== $match && $source[0] >= $match[0] ) {
                            break;
                        }
                        if ( $this->boxesWithin($box, $source[1], $steps) ) {
                            $match = $source;
                            break;
                        }
                    }
                }
            }
            if ( null !== $match ) {
                $maskPaths[$id] = $match[2];
                $this->assetRegistry->markPathUsed($match[2]);
                if ( '' !== $match[3] ) {
                    $sourceIds[$match[3]] = 'image_mask_alpha_source_suppressed';
                }
            }
        }
        return array('mask_paths' => $maskPaths, 'source_ids' => $sourceIds);
    }

    private function isIconName(string $name): bool
    {
        return 1 === preg_match('/\b(icon|social|facebook|instagram|linkedin|twitter|youtube|tiktok|pinterest|logo|mask)\b/i', $name);
    }

    private function boxCell(array $box, array $steps): ?array
    {
        $cell = array();
        foreach ( array_values($box) as $index => $value ) {
            $coordinate = floor($value / $steps[$index]);
            if ( ! is_finite($coordinate) || abs($coordinate) >= PHP_INT_MAX / 2 ) {
                return null;
            }
            $cell[] = (int) $coordinate;
        }
        return $cell;
    }

    private function nearbyBoxCells(array $cell): \Generator
    {
        foreach ( array(-1, 0, 1) as $a ) {
            foreach ( array(-1, 0, 1) as $b ) {
                foreach ( array(-1, 0, 1) as $c ) {
                    foreach ( array(-1, 0, 1) as $d ) {
                        yield implode(':', array($cell[0] + $a, $cell[1] + $b, $cell[2] + $c, $cell[3] + $d));
                    }
                }
            }
        }
    }

    private function boxesWithin(array $box, array $other, array $steps): bool
    {
        return abs($box['x'] - $other['x']) <= $steps[0]
            && abs($box['y'] - $other['y']) <= $steps[1]
            && abs($box['width'] - $other['width']) <= $steps[2]
            && abs($box['height'] - $other['height']) <= $steps[3];
    }

    /**
     * @param array<int, mixed> $children
     * @return array<string, string>
     */
    private function samePathVectorStateDuplicateSuppressedChildIds(array $children): array
    {
        $groups = array();
        foreach ( array_values(array_filter($children, 'is_array')) as $child ) {
            if ( false === ($child['visible'] ?? true) || $this->isMaskOperatorNode($child) ) {
                continue;
            }

            $id = isset($child['id']) && is_scalar($child['id']) ? (string) $child['id'] : '';
            $candidate = $this->samePathVectorStateCandidate($child);
            if ( '' === $id || null === $candidate ) {
                continue;
            }

            $candidate['id'] = $id;
            $groups[$candidate['key']][] = $candidate;
        }

        $suppressed = array();
        foreach ( $groups as $candidates ) {
            if ( count($candidates) < 2 ) {
                continue;
            }

            $emitted = array();
            $steps = array(1.5, 1.5, 0.5, 0.5);
            foreach ( $candidates as $candidate ) {
                $cell = $this->boxCell($candidate['box'], $steps);
                if ( null === $cell ) {
                    continue;
                }
                $duplicate = false;
                foreach ( $this->nearbyBoxCells($cell) as $key ) {
                    if ( isset($emitted[$key]) && $this->boxesWithin($candidate['box'], $emitted[$key], $steps) ) {
                        $duplicate = true;
                        break;
                    }
                }

                if ( $duplicate ) {
                    $suppressed[$candidate['id']] = 'same_path_vector_state_duplicate_suppressed';
                } else {
                    $emitted[implode(':', $cell)] = $candidate['box'];
                }
            }
        }

        return $suppressed;
    }

    /**
     * @param array<string, mixed> $node
     * @return array{key: string, box: array{x: float, y: float, width: float, height: float}}|null
     */
    private function samePathVectorStateCandidate(array $node): ?array
    {
        $type = strtoupper((string) ($node['type'] ?? ''));
        $pathSignature = $this->vectorPathSignature($node);
        if ( ! self::isUnsupportedVectorType($type) ) {
            $pathSignature = $this->wrappedSingleVectorPathSignature($node, 0);
        } elseif ( ! self::hasVisiblePaintCollection($node) ) {
            return null;
        }
        if ( null === $pathSignature ) {
            return null;
        }

        $box = $this->vectorStateBox($node);
        if ( null === $box || $box['width'] > 128.0 || $box['height'] > 128.0 ) {
            return null;
        }

        return array(
            'key' => $type . '|width:' . $this->formatter->number(round($box['width'], 1)) . '|height:' . $this->formatter->number(round($box['height'], 1)) . '|' . $pathSignature,
            'box' => $box,
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    private function vectorStateBox(array $node): ?array
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $resolved = array();
        foreach ( array('x', 'y', 'width', 'height') as $key ) {
            $value = isset($box[$key]) && is_numeric($box[$key]) ? (float) $box[$key] : (in_array($key, array('x', 'y'), true) ? 0.0 : null);
            if ( null === $value ) {
                return null;
            }
            $resolved[$key] = $value;
        }

        return $resolved;
    }

    /** @param array<string, mixed> $node */
    private function wrappedSingleVectorPathSignature(array $node, int $depth): ?string
    {
        if ( $depth > 3 ) {
            return null;
        }

        $children = array_values(array_filter(is_array($node['children'] ?? null) ? $node['children'] : array(), 'is_array'));
        if ( 1 !== count($children) ) {
            return null;
        }

        $child = $children[0];
        $childType = strtoupper((string) ($child['type'] ?? ''));
        if ( self::isUnsupportedVectorType($childType) && self::hasVisiblePaintCollection($child) ) {
            return $this->vectorPathSignature($child);
        }

        return $this->wrappedSingleVectorPathSignature($child, $depth + 1);
    }

    /** @param array<string, mixed> $node */
    private function vectorPathSignature(array $node): ?string
    {
        $paths = array();
        foreach ( array('pathData', 'path_data', 'd') as $key ) {
            if ( isset($node[$key]) && is_scalar($node[$key]) && '' !== trim((string) $node[$key]) ) {
                $paths[] = trim((string) $node[$key]);
            }
        }

        foreach ( array('fillGeometry', 'strokeGeometry', 'figma_vector_paths') as $key ) {
            if ( ! is_array($node[$key] ?? null) ) {
                continue;
            }
            foreach ( $node[$key] as $entry ) {
                $path = is_array($entry) ? ($entry['data'] ?? $entry['pathData'] ?? $entry['path'] ?? $entry['d'] ?? null) : $entry;
                if ( is_scalar($path) && '' !== trim((string) $path) ) {
                    $paths[] = trim((string) $path);
                }
            }
        }

        if ( empty($paths) ) {
            return null;
        }

        return hash('sha256', implode('|', array_values(array_unique($paths))));
    }

    /** @param array<string, mixed> $node */
    private function hasVisibleSolidFill(array $node): bool
    {
        $paintCollections = array();
        if ( is_array($node['figma_paints']['fills'] ?? null) ) {
            $paintCollections[] = $node['figma_paints']['fills'];
        }
        foreach ( array('fillPaints', 'paints') as $key ) {
            if ( is_array($node[$key] ?? null) ) {
                $paintCollections[] = $node[$key];
            }
        }

        foreach ( $paintCollections as $fills ) {
            foreach ( $fills as $fill ) {
                if ( ! is_array($fill) || 'SOLID' !== strtoupper((string) ($fill['type'] ?? '')) ) {
                    continue;
                }
                if ( false === ($fill['visible'] ?? null) || (isset($fill['opacity']) && is_numeric($fill['opacity']) && (float) $fill['opacity'] <= 0.0) ) {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $maskNode
     * @param array<string, mixed> $targetNode
     */
    private function simpleMaskClipPath(array $maskNode, array $targetNode): ?string
    {
        $maskType = strtoupper((string) ($maskNode['type'] ?? ''));
        if ( ! in_array($maskType, array('RECTANGLE', 'FRAME', 'ELLIPSE'), true) ) {
            return null;
        }

        $maskBox = is_array($maskNode['box'] ?? null) ? $maskNode['box'] : array();
        $targetBox = is_array($targetNode['box'] ?? null) ? $targetNode['box'] : array();
        foreach ( array('width', 'height') as $dimension ) {
            if ( ! isset($maskBox[$dimension], $targetBox[$dimension]) || ! is_numeric($maskBox[$dimension]) || ! is_numeric($targetBox[$dimension]) || 0.0 >= (float) $targetBox[$dimension] ) {
                return null;
            }
        }

        $maskLeft = isset($maskBox['x']) && is_numeric($maskBox['x']) ? (float) $maskBox['x'] : 0.0;
        $maskTop = isset($maskBox['y']) && is_numeric($maskBox['y']) ? (float) $maskBox['y'] : 0.0;
        $targetLeft = isset($targetBox['x']) && is_numeric($targetBox['x']) ? (float) $targetBox['x'] : 0.0;
        $targetTop = isset($targetBox['y']) && is_numeric($targetBox['y']) ? (float) $targetBox['y'] : 0.0;
        $maskWidth = (float) $maskBox['width'];
        $maskHeight = (float) $maskBox['height'];
        $targetWidth = (float) $targetBox['width'];
        $targetHeight = (float) $targetBox['height'];
        $relativeLeft = $maskLeft - $targetLeft;
        $relativeTop = $maskTop - $targetTop;

        if ( 'ELLIPSE' === $maskType ) {
            return 'ellipse(' . $this->formatter->number($maskWidth / 2.0) . 'px ' . $this->formatter->number($maskHeight / 2.0) . 'px at ' . $this->formatter->number($relativeLeft + ($maskWidth / 2.0)) . 'px ' . $this->formatter->number($relativeTop + ($maskHeight / 2.0)) . 'px)';
        }

        $clip = 'inset('
            . $this->formatter->number($relativeTop) . 'px '
            . $this->formatter->number($targetWidth - ($relativeLeft + $maskWidth)) . 'px '
            . $this->formatter->number($targetHeight - ($relativeTop + $maskHeight)) . 'px '
            . $this->formatter->number($relativeLeft) . 'px';
        $radius = $this->simpleMaskRadius($maskNode);
        if ( null !== $radius && $radius > 0.0 ) {
            $clip .= ' round ' . $this->formatter->number($radius) . 'px';
        }

        return $clip . ')';
    }

    /** @param array<string, mixed> $maskNode */
    private function simpleMaskRadius(array $maskNode): ?float
    {
        $box = is_array($maskNode['figma_box'] ?? null) ? $maskNode['figma_box'] : array();
        if ( isset($box['corner_radius']) && is_numeric($box['corner_radius']) ) {
            return (float) $box['corner_radius'];
        }
        if ( isset($maskNode['cornerRadius']) && is_numeric($maskNode['cornerRadius']) ) {
            return (float) $maskNode['cornerRadius'];
        }

        return null;
    }

    public static function isUnsupportedVectorType(string $type): bool
    {
        return in_array($type, array('VECTOR', 'BOOLEAN_OPERATION', 'LINE', 'ELLIPSE', 'STAR', 'POLYGON', 'REGULAR_POLYGON'), true);
    }

    /** @param array<string, mixed> $node */
    public static function hasVisiblePaintCollection(array $node): bool
    {
        foreach ( array('fills', 'strokes', 'background') as $key ) {
            $paints = is_array($node['figma_paints'][$key] ?? null) ? $node['figma_paints'][$key] : array();
            foreach ( $paints as $paint ) {
                if ( is_array($paint) && false !== ($paint['visible'] ?? true) && ((isset($paint['opacity']) && is_numeric($paint['opacity'])) ? (float) $paint['opacity'] > 0.0 : true) ) {
                    return true;
                }
            }
        }

        return false;
    }
}
