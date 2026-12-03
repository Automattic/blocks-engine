<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Classifies component-source clones and reports instance override and clone coverage.
 *
 * @internal
 */
final class StaticHtmlComponentCoverage
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $components
     */
    public function collectComponentCoverageDiagnostics(array $node, array &$components, string $html): void
    {
        $hasOverride = true === ($node['_figma_instance_override_applied'] ?? false);

        if ( $hasOverride || is_array($node['overrides'] ?? null) ) {
            ++$components['override_candidate_node_count'];
        }
        if ( $hasOverride ) {
            ++$components['override_applied_node_count'];
            $components['override_nodes'][] = $this->context->geometry->diagnosticNodeSample($node);
        }
    }

    /**
     * Account for every component-source clone node, including subtrees that the
     * emitter intentionally skips before recursive diagnostics can reach them.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<string, mixed> $components
     */
    public function collectComponentCloneEmissionDiagnostics(array $nodes, array &$components, string $html): void
    {
        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $this->collectComponentCloneEmissionNode($node, $components, $html, null, null);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $components
     */
    private function collectComponentCloneEmissionNode(array $node, array &$components, string $html, ?array $parentNode, ?string $parentOmissionReason): void
    {
        $ownOmissionReason = $this->componentCloneOmissionReason($node, $parentNode, $parentOmissionReason);

        if ( $this->isComponentCloneSourceNode($node) ) {
            ++$components['clone_source_node_count'];
            $sample = $this->componentCloneCoverageSample($node);
            $components['clone_nodes'][] = $sample;

            if ( $this->context->coverage->htmlContainsNodeId($html, (string) ($node['id'] ?? '')) ) {
                ++$components['emitted_clone_node_count'];
            } else {
                $reason = $ownOmissionReason ?? 'unsupported';
                $sample['omission_reason'] = $reason;
                if ( $this->isIntentionalComponentCloneSuppression($reason) ) {
                    ++$components['intentionally_suppressed_clone_node_count'];
                    $components['intentional_suppression_reason_counts'][$reason] = (int) ($components['intentional_suppression_reason_counts'][$reason] ?? 0) + 1;
                    $components['intentionally_suppressed_clone_nodes'][] = $sample;
                } else {
                    ++$components['missing_emitted_clone_node_count'];
                    $components['omission_reason_counts'][$reason] = (int) ($components['omission_reason_counts'][$reason] ?? 0) + 1;
                    $components['missing_emitted_clone_nodes'][] = $sample;
                }
            }
        }

        $childParentOmissionReason = null !== $ownOmissionReason
            ? ($this->isIntentionalComponentCloneSuppression($ownOmissionReason) ? $ownOmissionReason : 'parent-omitted')
            : null;
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $this->collectComponentCloneEmissionNode($child, $components, $html, $node, $childParentOmissionReason);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isComponentCloneSourceNode(array $node): bool
    {
        $sourceId = isset($node['figma_component_source_id']) && is_scalar($node['figma_component_source_id']) ? (string) $node['figma_component_source_id'] : '';
        return '' !== $sourceId || StaticHtmlNodeInspector::hasComponentCloneGeometry($node);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function isComponentSourceDuplicateNode(array $node): bool
    {
        $sourceId = isset($node['figma_component_source_id']) && is_scalar($node['figma_component_source_id']) ? (string) $node['figma_component_source_id'] : '';
        return '' !== $sourceId && ! StaticHtmlNodeInspector::hasComponentCloneGeometry($node);
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function componentCloneCoverageSample(array $node): array
    {
        $sourceId = isset($node['figma_component_source_id']) && is_scalar($node['figma_component_source_id']) ? (string) $node['figma_component_source_id'] : '';
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? max(0.0, (float) $box['width']) : null;
        $height = isset($box['height']) && is_numeric($box['height']) ? max(0.0, (float) $box['height']) : null;
        return array_filter($this->context->geometry->diagnosticNodeSample($node) + array(
            'source_node_id' => $sourceId,
            'component_clone_geometry' => StaticHtmlNodeInspector::hasComponentCloneGeometry($node),
            'width' => null === $width ? null : $this->context->coverage->reportNumericValue($width),
            'height' => null === $height ? null : $this->context->coverage->reportNumericValue($height),
            'visible_area_px' => null === $width || null === $height ? null : $this->context->coverage->reportNumericValue($width * $height),
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function componentCloneOmissionReason(array $node, ?array $parentNode, ?string $parentOmissionReason): ?string
    {
        if ( null !== $parentOmissionReason ) {
            return $parentOmissionReason;
        }
        if ( false === ($node['visible'] ?? null) ) {
            return 'hidden';
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : null;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;
        if ( null !== $width && null !== $height && ($width <= 0.0 || $height <= 0.0) ) {
            return 'zero-area';
        }
        if ( null !== $parentNode && $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($node, $parentNode) ) {
            return 'masked/clipped';
        }
        if ( $this->context->nodes->isInvisibleZeroAreaScaffold($node) ) {
            return 'invisible-zero-area-scaffold';
        }
        if ( $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            return 'mask-source';
        }
        if ( $this->context->assets->isNonRenderingVectorLayer($node) ) {
            return 'non-rendering-vector-layer';
        }
        if ( null !== $parentNode && $this->context->assets->isComposedVectorChild($node, $parentNode) ) {
            return 'composed-into-parent';
        }
        if ( null !== $parentNode && $this->context->semantics->formControlComposesChild($parentNode, $node) ) {
            return 'form-control-composed-into-parent';
        }
        if ( $this->isComponentSourceDuplicateNode($node) ) {
            return 'component_source_duplicate';
        }

        $emptyContainer = $this->context->coverage->emptyVisibleContainerDiagnostic($node, $parentNode);
        if ( null !== $emptyContainer && false === ($emptyContainer['blocks_parity'] ?? true) ) {
            return 'decorative-collapsed';
        }

        $type = strtoupper((string) ($node['type'] ?? ''));
        if ( 'COMPONENT' === $type ) {
            return 'component-root-suppressed';
        }

        return null;
    }

    private function isIntentionalComponentCloneSuppression(string $reason): bool
    {
        return in_array($reason, array('hidden', 'zero-area', 'mask-source', 'composed-into-parent', 'form-control-composed-into-parent', 'non-rendering-vector-layer', 'invisible-zero-area-scaffold', 'component_source_duplicate'), true);
    }

    /** @param array<string, mixed> $node */
    public function subtreeHasComponentCloneGeometry(array $node): bool
    {
        if ( true === ($node['_component_source_clone_geometry'] ?? false) || isset($node['figma_component_source_id']) ) {
            return true;
        }
        foreach ( array('box', 'figma_box') as $boxKey ) {
            $box = is_array($node[$boxKey] ?? null) ? $node[$boxKey] : array();
            if ( 'component_source_clone' === ($box['geometry_semantics'] ?? null) ) {
                return true;
            }
        }
        foreach ( array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array')) as $child ) {
            if ( $this->subtreeHasComponentCloneGeometry($child) ) {
                return true;
            }
        }

        return false;
    }
}
