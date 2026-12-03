<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Collects source coverage and emission diagnostics.
 *
 * @internal
 */
final class StaticHtmlCoverageReport
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * Build the design-system coverage diagnostic: an informational record of
     * how many color/type/spacing tokens were extracted from how many detected
     * style-guide frames. Returns an empty list when no design-system frame was
     * detected, so files without one stay silent.
     *
     * @param array{css: string, coverage: array<string, int>, frame_names: array<int, string>, materialized_node_classes?: array<int, string>} $designSystem
     * @return array<int, array<string, mixed>>
     */
    public function designSystemDiagnostics(array $designSystem): array
    {
        $coverage = is_array($designSystem['coverage'] ?? null) ? $designSystem['coverage'] : array();
        if ( (int) ($coverage['frame_count'] ?? 0) < 1 ) {
            return array();
        }

        return array(
            array(
                'severity'       => 'info',
                'code'           => 'design_system_extracted',
                'message'        => 'Extracted a global design system from detected style-guide frames.',
                'frame_count'    => (int) ($coverage['frame_count'] ?? 0),
                'color_tokens'   => (int) ($coverage['color_tokens'] ?? 0),
                'type_tokens'    => (int) ($coverage['type_tokens'] ?? 0),
                'spacing_tokens' => (int) ($coverage['spacing_tokens'] ?? 0),
                'materialized_type_nodes' => (int) ($coverage['materialized_type_nodes'] ?? 0),
                'frame_names'    => is_array($designSystem['frame_names'] ?? null) ? $designSystem['frame_names'] : array(),
                'materialized_node_classes' => is_array($designSystem['materialized_node_classes'] ?? null) ? $designSystem['materialized_node_classes'] : array(),
            ),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    public function visualNodeMap(array $nodes): array
    {
        return (new VisualNodeMapBuilder($this->context->emissionSession->assetRegistry()->index(), $this->context->renderTextGlyphPaths, $this->context->emittedNodeMetadata))->build($this->withoutSuppressedVisualNodes($nodes));
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function withoutSuppressedVisualNodes(array $nodes): array
    {
        if ( empty($this->context->suppressedVisualNodeIds) ) {
            return $nodes;
        }

        $filtered = array();
        foreach ( $nodes as $node ) {
            if ( ! is_array($node) ) {
                continue;
            }
            $id = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
            if ( '' !== $id && isset($this->context->suppressedVisualNodeIds[$id]) ) {
                continue;
            }
            if ( is_array($node['children'] ?? null) ) {
                $node['children'] = $this->withoutSuppressedVisualNodes($node['children']);
            }
            $filtered[] = $node;
        }

        return $filtered;
    }

    /**
     * Build production-transform diagnostics for Figma import development.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $visualNodeMap
     * @param array<int, array<string, mixed>> $assetFiles
     * @param array<int, string> $fontFamilies
     * @param array<int, array<string, mixed>> $fontUsage
     * @param array<string, mixed> $fontResolution
     * @param array<int, array<string, mixed>> $diagnostics
     * @param array<string, mixed> $sourceLossEvidence
     * @return array<string, mixed>
     */
    public function transformDiagnostics(array $nodes, array $visualNodeMap, array $assetFiles, array $fontFamilies, array $fontUsage, array $fontResolution, string $css, array $diagnostics, string $html = '', array $sourceLossEvidence = array(), ?array $decisionTraceOverride = null, ?array $linksOverride = null): array
    {
        $image = array(
            'paint_refs'      => 0,
            'node_refs'       => 0,
            'resolved_assets' => 0,
            'image_block_count' => 0,
            'total_node_count' => 0,
            'image_block_nodes' => array(),
            'missing_assets'  => array(),
            'asset_nodes'     => array(),
            'asset_node_reason_categories' => array(),
        );
        $vectors = array(
            'nodes'                       => 0,
            'rendered_paths'              => 0,
            'rendered_asset_fallbacks'    => 0,
            'vector_network_decoded'      => 0,
            'boolean_operations_composed' => 0,
            'placeholders'                => 0,
            'placeholder_reasons'         => array(),
            'placeholder_nodes'           => array(),
            'child_composition'           => array(
                'vector_parent_node_count' => 0,
                'vector_child_node_count' => 0,
                'composed_parent_node_count' => 0,
                'uncomposed_parent_node_count' => 0,
                'uncomposed_vector_child_node_count' => 0,
                'sample_nodes' => array(),
            ),
        );
        $geometryDiagnostics = $this->context->geometry->diagnosticGeometryIndexes($nodes, $visualNodeMap, $css);
        $nodeDiagnosticIndex = $geometryDiagnostics['nodes'];
        $cssGeometryIndex = $geometryDiagnostics['emitted_css'];
        $visualNodeMapById = $geometryDiagnostics['visual_by_id'];
        $cssOffsetDiagnostics = $this->context->geometry->cssAbsoluteOffsetDiagnostics($css, $nodeDiagnosticIndex, $geometryDiagnostics['visual_by_class'], $visualNodeMapById);
        $invalidCssDiagnostics = $this->invalidCssNumericTokenDiagnostics($css);
        $visualOffsetDiagnostics = $this->context->geometry->visualOffCanvasDiagnostics($visualNodeMap, $visualNodeMapById, $nodeDiagnosticIndex, $cssGeometryIndex);
        $visualClipDiagnostics = $this->context->geometry->visualClipDiagnostics($visualNodeMap, $nodeDiagnosticIndex);
        $layout = array(
            'large_negative_left_count' => preg_match_all('/left:-[0-9]{3,}/', $css),
            'large_css_offset_count' => count($cssOffsetDiagnostics),
            'large_css_offset_nodes' => $cssOffsetDiagnostics,
            'invalid_css_count' => count($invalidCssDiagnostics),
            'invalid_css_tokens' => $invalidCssDiagnostics,
            'off_canvas_visual_node_count' => count($visualOffsetDiagnostics),
            'off_canvas_visual_nodes' => $visualOffsetDiagnostics,
            'clipped_visual_node_count' => (int) ($visualClipDiagnostics['clipped_visual_node_count'] ?? 0),
            'clipped_visual_area_ratio' => (float) ($visualClipDiagnostics['clipped_visual_area_ratio'] ?? 0.0),
            'clipped_visual_area_px' => (int) ($visualClipDiagnostics['clipped_visual_area_px'] ?? 0),
            'clipped_visual_nodes' => is_array($visualClipDiagnostics['clipped_visual_nodes'] ?? null) ? $visualClipDiagnostics['clipped_visual_nodes'] : array(),
            'large_absolute_offset_count' => 0,
            'large_absolute_offset_nodes' => array(),
            'suppressed_large_absolute_offset_count' => 0,
            'suppressed_large_absolute_offset_reason_counts' => array(),
            'suppressed_large_absolute_offset_nodes' => array(),
            'empty_visible_container_count' => 0,
            'empty_visible_container_blocker_count' => 0,
            'empty_visible_container_categories' => array(),
            'empty_visible_containers' => array(),
            'decorative_underlays'      => array(
                'count' => 0,
                'nodes' => array(),
            ),
            'image_heavy_landmark_candidates' => array(),
            'layout_mismatch_count' => 0,
            'layout_mismatch_status' => 'not_evaluated',
            'stacking_order' => array(
                'mixed_positioning_parent_count' => 0,
                'absolute_child_count' => 0,
                'flow_child_count' => 0,
                'sample_nodes' => array(),
            ),
            'sticky_ghosts' => array(
                'count' => count($this->context->stickyLayoutCoordinator()->stickyGhostCandidates()),
                'candidates' => $this->context->stickyLayoutCoordinator()->stickyGhostCandidates(),
            ),
        );
        $components = array(
            'schema' => 'blocks-engine/figma-transformer/component-coverage/v1',
            'clone_source_node_count' => 0,
            'emitted_clone_node_count' => 0,
            'override_applied_node_count' => 0,
            'override_candidate_node_count' => 0,
            'missing_emitted_clone_node_count' => 0,
            'intentionally_suppressed_clone_node_count' => 0,
            'omission_reason_counts' => array(),
            'intentional_suppression_reason_counts' => array(),
            'clone_nodes' => array(),
            'override_nodes' => array(),
            'missing_emitted_clone_nodes' => array(),
            'intentionally_suppressed_clone_nodes' => array(),
        );
        $effects = array(
            'schema' => 'blocks-engine/figma-transformer/effect-coverage/v1',
            'source_effect_node_count' => 0,
            'emitted_effect_node_count' => 0,
            'missing_emitted_effect_node_count' => 0,
            'intentionally_suppressed_effect_node_count' => 0,
            'by_type' => array(),
            'field_coverage' => array(),
            'omission_reason_counts' => array(),
            'intentional_suppression_reason_counts' => array(),
            'effect_nodes' => array(),
            'missing_emitted_effect_nodes' => array(),
            'intentionally_suppressed_effect_nodes' => array(),
        );
        $maskEffectClipping = array(
            'schema' => 'blocks-engine/figma-transformer/mask-effect-clipping/v1',
            'mask_node_count' => 0,
            'mask_metadata_node_count' => 0,
            'emitted_mask_source_node_count' => 0,
            'suppressed_mask_source_node_count' => 0,
            'clips_content_node_count' => 0,
            'effect_node_count' => 0,
            'clipped_effect_node_count' => 0,
            'by_mask_type' => array(),
            'sample_nodes' => array(),
            'emitted_mask_source_nodes' => array(),
            'suppressed_mask_source_nodes' => array(),
        );

        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $this->collectTransformDiagnostics($node, $image, $vectors, $layout, $components, $effects, $maskEffectClipping, $html, $css);
            }
        }

        $this->context->components->collectComponentCloneEmissionDiagnostics($nodes, $components, $html);

        $image['missing_assets'] = array_values($image['missing_assets']);
        $image['image_block_nodes'] = array_values($image['image_block_nodes']);
        $image['asset_nodes'] = array_slice(array_values($image['asset_nodes']), 0, 50);
        ksort($image['asset_node_reason_categories']);
        $vectors['placeholder_nodes'] = array_values($vectors['placeholder_nodes']);
        $vectors['decode_coverage'] = $this->context->transformDiagnosticsBuilder()->vectorDecodeCoverage($vectors);
        $layout['decorative_underlays']['nodes'] = array_values($layout['decorative_underlays']['nodes']);
        $layout['decorative_underlays']['count'] = count($layout['decorative_underlays']['nodes']);
        $layout['large_absolute_offset_nodes'] = array_values($layout['large_absolute_offset_nodes']);
        $layout['suppressed_large_absolute_offset_nodes'] = array_values($layout['suppressed_large_absolute_offset_nodes']);
        ksort($layout['suppressed_large_absolute_offset_reason_counts']);
        $layout['empty_visible_containers'] = array_values($layout['empty_visible_containers']);
        $layout['empty_visible_container_count'] = count($layout['empty_visible_containers']);
        $layout['empty_visible_container_blocker_count'] = count(array_filter(
            $layout['empty_visible_containers'],
            static fn (array $container): bool => true === ($container['blocks_parity'] ?? true)
        ));
        ksort($layout['empty_visible_container_categories']);
        $layout['image_heavy_landmark_candidates'] = array_values($layout['image_heavy_landmark_candidates']);
        $layout['stacking_order']['sample_nodes'] = array_slice($layout['stacking_order']['sample_nodes'], 0, 25);
        $components['clone_nodes'] = array_slice($components['clone_nodes'], 0, 25);
        $components['override_nodes'] = array_slice($components['override_nodes'], 0, 25);
        $components['missing_emitted_clone_nodes'] = array_slice($components['missing_emitted_clone_nodes'], 0, 25);
        $components['intentionally_suppressed_clone_nodes'] = array_slice($components['intentionally_suppressed_clone_nodes'], 0, 25);
        ksort($components['omission_reason_counts']);
        ksort($components['intentional_suppression_reason_counts']);
        ksort($effects['field_coverage']);
        $effects['effect_nodes'] = array_slice($effects['effect_nodes'], 0, 25);
        $effects['missing_emitted_effect_nodes'] = array_slice($effects['missing_emitted_effect_nodes'], 0, 25);
        $effects['intentionally_suppressed_effect_nodes'] = array_slice($effects['intentionally_suppressed_effect_nodes'], 0, 25);
        ksort($effects['by_type']);
        ksort($effects['omission_reason_counts']);
        ksort($effects['intentional_suppression_reason_counts']);
        ksort($maskEffectClipping['by_mask_type']);
        $maskEffectClipping['sample_nodes'] = array_slice($maskEffectClipping['sample_nodes'], 0, 25);
        $maskEffectClipping['emitted_mask_source_nodes'] = array_slice($maskEffectClipping['emitted_mask_source_nodes'], 0, 25);
        $maskEffectClipping['suppressed_mask_source_nodes'] = array_slice($maskEffectClipping['suppressed_mask_source_nodes'], 0, 25);
        $generatedSvgAssets = $this->generatedSvgAssetDiagnostics($assetFiles);
        $assets = array(
            'emitted_files' => count($assetFiles),
            'paths'         => array_values(array_map(static fn (array $file): string => (string) ($file['path'] ?? ''), $assetFiles)),
        );
        $fontCss = (string) ($fontResolution['css'] ?? '');
        $fonts = array(
            'families'                => $fontFamilies,
            'usage'                   => $fontUsage,
            'count'                   => count($fontFamilies),
            'css_supplied'            => (bool) ($fontResolution['operator_supplied'] ?? false),
            'materialized'            => '' !== $fontCss,
            'missing_css'             => array_values($fontResolution['unresolved_families'] ?? array()),
            'resolved_css'            => array_values($fontResolution['resolved_families'] ?? array()),
            'cdn_families'            => array_values($fontResolution['cdn_families'] ?? array()),
            'family_overrides_applied' => array_values($fontResolution['family_overrides_applied'] ?? array()),
            'coverage'                => array_values($fontResolution['coverage'] ?? array()),
        );

        $text = $this->textCoverageDiagnostics($nodes, $html);
        $links = $linksOverride ?? $this->context->linkState->diagnostics();
        $cssDiagnostics = $this->context->staticHtmlEmissionDiagnostics()->cssDiagnostics($css);
        $htmlArtifactDiagnostics = $this->context->staticHtmlEmissionDiagnostics()->htmlArtifactDiagnostics($html, $css);
        $rawDecisionTraces = $decisionTraceOverride ?? $this->context->breakpointMediaDiffBuilder()->decisionTraces();
        $decisionTraces = null === $decisionTraceOverride
            ? $this->decisionTraceDiagnostics($rawDecisionTraces)
            : DecisionTraceBuilder::summary($rawDecisionTraces);
        $layout['positional_parity'] = $this->context->staticHtmlEmissionDiagnostics()->positionalParityDiagnostics($layout, $css, $decisionTraces);

        return array(
            'schema' => 'blocks-engine/figma-transformer/transform-diagnostics/v1',
            'selection' => $this->selectionDiagnostics($nodes),
            'visual_node_map_summary' => $this->context->staticHtmlEmissionDiagnostics()->visualNodeMapSummary($visualNodeMap),
            'images' => $image,
            'vectors' => $vectors,
            'fonts' => $fonts,
            'text' => $text,
            'components' => $components,
            'effects' => $effects,
            'mask_effect_clipping' => $maskEffectClipping,
            'assets' => $assets,
            'generated_svg_assets' => $generatedSvgAssets,
            'layout' => $layout,
            'decision_traces' => $decisionTraces,
            'links' => $links,
            'css' => $cssDiagnostics,
            'html_artifact' => $htmlArtifactDiagnostics,
            'artifact_quality' => $this->context->transformDiagnosticsBuilder()->artifactQualityDiagnostics($image, $vectors, $fonts, $assets, $generatedSvgAssets, $layout, $links, $text, $components, $effects, $maskEffectClipping, $cssDiagnostics, $htmlArtifactDiagnostics, $rawDecisionTraces, $diagnostics, $sourceLossEvidence),
            'diagnostic_codes' => $this->diagnosticCodeCounts($diagnostics),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $responsiveTraces
     * @return array<string, mixed>
     */
    private function decisionTraceDiagnostics(array $responsiveTraces = array()): array
    {
        foreach ( $responsiveTraces as $trace ) {
            if ( is_array($trace) ) {
                $this->recordDecisionTrace(
                    (string) ($trace['domain'] ?? 'responsive_decision'),
                    (string) ($trace['reason_code'] ?? 'responsive_decision'),
                    array(
                        'id' => (string) ($trace['node_id'] ?? ''),
                        'name' => (string) ($trace['name'] ?? ''),
                        'type' => (string) ($trace['type'] ?? ''),
                    ),
                    (string) ($trace['decision'] ?? 'responsive_override'),
                    null,
                    $trace
                );
            }
        }

        return $this->context->emissionSession->decisionTraceState()->summary();
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     * @param array<string, mixed> $evidence
     */
    public function recordDecisionTrace(string $domain, string $reasonCode, array $node, string $decision, ?array $parentNode = null, array $evidence = array()): void
    {
        $nodeId = (string) ($node['id'] ?? '');
        $class = '' !== $nodeId || ! empty($node['name'] ?? '') ? $this->context->geometry->nodeDiagnosticClass($node) : null;
        $this->context->emissionSession->decisionTraceState()->record(
            $domain,
            $reasonCode,
            $node,
            $decision,
            $parentNode,
            $evidence,
            $this->context->pageState->path,
            $class
        );
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    private function selectionDiagnostics(array $nodes): array
    {
        $frames = array();
        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $frames[] = $this->selectedFrameDiagnostic($node, 'index.html', true);
            }
        }

        return array(
            'schema' => 'blocks-engine/figma-transformer/selection/v1',
            'mode' => count($frames) > 1 ? 'root_nodes' : 'single_root',
            'page_count' => count($frames),
            'selected_frames' => $frames,
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function selectedFrameDiagnostic(array $node, string $path, bool $entrypoint): array
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $assetReferences = $this->countAssetReferences($node);

        return array_filter(array(
            'frame_id' => isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '',
            'name' => isset($node['name']) && is_scalar($node['name']) ? (string) $node['name'] : '',
            'type' => strtoupper((string) ($node['type'] ?? '')),
            'path' => $path,
            'entrypoint' => $entrypoint,
            'width' => $this->reportNumericValue($box['width'] ?? null),
            'height' => $this->reportNumericValue($box['height'] ?? null),
            'node_count' => $this->context->pagePlan->countNodes(array($node)),
            'asset_reference_count' => $assetReferences,
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function countAssetReferences(array $node): int
    {
        $count = (! empty($this->context->emissionSession->vectorEvidence()->explicitNodeAssetReferences($node)) || ! empty($this->context->emissionSession->vectorEvidence()->nodeImagePaints($node))) ? 1 : 0;
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $count += $this->countAssetReferences($child);
            }
        }

        return $count;
    }

    /**
     * @param array<int, array<string, mixed>> $assetFiles
     * @return array<string, mixed>
     */
    private function generatedSvgAssetDiagnostics(array $assetFiles): array
    {
        $assets = array();
        foreach ( $assetFiles as $file ) {
            $sourceId = (string) ($file['source_id'] ?? '');
            if ( 'image/svg+xml' !== ($file['mime_type'] ?? null) || ! str_starts_with($sourceId, 'generated-vector-') ) {
                continue;
            }

            $content = (string) ($file['content'] ?? '');
            $assets[] = array_merge(array(
                'id'        => $sourceId,
                'path'      => (string) ($file['path'] ?? ''),
                'mime_type' => 'image/svg+xml',
                'bytes'     => strlen($content),
                'hash'      => hash('sha256', $content),
            ), $this->context->assets->svgAssetMetrics($content));
        }

        usort($assets, static fn (array $a, array $b): int => ((int) $b['bytes'] <=> (int) $a['bytes']) ?: strcmp((string) $a['path'], (string) $b['path']));

        return array(
            'schema' => 'blocks-engine/figma-transformer/generated-svg-assets/v1',
            'threshold_bytes' => StaticHtmlAssets::EXTERNAL_VECTOR_SVG_BYTES,
            'count' => count($assets),
            'bytes' => array_sum(array_map(static fn (array $asset): int => (int) ($asset['bytes'] ?? 0), $assets)),
            'gzip_bytes' => $this->sumNullableAssetMetric($assets, 'gzip_bytes'),
            'path_element_count' => array_sum(array_map(static fn (array $asset): int => (int) ($asset['path_element_count'] ?? 0), $assets)),
            'path_data_bytes' => array_sum(array_map(static fn (array $asset): int => (int) ($asset['path_data_bytes'] ?? 0), $assets)),
            'largest_path_data_bytes' => empty($assets) ? 0 : max(array_map(static fn (array $asset): int => (int) ($asset['largest_path_data_bytes'] ?? 0), $assets)),
            'unique_path_data_count' => $this->uniqueAssetPathDataCount($assets),
            'duplicate_path_data_count' => $this->duplicateAssetPathDataCount($assets),
            'paths' => array_values(array_map(static fn (array $asset): string => (string) ($asset['path'] ?? ''), $assets)),
            'largest_assets' => array_slice($assets, 0, 10),
            'assets' => $assets,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     */
    private function sumNullableAssetMetric(array $assets, string $key): ?int
    {
        $sum = 0;
        foreach ( $assets as $asset ) {
            if ( ! array_key_exists($key, $asset) || null === $asset[$key] ) {
                return null;
            }
            $sum += (int) $asset[$key];
        }

        return $sum;
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     */
    private function uniqueAssetPathDataCount(array $assets): int
    {
        $hashes = array();
        foreach ( $assets as $asset ) {
            foreach ( is_array($asset['path_data_hashes'] ?? null) ? $asset['path_data_hashes'] : array() as $hash ) {
                if ( is_scalar($hash) && '' !== (string) $hash ) {
                    $hashes[(string) $hash] = true;
                }
            }
        }

        return count($hashes);
    }

    /**
     * @param array<int, array<string, mixed>> $assets
     */
    private function duplicateAssetPathDataCount(array $assets): int
    {
        $pathDataCount = array_sum(array_map(static fn (array $asset): int => (int) ($asset['path_data_count'] ?? 0), $assets));

        return max(0, $pathDataCount - $this->uniqueAssetPathDataCount($assets));
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $image
     * @param array<string, mixed> $vectors
     * @param array<string, mixed> $layout
     * @param array<string, mixed> $components
     * @param array<string, mixed> $effects
     * @param array<string, mixed> $maskEffectClipping
     */
    private function collectTransformDiagnostics(array $node, array &$image, array &$vectors, array &$layout, array &$components, array &$effects, array &$maskEffectClipping, string $html, string $css, ?array $parentNode = null, ?string $parentSuppressionReason = null): void
    {
        if ( $this->context->stickyLayoutCoordinator()->isSuppressedStickyGhost($node) ) {
            return;
        }

        ++$image['total_node_count'];

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();

        $suppressionReason = false === ($node['visible'] ?? null)
            ? 'hidden_descendant_suppressed'
            : $this->suppressedLayoutDiagnosticReason($node, $parentSuppressionReason);

        if ( null !== $parentNode ) {
            $offset = $this->context->geometry->largeAbsoluteOffsetDiagnostic($node, $parentNode);
            if ( null !== $offset ) {
                if ( null !== $suppressionReason ) {
                    $offset['suppression_reason'] = $suppressionReason;
                    ++$layout['suppressed_large_absolute_offset_count'];
                    $layout['suppressed_large_absolute_offset_reason_counts'][$suppressionReason] = (int) ($layout['suppressed_large_absolute_offset_reason_counts'][$suppressionReason] ?? 0) + 1;
                    $layout['suppressed_large_absolute_offset_nodes'][] = $offset;
                } else {
                    ++$layout['large_absolute_offset_count'];
                    $layout['large_absolute_offset_nodes'][] = $offset;
                }
            }
        }

        if ( null !== $parentNode && $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($node, $parentNode) ) {
            $layout['decorative_underlays']['nodes'][] = $this->decorativeUnderlayDiagnostic($node, $parentNode);
        }

        $stackingOrder = $this->stackingOrderDiagnostic($node);
        if ( null !== $stackingOrder ) {
            ++$layout['stacking_order']['mixed_positioning_parent_count'];
            $layout['stacking_order']['absolute_child_count'] += (int) ($stackingOrder['absolute_child_count'] ?? 0);
            $layout['stacking_order']['flow_child_count'] += (int) ($stackingOrder['flow_child_count'] ?? 0);
            $layout['stacking_order']['sample_nodes'][] = $stackingOrder;
        }

        $this->context->components->collectComponentCoverageDiagnostics($node, $components, $html);
        $this->collectEffectCoverageDiagnostics($node, $effects, $maskEffectClipping, $html, $css);
        $this->collectMaskEffectClippingDiagnostics($node, $maskEffectClipping, $html);

        if ( null !== $parentNode && $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            return;
        }

        $emptyContainer = $this->emptyVisibleContainerDiagnostic($node, $parentNode);
        if ( null !== $emptyContainer ) {
            $layout['empty_visible_containers'][] = $emptyContainer;
            $category = (string) ($emptyContainer['category'] ?? 'empty_visible_container');
            $layout['empty_visible_container_categories'][$category] = (int) ($layout['empty_visible_container_categories'][$category] ?? 0) + 1;
        }

        $landmarkCandidate = $this->imageHeavyLandmarkCandidate($node);
        if ( null !== $landmarkCandidate ) {
            $layout['image_heavy_landmark_candidates'][] = $landmarkCandidate;
        }

        $imagePaints = $this->context->emissionSession->vectorEvidence()->nodeImagePaints($node);
        if ( ! empty($imagePaints) ) {
            $image['paint_refs'] += count($imagePaints);
        }

        $assetReferences = $this->context->emissionSession->vectorEvidence()->explicitNodeAssetReferences($node);
        $hasAssetExpectation = ! empty($assetReferences) || ! empty($imagePaints);
        if ( $hasAssetExpectation ) {
            ++$image['node_refs'];
            $assetPath = $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node);
            $emitted = $this->htmlContainsNodeId($html, (string) ($node['id'] ?? ''));
            $reason = $this->assetNodeEmissionReason($node, $assetPath, $emitted, $parentNode);
            $sourceLossReason = $emitted ? null : $suppressionReason;
            $assetNode = $this->assetCoverageNodeSample($node, $assetReferences, $this->context->assets->imagePaintReferences($node), $assetPath, $emitted, $reason, $sourceLossReason);
            $image['asset_nodes'][] = $assetNode;
            $image['asset_node_reason_categories'][$reason] = (int) ($image['asset_node_reason_categories'][$reason] ?? 0) + 1;

            if ( null !== $assetPath ) {
                ++$image['resolved_assets'];
                ++$image['image_block_count'];
                $image['image_block_nodes'][] = array(
                    'node_id' => (string) ($node['id'] ?? ''),
                    'name'    => (string) ($node['name'] ?? ''),
                    'type'    => strtoupper((string) ($node['type'] ?? '')),
                    'path'    => $assetPath,
                    'reason'  => $reason,
                );
            } else {
                $image['missing_assets'][] = $assetNode;
            }
        }

        $type = strtoupper((string) ($node['type'] ?? ''));
        $booleanComposedChildren = false;
        if ( ChildLayerCompositionResolver::isUnsupportedVectorType($type) ) {
            if ( 'non_renderable_unsupported_vector_suppressed' === $suppressionReason ) {
                return;
            }
            if ( $this->context->assets->isNonRenderingVectorLayer($node) ) {
                return;
            }

            ++$vectors['nodes'];
            $this->collectVectorChildCompositionDiagnostics($node, $vectors, $parentNode);
            $vectorSvg = $this->context->emissionSession->vectorSvgRenderer()->supportedVectorSvg($node, $type, $parentNode);
            if ( null !== $vectorSvg ) {
                ++$vectors['rendered_paths'];
                if ( $this->vectorPathsIncludeNetworkSource($node) ) {
                    ++$vectors['vector_network_decoded'];
                }
                if ( 'BOOLEAN_OPERATION' === $type && ! empty($this->context->nodeInspector()->nodeList($node)) ) {
                    ++$vectors['boolean_operations_composed'];
                    $booleanComposedChildren = true;
                }
            } elseif ( null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node) ) {
                ++$vectors['rendered_asset_fallbacks'];
            } else {
                ++$vectors['placeholders'];
                $placeholder = $this->context->emissionSession->vectorSvgRenderer()->vectorPlaceholderDiagnostic($node, $type, $parentNode);
                $reason = (string) ($placeholder['reason'] ?? 'unknown');
                $vectors['placeholder_reasons'][$reason] = (int) ($vectors['placeholder_reasons'][$reason] ?? 0) + 1;
                $vectors['placeholder_nodes'][] = $placeholder;
            }
        }

        // A composed boolean operation folds its child geometry into one SVG, so
        // the children are not emitted separately; mirror that here to keep the
        // vector counts aligned with what is actually rendered.
        if ( $booleanComposedChildren ) {
            return;
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                if ( $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($child, $node) ) {
                    $this->collectClippedChildOmissionDiagnostics($child, $image, $html, $node);
                    continue;
                }
                $this->collectTransformDiagnostics($child, $image, $vectors, $layout, $components, $effects, $maskEffectClipping, $html, $css, $node, $suppressionReason);
            }
        }
    }

    private function suppressedLayoutDiagnosticReason(array $node, ?string $parentSuppressionReason): ?string
    {
        if ( null !== $parentSuppressionReason ) {
            return $parentSuppressionReason;
        }

        $id = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
        if ( '' !== $id && isset($this->context->suppressedVisualNodeIds[$id]) ) {
            return $this->context->suppressedVisualNodeIds[$id];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $effects
     * @param array<string, mixed> $maskEffectClipping
     */
    private function collectEffectCoverageDiagnostics(array $node, array &$effects, array &$maskEffectClipping, string $html, string $css): void
    {
        $nodeEffects = is_array($node['figma_effects'] ?? null) ? $node['figma_effects'] : array();
        if ( empty($nodeEffects) ) {
            return;
        }

        ++$effects['source_effect_node_count'];
        ++$maskEffectClipping['effect_node_count'];
        foreach ( $nodeEffects as $effect ) {
            if ( ! is_array($effect) ) {
                continue;
            }
            $type = (string) ($effect['type'] ?? 'unknown');
            $effects['by_type'][$type] = (int) ($effects['by_type'][$type] ?? 0) + 1;
            foreach ( array('source_type', 'offset_x', 'offset_y', 'radius', 'spread', 'color', 'opacity', 'visible', 'blend_mode', 'show_shadow_behind_node') as $field ) {
                if ( array_key_exists($field, $effect) ) {
                    $effects['field_coverage'][$field] = (int) ($effects['field_coverage'][$field] ?? 0) + 1;
                }
            }
        }

        $sample = $this->context->geometry->diagnosticNodeSample($node);
        $sample['effect_types'] = array_values(array_map(
            static fn (array $effect): string => (string) ($effect['type'] ?? 'unknown'),
            array_filter($nodeEffects, 'is_array')
        ));
        $effects['effect_nodes'][] = $sample;

        $class = $this->context->geometry->nodeDiagnosticClass($node);
        $hasEffectCss = str_contains($css, '.' . $class . '{') && preg_match('/\.' . preg_quote($class, '/') . '\{[^}]*(?:box-shadow|text-shadow|filter|backdrop-filter):/s', $css);
        if ( $hasEffectCss ) {
            ++$effects['emitted_effect_node_count'];
            return;
        }

        $reason = $this->effectOmissionReason($node);
        $sample['reason'] = $reason;
        if ( $this->isIntentionalEffectSuppression($reason) ) {
            ++$effects['intentionally_suppressed_effect_node_count'];
            $effects['intentional_suppression_reason_counts'][$reason] = (int) ($effects['intentional_suppression_reason_counts'][$reason] ?? 0) + 1;
            $effects['intentionally_suppressed_effect_nodes'][] = $sample;
            return;
        }

        ++$effects['missing_emitted_effect_node_count'];
        $effects['omission_reason_counts'][$reason] = (int) ($effects['omission_reason_counts'][$reason] ?? 0) + 1;
        $effects['missing_emitted_effect_nodes'][] = $sample;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function effectOmissionReason(array $node): string
    {
        if ( false === ($node['visible'] ?? null) ) {
            return 'hidden';
        }
        if ( $this->nodeHasZeroArea($node) ) {
            return 'zero_area';
        }
        if ( $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            return 'mask-source';
        }
        if ( $this->context->components->isComponentSourceDuplicateNode($node) ) {
            return 'component_source_duplicate';
        }

        return 'not_emitted';
    }

    private function isIntentionalEffectSuppression(string $reason): bool
    {
        return in_array($reason, array('hidden', 'zero_area', 'mask-source', 'component_source_duplicate'), true);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $maskEffectClipping
     */
    private function collectMaskEffectClippingDiagnostics(array $node, array &$maskEffectClipping, string $html): void
    {
        $mask = is_array($node['figma_mask'] ?? null) ? $node['figma_mask'] : array();
        if ( ! empty($mask) ) {
            ++$maskEffectClipping['mask_metadata_node_count'];
            $maskSample = $this->context->geometry->diagnosticNodeSample($node);
            foreach ( array('is_mask', 'type', 'frame_mask_disabled', 'is_clip') as $field ) {
                if ( array_key_exists($field, $mask) ) {
                    $maskSample[$field] = $mask[$field];
                }
            }
            if ( isset($mask['type']) && is_scalar($mask['type']) ) {
                $maskType = (string) $mask['type'];
                $maskEffectClipping['by_mask_type'][$maskType] = (int) ($maskEffectClipping['by_mask_type'][$maskType] ?? 0) + 1;
            }
            $maskEffectClipping['sample_nodes'][] = $maskSample;
        }
        if ( $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            ++$maskEffectClipping['mask_node_count'];
            if ( $this->htmlContainsNodeId($html, (string) ($node['id'] ?? '')) ) {
                ++$maskEffectClipping['emitted_mask_source_node_count'];
                $maskEffectClipping['emitted_mask_source_nodes'][] = $maskSample ?? $this->context->geometry->diagnosticNodeSample($node);
            } else {
                ++$maskEffectClipping['suppressed_mask_source_node_count'];
                $maskEffectClipping['suppressed_mask_source_nodes'][] = $maskSample ?? $this->context->geometry->diagnosticNodeSample($node);
            }
        }
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( true === ($layout['clips_content'] ?? false) ) {
            ++$maskEffectClipping['clips_content_node_count'];
        }
        if ( ! empty($node['figma_effects']) && true === ($layout['clips_content'] ?? false) ) {
            ++$maskEffectClipping['clipped_effect_node_count'];
            $maskEffectClipping['sample_nodes'][] = $this->context->geometry->diagnosticNodeSample($node);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $vectors
     */
    private function collectVectorChildCompositionDiagnostics(array $node, array &$vectors, ?array $parentNode): void
    {
        $children = array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array'));
        $vectorChildren = array_filter($children, fn (array $child): bool => ChildLayerCompositionResolver::isUnsupportedVectorType(strtoupper((string) ($child['type'] ?? ''))));
        if ( empty($vectorChildren) ) {
            return;
        }

        ++$vectors['child_composition']['vector_parent_node_count'];
        $vectors['child_composition']['vector_child_node_count'] += count($vectorChildren);
        if ( null !== $this->context->emissionSession->vectorSvgRenderer()->supportedVectorSvg($node, strtoupper((string) ($node['type'] ?? '')), $parentNode) ) {
            ++$vectors['child_composition']['composed_parent_node_count'];
            return;
        }

        ++$vectors['child_composition']['uncomposed_parent_node_count'];
        $vectors['child_composition']['uncomposed_vector_child_node_count'] += count($vectorChildren);
        $sample = $this->context->geometry->diagnosticNodeSample($node);
        $sample['vector_child_count'] = count($vectorChildren);
        $vectors['child_composition']['sample_nodes'][] = $sample;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>|null
     */
    private function stackingOrderDiagnostic(array $node): ?array
    {
        $children = array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array'));
        if ( count($children) < 2 ) {
            return null;
        }
        $absolute = 0;
        $flow = 0;
        $childLayerRoles = array();
        $childZIndexReasons = array();
        foreach ( $children as $child ) {
            $layout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($layout['positioning'] ?? null) ) {
                ++$absolute;
            } else {
                ++$flow;
            }

            $stackingContextPlan = $this->context->layoutIntentClassifier()->stackingContextPlan($child, $node);
            $role = is_string($stackingContextPlan['sibling_role'] ?? null) ? $stackingContextPlan['sibling_role'] : $this->context->layoutIntentClassifier()->siblingLayerRole($child, $node);
            $childLayerRoles[$role] = (int) ($childLayerRoles[$role] ?? 0) + 1;
            $zIndexReason = is_string($stackingContextPlan['z_index_reason'] ?? null) ? $stackingContextPlan['z_index_reason'] : null;
            if ( null !== $zIndexReason ) {
                $childZIndexReasons[$zIndexReason] = (int) ($childZIndexReasons[$zIndexReason] ?? 0) + 1;
            }
        }
        if ( 0 === $absolute || 0 === $flow ) {
            return null;
        }
        ksort($childLayerRoles);
        ksort($childZIndexReasons);
        $stackingContextPlan = $this->context->layoutIntentClassifier()->stackingContextPlan($node);

        return array_merge($this->context->geometry->diagnosticNodeSample($node), array(
            'absolute_child_count' => $absolute,
            'flow_child_count' => $flow,
            'child_layer_roles' => $childLayerRoles,
            'child_z_index_reasons' => $childZIndexReasons,
            'local_stacking_reasons' => is_array($stackingContextPlan['local_reasons'] ?? null) ? $stackingContextPlan['local_reasons'] : array(),
        ));
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, string> $assetReferences
     * @param array<int, string> $paintReferences
     * @return array<string, mixed>
     */
    private function assetCoverageNodeSample(array $node, array $assetReferences, array $paintReferences, ?string $assetPath, bool $emitted, string $reason, ?string $sourceLossReason = null): array
    {
        return array_filter(array(
            'node_id' => (string) ($node['id'] ?? ''),
            'name' => (string) ($node['name'] ?? ''),
            'type' => strtoupper((string) ($node['type'] ?? '')),
            'class' => $this->context->geometry->nodeDiagnosticClass($node),
            'emitted' => $emitted,
            'reason' => $reason,
            'source_loss_reason' => $sourceLossReason,
            'path' => $assetPath,
            'refs' => array_values(array_unique(array_merge($assetReferences, $paintReferences))),
        ), static fn (mixed $value): bool => null !== $value && '' !== $value && array() !== $value);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function assetNodeEmissionReason(array $node, ?string $assetPath, bool $emitted, ?array $parentNode = null): string
    {
        if ( false === ($node['visible'] ?? true) ) {
            return 'hidden';
        }
        if ( null !== $parentNode && $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($node, $parentNode) ) {
            return 'clipped_masked';
        }
        if ( null !== $parentNode && false === ($parentNode['visible'] ?? true) ) {
            return 'hidden_parent';
        }
        if ( $this->nodeHasZeroArea($node) ) {
            return 'zero_area';
        }
        if ( null === $assetPath ) {
            $references = array_merge($this->context->emissionSession->vectorEvidence()->explicitNodeAssetReferences($node), $this->context->assets->imagePaintReferences($node));
            if ( empty($references) ) {
                return 'no_archive_asset_hash';
            }

            return $this->context->emissionSession->assetRegistry()->unavailableReason($references) ?? 'no_archive_asset';
        }
        if ( $emitted ) {
            return 'converted_to_background';
        }

        return null !== $parentNode ? 'parent_omitted' : 'not_emitted';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $image
     * @param array<string, mixed> $parentNode
     */
    private function collectClippedChildOmissionDiagnostics(array $node, array &$image, string $html, array $parentNode): void
    {
        $imagePaints = $this->context->emissionSession->vectorEvidence()->nodeImagePaints($node);
        $assetReferences = $this->context->emissionSession->vectorEvidence()->explicitNodeAssetReferences($node);
        if ( ! empty($assetReferences) || ! empty($imagePaints) ) {
            ++$image['node_refs'];
            $assetPath = $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node);
            $reason = $this->assetNodeEmissionReason($node, $assetPath, $this->htmlContainsNodeId($html, (string) ($node['id'] ?? '')), $parentNode);
            $assetNode = $this->assetCoverageNodeSample($node, $assetReferences, $this->context->assets->imagePaintReferences($node), $assetPath, false, $reason, 'clipped_masked');
            $image['asset_nodes'][] = $assetNode;
            $image['asset_node_reason_categories'][$reason] = (int) ($image['asset_node_reason_categories'][$reason] ?? 0) + 1;
            if ( null === $assetPath ) {
                $image['missing_assets'][] = $assetNode;
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function nodeHasZeroArea(array $node): bool
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : null;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;

        return null !== $width && null !== $height && ($width <= 0.0 || $height <= 0.0);
    }

    /**
     * Whether a node's decoded vector geometry originates from a raw Figma
     * vectorNetwork blob, used to credit network-decode coverage distinctly
     * from ready-made path/command-blob geometry.
     *
     * @param array<string, mixed> $node
     */
    private function vectorPathsIncludeNetworkSource(array $node): bool
    {
        if ( ! is_array($node['figma_vector_paths'] ?? null) ) {
            return false;
        }

        foreach ( $node['figma_vector_paths'] as $path ) {
            if ( is_array($path) && str_starts_with((string) ($path['source'] ?? ''), 'vectorData.vectorNetworkBlob') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    private function textCoverageDiagnostics(array $nodes, string $html): array
    {
        $coverage = array(
            'schema' => 'blocks-engine/figma-transformer/text-coverage/v1',
            'decoded_text_node_count' => 0,
            'emitted_text_node_count' => 0,
            'intentionally_suppressed_text_node_count' => 0,
            'empty_decoded_text_node_count' => 0,
            'missing_emitted_text_node_count' => 0,
            'missing_emitted_text_reason_categories' => array(),
            'intentional_suppression_reason_counts' => array(),
            'empty_decoded_text_nodes' => array(),
            'missing_emitted_text_nodes' => array(),
            'intentionally_suppressed_text_nodes' => array(),
        );

        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $page = array(
                    'page_id' => (string) ($node['id'] ?? ''),
                    'page_name' => (string) ($node['name'] ?? ''),
                );
                $this->appendTextCoverageDiagnostics($node, $html, $coverage, $page, true, null, null);
            }
        }

        $coverage['empty_decoded_text_nodes'] = array_slice($coverage['empty_decoded_text_nodes'], 0, 25);
        $coverage['missing_emitted_text_nodes'] = array_slice($coverage['missing_emitted_text_nodes'], 0, 25);
        $coverage['intentionally_suppressed_text_nodes'] = array_slice($coverage['intentionally_suppressed_text_nodes'], 0, 25);
        ksort($coverage['missing_emitted_text_reason_categories']);
        ksort($coverage['intentional_suppression_reason_counts']);

        return $coverage;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $coverage
     * @param array{page_id: string, page_name: string} $page
     */
    private function appendTextCoverageDiagnostics(array $node, string $html, array &$coverage, array $page, bool $isRoot, ?array $parentNode, ?string $ancestorOmissionReason): void
    {
        if ( $this->context->staticHtmlSemanticClassifier()->isInputLike($node) && $this->htmlContainsNodeId($html, (string) ($node['id'] ?? '')) ) {
            return;
        }

        if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) ) {
            $rawText = $this->context->text->rawDecodedText($node);
            if ( '' === trim($rawText) ) {
                ++$coverage['empty_decoded_text_node_count'];
                $coverage['empty_decoded_text_nodes'][] = $this->textCoverageNodeSample($node, $page, 0);
            } else {
                ++$coverage['decoded_text_node_count'];
                if ( $this->htmlContainsNodeId($html, (string) ($node['id'] ?? '')) ) {
                    ++$coverage['emitted_text_node_count'];
                } else {
                    $reason = $this->textOmissionReason($node, $isRoot, $parentNode, $ancestorOmissionReason);
                    $sample = $this->textCoverageNodeSample($node, $page, mb_strlen($rawText));
                    $sample['reason'] = $reason;
                    if ( $this->isIntentionalTextOmissionReason($reason) ) {
                        ++$coverage['intentionally_suppressed_text_node_count'];
                        $coverage['intentional_suppression_reason_counts'][$reason] = (int) ($coverage['intentional_suppression_reason_counts'][$reason] ?? 0) + 1;
                        $coverage['intentionally_suppressed_text_nodes'][] = $sample;
                    } else {
                        ++$coverage['missing_emitted_text_node_count'];
                        $coverage['missing_emitted_text_reason_categories'][$reason] = (int) ($coverage['missing_emitted_text_reason_categories'][$reason] ?? 0) + 1;
                        $coverage['missing_emitted_text_nodes'][] = $sample;
                    }
                }
            }
        }

        $childAncestorOmissionReason = $this->textSubtreeOmissionReason($node, $isRoot, $parentNode, $ancestorOmissionReason);
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $this->appendTextCoverageDiagnostics($child, $html, $coverage, $page, false, $node, $childAncestorOmissionReason);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function textSubtreeOmissionReason(array $node, bool $isRoot, ?array $parentNode, ?string $ancestorOmissionReason): ?string
    {
        if ( null !== $ancestorOmissionReason ) {
            return $ancestorOmissionReason;
        }
        $suppressionReason = $this->suppressedLayoutDiagnosticReason($node, null);
        if ( null !== $suppressionReason ) {
            return $suppressionReason;
        }
        if ( ! $isRoot && false === ($node['visible'] ?? null) ) {
            return 'hidden';
        }
        if ( null !== $parentNode && $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($node, $parentNode) ) {
            return 'clipped_masked';
        }
        if ( $this->isDecorativeTextContainer($node) ) {
            return 'decorative';
        }
        if ( $this->context->components->isComponentSourceDuplicateNode($node) ) {
            return 'component_source_duplicate';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function textOmissionReason(array $node, bool $isRoot, ?array $parentNode, ?string $ancestorOmissionReason): string
    {
        if ( null !== $ancestorOmissionReason ) {
            return $ancestorOmissionReason;
        }
        $suppressionReason = $this->suppressedLayoutDiagnosticReason($node, null);
        if ( null !== $suppressionReason ) {
            return $suppressionReason;
        }
        if ( ! $isRoot && false === ($node['visible'] ?? null) ) {
            return 'hidden';
        }
        if ( null !== $parentNode && $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($node, $parentNode) ) {
            return 'clipped_masked';
        }
        if ( $this->nodeHasZeroArea($node) ) {
            return 'zero_area';
        }
        if ( null !== $parentNode && ($this->context->staticHtmlSemanticClassifier()->isInputLike($parentNode) || $this->context->staticHtmlSemanticClassifier()->isTextareaLike($parentNode)) && $this->context->staticHtmlSemanticClassifier()->isFormControlPlaceholderChild($node) ) {
            return 'converted_to_form_control';
        }
        if ( null !== $parentNode && $this->context->staticHtmlSemanticClassifier()->isSpatialFormControlLabel($node, $parentNode) ) {
            return 'converted_to_form_control';
        }
        if ( null !== $parentNode && $this->context->semantics->isListMarkerTextChild($node) ) {
            return 'list_marker';
        }
        if ( $this->context->components->isComponentSourceDuplicateNode($node) ) {
            return 'component_source_duplicate';
        }
        if ( StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $this->context->text->rawDecodedText($node)) ) {
            return 'decorative';
        }

        return null !== $parentNode ? 'parent_omitted' : 'not_emitted';
    }

    private function isIntentionalTextOmissionReason(string $reason): bool
    {
        return in_array($reason, array('hidden', 'clipped_masked', 'zero_area', 'converted_to_form_control', 'decorative', 'list_marker', 'component_source_duplicate', 'root_off_canvas_child_suppressed'), true);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isDecorativeTextContainer(array $node): bool
    {
        return 'TEXT' === strtoupper((string) ($node['type'] ?? '')) && StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $this->context->text->rawDecodedText($node));
    }

    public function htmlContainsNodeId(string $html, string $nodeId): bool
    {
        return '' !== $nodeId && str_contains($html, 'data-figma-node-id="' . $this->context->valueFormatter()->sanitizeAttribute($nodeId) . '"');
    }

    /**
     * @param array<string, mixed> $node
     * @param array{page_id: string, page_name: string} $page
     * @return array<string, mixed>
     */
    private function textCoverageNodeSample(array $node, array $page, int $characterCount): array
    {
        return array_filter(array(
            'node_id' => (string) ($node['id'] ?? ''),
            'name' => (string) ($node['name'] ?? ''),
            'type' => strtoupper((string) ($node['type'] ?? '')),
            'class' => $this->context->geometry->nodeDiagnosticClass($node),
            'page_id' => $page['page_id'],
            'page_name' => $page['page_name'],
            'character_count' => $characterCount,
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>|null
     */
    public function emptyVisibleContainerDiagnostic(array $node, ?array $parentNode = null): ?array
    {
        $type = strtoupper((string) ($node['type'] ?? ''));
        if ( ! in_array($type, array('FRAME', 'GROUP', 'COMPONENT', 'INSTANCE', 'SECTION'), true) || false === ($node['visible'] ?? true) ) {
            return null;
        }
        if ( ! empty($this->context->nodeInspector()->nodeList($node)) || '' !== trim($this->context->text->textContent($node)) || ! empty($this->context->emissionSession->vectorEvidence()->nodeImagePaints($node)) || ! empty($this->context->emissionSession->vectorEvidence()->explicitNodeAssetReferences($node)) ) {
            return null;
        }
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : 0.0;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : 0.0;
        if ( $width <= 0.0 || $height <= 0.0 ) {
            return null;
        }

        $category = $this->emptyVisibleContainerCategory($node, $type, $width, $height, $parentNode);

        return array(
            'node_id' => (string) ($node['id'] ?? ''),
            'name' => (string) ($node['name'] ?? ''),
            'type' => $type,
            'class' => $this->context->geometry->nodeDiagnosticClass($node),
            'width' => $this->reportNumericValue($width),
            'height' => $this->reportNumericValue($height),
            'category' => $category,
            'blocks_parity' => ! $this->isNonBlockingEmptyVisibleContainerCategory($category),
        );
    }

    /**
     * @param array<string, mixed> $node
     */
    private function emptyVisibleContainerCategory(array $node, string $type, float $width, float $height, ?array $parentNode = null): string
    {
        $name = trim((string) ($node['name'] ?? ''));
        if ( $height <= 1.0 && preg_match('/^[\x{2013}\x{2014}-]+$/u', $name) ) {
            return 'decorative_zero_height_separator';
        }

        if ( $height <= 80.0 && 1 === preg_match('/\b(spacer|gap)\b/i', $name) ) {
            return 'layout_spacer';
        }

        if ( $height <= 12.0 && $width >= 600.0 ) {
            return 'layout_spacer';
        }

        if ( $this->isFormControlChrome($node, $parentNode, $width, $height) ) {
            return 'form_control_chrome';
        }

        if ( 'INSTANCE' === $type ) {
            return 'missing_instance_descendants';
        }

        return 'empty_visible_container';
    }

    private function isNonBlockingEmptyVisibleContainerCategory(string $category): bool
    {
        return in_array($category, array('decorative_zero_height_separator', 'form_control_chrome', 'layout_spacer'), true);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function isFormControlChrome(array $node, ?array $parentNode, float $width, float $height): bool
    {
        if ( null === $parentNode || $width < 10.0 || $height < 10.0 || $width > 40.0 || $height > 40.0 || abs($width - $height) > 2.0 ) {
            return false;
        }

        if ( empty($this->context->emissionSession->styleDeclarationBuilder()->strokeStyles($node)) ) {
            return false;
        }

        $layout = is_array($parentNode['layout'] ?? null) ? $parentNode['layout'] : array();
        if ( ! in_array((string) ($layout['flex_direction'] ?? ''), array('row', 'row-reverse'), true) && 'HORIZONTAL' !== ($layout['mode'] ?? null) ) {
            return false;
        }

        $nodeId = (string) ($node['id'] ?? '');
        foreach ( $this->context->nodeInspector()->nodeList($parentNode) as $sibling ) {
            if ( ! is_array($sibling) || $nodeId === (string) ($sibling['id'] ?? '') ) {
                continue;
            }

            if ( '' !== trim($this->context->nodeInspector()->subtreePlainText($sibling)) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>|null
     */
    private function imageHeavyLandmarkCandidate(array $node): ?array
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        $role = str_contains($name, 'header') ? 'header' : (str_contains($name, 'footer') ? 'footer' : null);
        if ( null === $role ) {
            return null;
        }

        $summary = $this->subtreeVisualSummary($node);
        if ( $summary['image_nodes'] < 3 || $summary['image_nodes'] < max(1, $summary['text_nodes'] * 2) ) {
            return null;
        }

        return array(
            'node_id' => (string) ($node['id'] ?? ''),
            'name' => (string) ($node['name'] ?? ''),
            'role' => $role,
            'image_nodes' => $summary['image_nodes'],
            'text_nodes' => $summary['text_nodes'],
            'total_nodes' => $summary['total_nodes'],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array{image_nodes: int, text_nodes: int, total_nodes: int}
     */
    private function subtreeVisualSummary(array $node): array
    {
        $type = strtoupper((string) ($node['type'] ?? ''));
        $summary = array(
            'image_nodes' => null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node) || ! empty($this->context->emissionSession->vectorEvidence()->nodeImagePaints($node)) ? 1 : 0,
            'text_nodes' => 'TEXT' === $type ? 1 : 0,
            'total_nodes' => 1,
        );

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }
            $childSummary = $this->subtreeVisualSummary($child);
            $summary['image_nodes'] += $childSummary['image_nodes'];
            $summary['text_nodes'] += $childSummary['text_nodes'];
            $summary['total_nodes'] += $childSummary['total_nodes'];
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     * @return array<string, mixed>
     */
    private function decorativeUnderlayDiagnostic(array $node, array $parentNode): array
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $parentBox = is_array($parentNode['box'] ?? null) ? $parentNode['box'] : array();

        return array(
            'node_id'       => (string) ($node['id'] ?? ''),
            'name'          => (string) ($node['name'] ?? ''),
            'parent_id'     => (string) ($parentNode['id'] ?? ''),
            'parent_name'   => (string) ($parentNode['name'] ?? ''),
            'width'         => $this->reportNumericValue($box['width'] ?? null),
            'height'        => $this->reportNumericValue($box['height'] ?? null),
            'parent_width'  => $this->reportNumericValue($parentBox['width'] ?? null),
            'parent_height' => $this->reportNumericValue($parentBox['height'] ?? null),
        );
    }

    public function reportNumericValue(mixed $value): mixed
    {
        if ( ! StaticHtmlCssRuleSet::isFiniteNumeric($value) ) {
            return null;
        }

        $number = (float) $value;

        return floor($number) === $number ? (int) $number : $number;
    }

    /**
     * @param array<int, array<string, mixed>> $diagnostics
     * @return array<string, int>
     */
    public function diagnosticCodeCounts(array $diagnostics): array
    {
        $counts = array();
        foreach ( $diagnostics as $diagnostic ) {
            $code = is_array($diagnostic) ? (string) ($diagnostic['code'] ?? '') : '';
            if ( '' === $code ) {
                continue;
            }
            $counts[$code] = ($counts[$code] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     * @param array<string, mixed> $sourceBox
     * @param array<string, mixed> $figmaBox
     * @param array<string, mixed> $layout
     * @param array{reason_code: string, declarations: array<int, string>}|null $canvasWidthDecision
     * @param array{reason_code: string, declarations: array<int, string>, evidence?: array<string, mixed>} $fullBleedBreakoutDecision
     * @param array<int, string> $styles
     */
    public function recordGeometryDecisionDiagnostics(array $node, string $type, ?array $parentNode, array $sourceBox, array $figmaBox, array $layout, CanvasShellDecision $canvasShell, ?array $canvasWidthDecision, array $fullBleedBreakoutDecision, PositioningStyleDecision $positioningStyleDecision, array $styles, ?string $transform): void
    {
        $sourceRect = $this->sourceGeometryDiagnostic($sourceBox);
        $effectiveGeometry = $this->effectiveCssGeometryDiagnostic($styles);
        $baseEvidence = array(
            'source_frame' => array_filter(array(
                'page_path' => $this->context->pageState->path,
                'node_id' => isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '',
                'parent_id' => null === $parentNode ? '' : (string) ($parentNode['id'] ?? ''),
            ), static fn (mixed $value): bool => null !== $value && '' !== $value),
            'source_geometry' => $sourceRect,
            'effective_css_geometry' => $effectiveGeometry,
        );

        $canvasReason = (string) ($canvasWidthDecision['reason_code'] ?? '');
        $fullBleedReason = (string) ($fullBleedBreakoutDecision['reason_code'] ?? '');
        if ( '' !== $canvasReason || '' !== $fullBleedReason || $canvasShell->fullBleedCanvasChild || $canvasShell->responsiveCenteredFlowShell || $canvasShell->fluidStretchCanvasChild ) {
            $this->recordDecisionTrace(
                'effective_geometry',
                '' !== $fullBleedReason ? $fullBleedReason : ('' !== $canvasReason ? $canvasReason : 'canvas_shell_role'),
                $node,
                'resolve_canvas_geometry',
                $parentNode,
                array_merge($baseEvidence, array(
                    'canvas_shell' => array(
                        'frame_width_role' => $canvasShell->frameWidthRole,
                        'canvas_child_role' => $canvasShell->canvasChildRole,
                        'parent_renders_fluid_canvas' => $canvasShell->parentRendersFluidCanvas,
                        'parent_uses_fluid_canvas_coordinates' => $canvasShell->parentUsesFluidCanvasCoordinates,
                        'full_bleed_canvas_child' => $canvasShell->fullBleedCanvasChild,
                        'centered_within_parent_fluid_canvas' => $canvasShell->centeredWithinParentFluidCanvas,
                        'responsive_centered_flow_shell' => $canvasShell->responsiveCenteredFlowShell,
                        'fluid_stretch_canvas_child' => $canvasShell->fluidStretchCanvasChild,
                        'responsive_centered_flow_width' => $canvasShell->responsiveCenteredFlowWidth,
                        'full_bleed_canvas_child_reflected' => $canvasShell->fullBleedCanvasChildReflected,
                    ),
                    'canvas_width_reason_code' => $canvasReason,
                    'canvas_width_declarations' => $canvasWidthDecision['declarations'] ?? array(),
                    'full_bleed_reason_code' => $fullBleedReason,
                    'full_bleed_declarations' => $fullBleedBreakoutDecision['declarations'],
                    'full_bleed_evidence' => is_array($fullBleedBreakoutDecision['evidence'] ?? null) ? $fullBleedBreakoutDecision['evidence'] : array(),
                ))
            );
        }

        if ( null !== $positioningStyleDecision->absolutePositioningDecision ) {
            $absoluteDecision = $positioningStyleDecision->absolutePositioningDecision;
            $this->recordDecisionTrace(
                'positioning_context',
                $absoluteDecision->reasonCode,
                $node,
                'resolve_absolute_positioning',
                $parentNode,
                array_merge($baseEvidence, array(
                    'positioning_declarations' => $absoluteDecision->declarations,
                    'suppressed_full_bleed_horizontal_offsets' => $absoluteDecision->suppressedFullBleedHorizontalOffsets,
                    'centered_within_parent_fluid_canvas' => $canvasShell->centeredWithinParentFluidCanvas,
                    'full_bleed_canvas_child' => $canvasShell->fullBleedCanvasChild,
                ))
            );
        }

        $syntheticCluster = is_array($node['_figma_synthetic_local_cluster'] ?? null) ? $node['_figma_synthetic_local_cluster'] : array();
        if ( ! empty($syntheticCluster) ) {
            $this->recordDecisionTrace(
                'local_coordinate_grouping',
                (string) ($syntheticCluster['reason_code'] ?? 'local_border_shell_cluster'),
                $node,
                'emit_synthetic_local_cluster',
                $parentNode,
                array_merge($baseEvidence, array(
                    'shell_id' => $syntheticCluster['shell_id'] ?? null,
                    'member_ids' => is_array($syntheticCluster['member_ids'] ?? null) ? $syntheticCluster['member_ids'] : array(),
                ))
            );
        }

        $stackingContextPlan = $this->context->layoutIntentClassifier()->stackingContextPlan($node, $parentNode);
        if ( true === ($stackingContextPlan['manages_local_stacking'] ?? false) || true === ($stackingContextPlan['needs_isolation'] ?? false) || null !== ($stackingContextPlan['z_index'] ?? null) || null !== $positioningStyleDecision->zIndexReasonCode ) {
            $this->recordDecisionTrace(
                'stacking_context',
                $positioningStyleDecision->zIndexReasonCode ?? (string) ($stackingContextPlan['z_index_reason'] ?? 'stacking_context_policy'),
                $node,
                'resolve_stacking_context',
                $parentNode,
                array_merge($baseEvidence, array(
                    'manages_local_stacking' => true === ($stackingContextPlan['manages_local_stacking'] ?? false),
                    'needs_isolation' => true === ($stackingContextPlan['needs_isolation'] ?? false),
                    'local_reasons' => is_array($stackingContextPlan['local_reasons'] ?? null) ? $stackingContextPlan['local_reasons'] : array(),
                    'sibling_role' => $stackingContextPlan['sibling_role'] ?? null,
                    'overlaps_sibling' => true === ($stackingContextPlan['overlaps_sibling'] ?? false),
                    'z_index' => $stackingContextPlan['z_index'] ?? null,
                    'z_index_reason' => $positioningStyleDecision->zIndexReasonCode ?? ($stackingContextPlan['z_index_reason'] ?? null),
                    'will_position_absolute' => $positioningStyleDecision->willPositionAbsolute,
                ))
            );
        }

        if ( null !== $transform ) {
            $matrix = $this->context->visualGeometryResolver()->cssTransformMatrixValues(is_array($figmaBox['relative_transform'] ?? null) ? $figmaBox['relative_transform'] : null);
            $viewport = null;
            if ( null !== $matrix && isset($sourceBox['width'], $sourceBox['height']) && is_numeric($sourceBox['width']) && is_numeric($sourceBox['height']) ) {
                $viewport = $this->reportRect($this->context->visualGeometryResolver()->transformedRect((float) $sourceBox['width'], (float) $sourceBox['height'], $matrix));
            }
            $this->recordDecisionTrace(
                'transform_viewport',
                'css_transform_matrix',
                $node,
                'resolve_transform_viewport',
                $parentNode,
                array_merge($baseEvidence, array(
                    'transform' => $transform,
                    'matrix' => null === $matrix ? array() : array_map(fn (float $value): mixed => $this->reportNumericValue($value), $matrix),
                    'transformed_rect' => $viewport,
                ))
            );
        }
    }

    /**
     * @param array<string, mixed> $box
     * @return array<string, mixed>
     */
    private function sourceGeometryDiagnostic(array $box): array
    {
        $rect = array();
        foreach ( array('x', 'y', 'width', 'height') as $key ) {
            if ( isset($box[$key]) && is_numeric($box[$key]) ) {
                $rect[$key] = $this->reportNumericValue((float) $box[$key]);
            }
        }

        return $rect;
    }

    /**
     * @param array<int, string> $styles
     * @return array<string, mixed>
     */
    private function effectiveCssGeometryDiagnostic(array $styles): array
    {
        $geometry = array();
        foreach ( array('position', 'left', 'right', 'top', 'width', 'max-width', 'height', 'min-height', 'margin-left', 'margin-right', 'z-index') as $property ) {
            $value = $this->context->layout->styleDeclarationValue($styles, $property);
            if ( null !== $value ) {
                $geometry[$property] = $value;
            }
        }

        return $geometry;
    }

    /**
     * @param array{x: float, y: float, width: float, height: float} $rect
     * @return array<string, mixed>
     */
    private function reportRect(array $rect): array
    {
        return array(
            'x' => $this->reportNumericValue($rect['x']),
            'y' => $this->reportNumericValue($rect['y']),
            'width' => $this->reportNumericValue($rect['width']),
            'height' => $this->reportNumericValue($rect['height']),
        );
    }

    /**
     * @return array<int, array{token: string, declaration: string}>
     */
    private function invalidCssNumericTokenDiagnostics(string $css): array
    {
        $diagnostics = array();
        $css = $this->cssWithoutQuotedStringsAndUrls($css);
        if ( preg_match_all('/(?<declaration>[\w-]+:[^;{}]*(?<token>NaN|Infinity|INF)[^;{}]*)/i', $css, $matches, PREG_SET_ORDER) ) {
            foreach ( $matches as $match ) {
                $diagnostics[] = array(
                    'token' => trim((string) $match['token']),
                    'declaration' => trim((string) $match['declaration']),
                );
            }
        }
        if ( preg_match_all('/(?<declaration>gap:\s*-[0-9.]+px(?:\s+-?[0-9.]+px)?)/i', $css, $matches, PREG_SET_ORDER) ) {
            foreach ( $matches as $match ) {
                $diagnostics[] = array(
                    'token' => 'gap:-',
                    'declaration' => trim((string) $match['declaration']),
                );
            }
        }

        return $diagnostics;
    }

    private function cssWithoutQuotedStringsAndUrls(string $css): string
    {
        $css = preg_replace('/url\((?:[^()"\']+|"(?:\\.|[^"])*"|\'(?:\\.|[^\'])*\')*\)/i', 'url()', $css);
        $css = preg_replace('/"(?:\\.|[^"])*"|\'(?:\\.|[^\'])*\'/s', '""', (string) $css);

        return (string) $css;
    }
}
