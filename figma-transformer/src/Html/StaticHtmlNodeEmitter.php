<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Emits the node tree as HTML elements and handles child composition.
 *
 * @internal
 */
final class StaticHtmlNodeEmitter
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<int, string> $cssRules
     * @param array<int, array<string, mixed>> $diagnostics
     * @param array<int, array<string, mixed>> $nodeStyleDiagnostics
     */
    public function emitPageBody(array $nodes, array &$cssRules, array &$diagnostics, array &$nodeStyleDiagnostics): string
    {
        $body = '';
        foreach ( $nodes as $node ) {
            if ( is_array($node) ) {
                $body .= $this->emitNode($node, $cssRules, $diagnostics, $nodeStyleDiagnostics, 0, null);
            }
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, string>                 $cssRules
     * @param array<int, array<string, mixed>>   $diagnostics
     */
    private function emitNode(array $node, array &$cssRules, array &$diagnostics, array &$nodeStyleDiagnostics, int $depth, ?array $parentNode, ?array $grandParentNode = null, bool $insideForm = false, bool $insideLink = false): string
    {
        if ( $this->context->stickyLayoutCoordinator()->isSuppressedStickyGhost($node) ) {
            $this->context->coverage->recordDecisionTrace('layout_suppression', 'sticky_ghost_suppressed', $node, 'skip_node', $parentNode, array('depth' => $depth));
            return '';
        }

        // Designer-hidden layers carry an explicit `visible: false` from Figma.
        // Skip emitting them and their entire subtree. Absent/null `visible`
        // means visible, so only an explicit false is honored. A hidden node
        // emitted as a top-level render root (depth 0, e.g. an explicitly
        // selected frame) still renders; hidden descendants never do.
        if ( $depth > 0 && false === ($node['visible'] ?? null) ) {
            $this->context->coverage->recordDecisionTrace('layout_suppression', 'hidden_descendant_suppressed', $node, 'skip_node', $parentNode, array('depth' => $depth));
            return '';
        }

        if ( $depth > 0 && $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            $this->context->coverage->recordDecisionTrace('layout_suppression', 'mask_source_suppressed', $node, 'skip_node', $parentNode, array('depth' => $depth));
            return '';
        }

        if ( $depth > 0 && $this->context->assets->isNonRenderingVectorLayer($node) ) {
            $this->context->coverage->recordDecisionTrace('vector_scaffold', 'non_rendering_vector_layer_suppressed', $node, 'skip_node', $parentNode, array('depth' => $depth));
            return '';
        }

        if ( $depth > 0 && $this->isInvisibleZeroAreaScaffold($node) ) {
            $scaffoldId = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
            if ( '' !== $scaffoldId ) {
                $this->context->suppressedVisualNodeIds[$scaffoldId] = 'invisible-zero-area-scaffold';
            }
            $this->context->coverage->recordDecisionTrace('layout_suppression', 'invisible_zero_area_scaffold_suppressed', $node, 'skip_node', $parentNode, array('depth' => $depth));
            return '';
        }

        $id = $this->context->valueFormatter()->sanitizeAttribute((string) ($node['id'] ?? ''));
        $name = (string) ($node['name'] ?? '');
        $attributeName = $this->context->valueFormatter()->sanitizeAttribute($name);
        $plan = $this->context->layout->nodeRenderPlan($node, $parentNode, $grandParentNode);
        $type = $plan->type;
        if ( 'TEXT' === $type ) {
            $text = $this->context->text->textGlyphSvg($node);
            if ( null === $text ) {
                // Multi-paragraph text splits into per-paragraph boxes so
                // `paragraphSpacing` lands as a margin; otherwise render the node
                // as a single element.
                $text = $this->context->text->multiParagraphTextContent($node) ?? $this->context->text->packedNavigationTextContent($node, $parentNode) ?? $this->context->text->textContent($node, $parentNode);
            }
        } else {
            $text = $this->context->text->textContent($node, $parentNode);
        }
        $tag = $this->context->semantics->semanticTag($node, $type, $name, $depth, $parentNode, $grandParentNode);
        $sourceTextList = 'TEXT' === $type ? $this->context->text->sourceTextListMarkup($node) : null;
        if ( null !== $sourceTextList ) {
            $tag = $sourceTextList['tag'];
            $text = $sourceTextList['content'];
        }
        if ( $insideForm && 'form' === $tag ) {
            $tag = 'div';
        }
        $className = 'figma-node-' . $this->context->valueFormatter()->slug($id . '-' . $name);
        if ( '' !== $id ) {
            $this->context->emittedNodeMetadata[$id] = array(
                'class'     => $className,
                'tag'       => $tag,
                'page_path' => $this->context->pageState->path,
            );
        }
        $children = $plan->children;
        $imageElement = $this->context->assets->imageElementMetadata($node, $type, $children);
        if ( null !== $imageElement ) {
            $tag = 'img';
        }
        $content = $text;
        $nodeIntroducesLink = $this->context->links->nodeIntroducesLinkContext($node, $parentNode, $insideLink);
        $inputAccessoryControl = 'div' === $tag && $this->context->staticHtmlSemanticClassifier()->isInputLike($node) && $this->context->staticHtmlSemanticClassifier()->hasFormControlAccessoryChildren($node);
        $textareaAccessoryControl = 'div' === $tag && $this->context->staticHtmlSemanticClassifier()->isTextareaLike($node) && $this->context->staticHtmlSemanticClassifier()->hasFormControlAccessoryChildren($node);
        $formControlAccessoryControl = $inputAccessoryControl || $textareaAccessoryControl;
        $assetComposition = $this->context->assets->nodeAssetComposition($node, $type, $parentNode);
        $vectorSvg = $assetComposition['vector_svg'];
        $hasVectorAssetFallback = $assetComposition['has_vector_asset_fallback'];
        $buttonLayerComposition = 'button' === $tag ? $this->buttonLayerComposition($node, $children) : array('styles' => array(), 'suppressed_child_ids' => array(), 'child_rules' => array());

        if ( ! in_array($tag, array('input', 'textarea'), true) && ! ( 'BOOLEAN_OPERATION' === $type && null !== $vectorSvg ) && ! $this->context->assets->vectorSvgComposesChildren($vectorSvg) ) {
            $insertedAccessoryInput = false;
            $childCompositionMaps = $this->context->emissionSession->childLayerCompositionResolver()->resolveChildMaps($children, $diagnostics);
            if ( ! empty($buttonLayerComposition['suppressed_child_ids']) ) {
                $childCompositionMaps['suppressed_child_ids'] = array_merge($childCompositionMaps['suppressed_child_ids'], $buttonLayerComposition['suppressed_child_ids']);
            }
            $suppressRootOffCanvasChildren = 0 === $depth && $this->context->visualGeometryResolver()->hasOffCanvasChildCluster($children, $node);
            $localClusters = $this->context->localBorderShellClusterResolver()->resolve($node, $children);
            $localClusterByFirstChildId = $localClusters['by_first_child_id'];
            $localClusterMemberIds = $localClusters['member_ids'];
            foreach ( $children as $child ) {
                if ( is_array($child) ) {
                    if ( $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($child) ) {
                        $this->context->coverage->recordDecisionTrace('layout_suppression', 'mask_source_suppressed', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    $childId = isset($child['id']) && is_scalar($child['id']) ? (string) $child['id'] : '';
                    if ( '' !== $childId && isset($childCompositionMaps['suppressed_child_ids'][$childId]) ) {
                        $reason = $childCompositionMaps['suppressed_child_ids'][$childId];
                        $this->context->suppressedVisualNodeIds[$childId] = $reason;
                        $this->context->coverage->recordDecisionTrace('layout_suppression', $reason, $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    if ( '' !== $childId && isset($localClusterByFirstChildId[$childId]) ) {
                        $content .= $this->emitNode($localClusterByFirstChildId[$childId], $cssRules, $diagnostics, $nodeStyleDiagnostics, $depth + 1, $node, $parentNode, $insideForm || 'form' === $tag, $insideLink || $nodeIntroducesLink);
                        continue;
                    }
                    if ( '' !== $childId && isset($localClusterMemberIds[$childId]) ) {
                        continue;
                    }
                    $child = $this->context->emissionSession->childLayerCompositionResolver()->applyToChild($child, $childId, $childCompositionMaps);
                    if ( $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($child, $node) ) {
                        $this->context->coverage->recordDecisionTrace('layout_suppression', 'fully_clipped_decorative_child_suppressed', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    if ( $suppressRootOffCanvasChildren && $this->context->visualGeometryResolver()->isFullyOffCanvasChild($child, $node) ) {
                        if ( '' !== $childId ) {
                            $this->context->suppressedVisualNodeIds[$childId] = 'root_off_canvas_child_suppressed';
                        }
                        $this->context->coverage->recordDecisionTrace('layout_suppression', 'root_off_canvas_child_suppressed', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    if ( 'form' === $tag && $this->context->staticHtmlSemanticClassifier()->isSpatialFormControlLabel($child, $node) ) {
                        $this->context->coverage->recordDecisionTrace('source_loss_accounting', 'spatial_label_converted_to_form_control', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    if ( $formControlAccessoryControl && $this->context->staticHtmlSemanticClassifier()->isFormControlPlaceholderChild($child) ) {
                        $this->context->coverage->recordDecisionTrace('source_loss_accounting', 'placeholder_child_converted_to_form_control', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        if ( ! $insertedAccessoryInput ) {
                            $content .= $this->context->semantics->syntheticFormControlMarkup($node, $className, $textareaAccessoryControl ? 'textarea' : 'input', $parentNode);
                            $cssRules[] = $this->context->semantics->syntheticFormControlResetCss($className, $textareaAccessoryControl ? 'textarea' : 'input');
                            $insertedAccessoryInput = true;
                        }
                        continue;
                    }
                    if ( $formControlAccessoryControl && ( $this->context->staticHtmlSemanticClassifier()->isInputLike($child, $node) || $this->context->staticHtmlSemanticClassifier()->isTextareaLike($child, $node) ) ) {
                        $this->context->coverage->recordDecisionTrace('source_loss_accounting', 'nested_form_control_chrome_converted_to_parent_control', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    if ( 'li' === $tag && $this->context->semantics->isListMarkerTextChild($child) ) {
                        $this->context->coverage->recordDecisionTrace('source_loss_accounting', 'list_marker_text_suppressed', $child, 'skip_child', $node, array('depth' => $depth + 1));
                        continue;
                    }
                    $content .= $this->emitNode($child, $cssRules, $diagnostics, $nodeStyleDiagnostics, $depth + 1, $node, $parentNode, $insideForm || 'form' === $tag, $insideLink || $nodeIntroducesLink);
                }
            }
            if ( isset($this->context->responsiveHeaders->responsiveHeaderVariantProjections[$id]) ) {
                $content .= '<div data-figma-responsive-variant="header">';
                foreach ( $this->context->responsiveHeaders->responsiveHeaderVariantProjections[$id]['children'] as $variantChild ) {
                    $content .= $this->emitNode($variantChild, $cssRules, $diagnostics, $nodeStyleDiagnostics, $depth + 1, $node, $parentNode, $insideForm || 'form' === $tag, $insideLink || $nodeIntroducesLink);
                }
                $content .= '</div>';
            }
            if ( $formControlAccessoryControl && ! $insertedAccessoryInput ) {
                $content .= $this->context->semantics->syntheticFormControlMarkup($node, $className, $textareaAccessoryControl ? 'textarea' : 'input', $parentNode);
                $cssRules[] = $this->context->semantics->syntheticFormControlResetCss($className, $textareaAccessoryControl ? 'textarea' : 'input');
            }
        }

        $vectorSvgMarkup = null;
        if ( null !== $vectorSvg ) {
            $vectorSvgMarkup = $this->context->assets->vectorSvgMarkup($vectorSvg, $node, $type, $parentNode);
            if ( '' !== trim($vectorSvgMarkup) ) {
                $content = $vectorSvgMarkup . $content;
            }
        }

        $hasRenderableVectorFallback = '' !== trim($content);
        if ( $this->context->assets->shouldSuppressNonRenderableUnsupportedVectorPlaceholder($node, $type, $vectorSvg, $hasVectorAssetFallback, $hasRenderableVectorFallback) ) {
            if ( '' !== $id ) {
                $this->context->suppressedVisualNodeIds[$id] = 'non_renderable_unsupported_vector_suppressed';
            }
            $this->context->coverage->recordDecisionTrace('vector_scaffold', 'non_renderable_unsupported_vector_suppressed', $node, 'skip_node', $parentNode, array('reason' => 'zero_area_without_vector_source'));

            return '';
        }
        if ( ChildLayerCompositionResolver::isUnsupportedVectorType($type) && null === $vectorSvg && ! $hasVectorAssetFallback && ! $hasRenderableVectorFallback ) {
            $diagnostics[] = array(
                'severity' => 'warning',
                'code'     => 'unsupported_vector_node_placeholder',
                'reason_code' => 'unsupported_vector_node_placeholder',
                'message'  => 'Unsupported vector-like Figma node emitted as a static placeholder.',
            ) + $this->context->emissionSession->vectorSvgRenderer()->vectorPlaceholderDiagnostic($node, $type, $parentNode);
            $this->context->coverage->recordDecisionTrace('vector_scaffold', 'unsupported_vector_node_placeholder', $node, 'emit_placeholder', $parentNode, $this->context->emissionSession->vectorSvgRenderer()->vectorPlaceholderDiagnostic($node, $type, $parentNode));

            $content = '';
        }

        $semanticListMarker = $this->context->semantics->semanticListMarkerMarkup($node, $tag, $parentNode, $grandParentNode);
        if ( '' !== $semanticListMarker ) {
            $content = $semanticListMarker . $content;
        }

        $rendersInlineVectorSvg = null !== $vectorSvgMarkup && '' !== trim($vectorSvgMarkup);
        $styles = $this->context->layout->styleDeclarations($node, $type, $parentNode, $grandParentNode, $rendersInlineVectorSvg, $plan);
        if ( ! empty($buttonLayerComposition['styles']) ) {
            array_push($styles, ...$buttonLayerComposition['styles']);
        }
        $styles = $this->context->stickyLayoutCoordinator()->stickyAwareStyleDeclarations($node, $styles);
        if ( 'p' === $tag && $this->context->text->hasBodyTextNameIntent(strtolower($name)) && ! $this->context->emissionSession->textStyleDeclarationResolver()->hasExplicitUppercaseTextCase($node) ) {
            $styles = array_values(array_filter($styles, static fn (string $style): bool => 'text-transform:uppercase' !== $style));
        }
        if ( ! empty($styles) ) {
            $cssRules[] = '.' . $className . '{' . implode(';', $styles) . '}';
            foreach ( $buttonLayerComposition['child_rules'] as $childRule ) {
                $cssRules[] = '.' . $className . $childRule;
            }
            foreach ( $this->context->staticHtmlCssRuleSet()->negativeAutoLayoutSpacingRules($className, $node) as $rule ) {
                $cssRules[] = $rule;
            }
            $this->context->staticHtmlCssRuleSet()->rememberNodeReadableName($className, $name, $type);
        }
        if ( $this->context->text->isSemanticListItemBodyText($node, $parentNode, $grandParentNode) && $this->context->emissionSession->textStyleDeclarationResolver()->containsLowercase($this->context->text->rawDecodedText($node)) && ! $this->context->emissionSession->textStyleDeclarationResolver()->hasExplicitUppercaseTextCase($node) ) {
            $parentClassName = 'figma-node-' . $this->context->valueFormatter()->slug((string) ($parentNode['id'] ?? '') . '-' . (string) ($parentNode['name'] ?? 'Node'));
            $cssRules[] = '.' . $parentClassName . '>.' . $className . '{text-transform:none}';
        } elseif ( 'p' === $tag && $this->context->text->hasBodyTextNameIntent(strtolower($name)) && ! $this->context->emissionSession->textStyleDeclarationResolver()->hasExplicitUppercaseTextCase($node) ) {
            $cssRules[] = 'ol .' . $className . ',ul .' . $className . '{text-transform:none}';
        }
        if ( in_array($tag, array('ol', 'ul'), true) && $this->context->semantics->listShouldRenderMarkers($node, null !== $sourceTextList) && ! $this->context->layoutIntentClassifier()->isChromeListContext($node, $parentNode, $grandParentNode) ) {
            if ( $this->context->semantics->semanticListHasExplicitMarkers($node) ) {
                $cssRules[] = '.' . $className . '{list-style:none;padding-left:0}';
                if ( $this->context->semantics->semanticListHasVerticallyHuggedItems($node) ) {
                    $cssRules[] = '.' . $className . '{height:auto}';
                }
            } else {
                $cssRules[] = '.' . $className . '{list-style:' . ( 'ol' === $tag ? 'decimal' : 'disc' ) . ';padding-left:1.5em}';
            }
        }
        if ( '' !== $semanticListMarker ) {
            $cssRules[] = '.figma-semantic-list-item{display:flex;flex-direction:row;flex-wrap:nowrap!important;height:auto!important;min-width:0}';
        }
        $nodeStyleDiagnostics[] = $this->context->fonts->nodeStyleDiagnostic($node, $type, $className, $tag, $styles, $parentNode, $rendersInlineVectorSvg);

        if ( 'TEXT' === $type ) {
            $paragraphSpacingDiagnostic = $this->context->text->paragraphSpacingDiagnostic($node);
            if ( null !== $paragraphSpacingDiagnostic ) {
                $diagnostics[] = $paragraphSpacingDiagnostic;
            }
        }

        $layoutIntent = $plan->layoutIntent;
        $elementClassName = null === $imageElement ? $className : $className . ' figma-image-asset';
        if ( '' !== $semanticListMarker ) {
            $elementClassName .= ' figma-semantic-list-item';
        }
        $attributes = sprintf(' class="%1$s" data-figma-node-id="%2$s" data-figma-node-name="%3$s"', $elementClassName, $id, $attributeName);
        $attributes .= ' data-source-node-type="' . $this->context->valueFormatter()->sanitizeAttribute($type) . '"';
        $sourceVisualBox = is_array($node['box'] ?? null) ? $node['box'] : array();
        foreach ( array('width', 'height') as $dimension ) {
            if ( ! isset($sourceVisualBox[$dimension]) && isset($node[$dimension]) && is_numeric($node[$dimension]) ) {
                $sourceVisualBox[$dimension] = $node[$dimension];
            }
        }
        if ( isset($sourceVisualBox['width'], $sourceVisualBox['height']) && is_numeric($sourceVisualBox['width']) && is_numeric($sourceVisualBox['height']) ) {
            $attributes .= ' data-source-visual-width="' . $this->context->valueFormatter()->sanitizeAttribute((string) $sourceVisualBox['width']) . '"';
            $attributes .= ' data-source-visual-height="' . $this->context->valueFormatter()->sanitizeAttribute((string) $sourceVisualBox['height']) . '"';
        }
        $semanticRole = $this->context->semantics->semanticRoleMetadata($node, $tag, $type, $name);
        if ( null !== $semanticRole ) {
            $attributes .= ' data-figma-semantic-role="' . $this->context->valueFormatter()->sanitizeAttribute($semanticRole) . '"';
        }
        if ( is_array($layoutIntent) && ($this->context->layout->layoutIntentShouldEmitClass($layoutIntent) || ($this->context->layout->freeformContainerShouldUseFlow($node) && ! $this->context->layout->nodeWillPositionAbsolute($node, $parentNode))) ) {
            $attributes .= $this->context->layout->layoutIntentAttributes($layoutIntent);
        }
        $anchorId = $this->context->links->headingAnchorId($node, $tag);
        if ( null !== $anchorId ) {
            $attributes .= ' id="' . $this->context->valueFormatter()->sanitizeAttribute($anchorId) . '"';
        }
        if ( null !== $imageElement ) {
            $attributes .= $this->context->assets->imageElementAttributes($imageElement);
        }
        $semanticHintAttributes = $this->context->semantics->semanticHintAttributes($node, $tag, $parentNode, $grandParentNode);
        if ( '' !== $semanticHintAttributes ) {
            $attributes .= $semanticHintAttributes;
        }
        if ( in_array($tag, array('input', 'textarea'), true) ) {
            $attributes .= $this->context->semantics->formControlAttributes($node, $tag, $parentNode);
        } elseif ( 'ol' === $tag && null !== $sourceTextList && isset($sourceTextList['start']) ) {
            $attributes .= ' start="' . $this->context->valueFormatter()->sanitizeAttribute((string) $sourceTextList['start']) . '"';
        } elseif ( 'button' === $tag ) {
            $attributes .= $this->context->semantics->buttonControlAttributes($node, $insideForm);
        } elseif ( 'form' === $tag ) {
            $attributes .= $this->context->semantics->formAttributes($node);
        }
        if ( 'RECTANGLE' === $type && '' === $content && null === $imageElement ) {
            $attributes .= ' aria-hidden="true"';
        }
        $semanticArea = $this->context->semantics->semanticArea($tag, $node, $parentNode);
        if ( '' !== $semanticArea ) {
            $attributes .= ' data-template-area="' . $this->context->valueFormatter()->sanitizeAttribute($semanticArea) . '"';
        }
        if ( 0 === $depth && '' !== $this->context->pageState->templateType ) {
            $attributes .= ' data-template-type="' . $this->context->valueFormatter()->sanitizeAttribute($this->context->pageState->templateType) . '"';
        }
        if ( ChildLayerCompositionResolver::isUnsupportedVectorType($type) && null === $vectorSvg && ! $hasVectorAssetFallback && ! $hasRenderableVectorFallback ) {
            $attributes .= ' data-figma-unsupported-vector="true" aria-hidden="true"';
        } elseif ( $hasVectorAssetFallback ) {
            $attributes .= ' role="img" aria-label="' . $this->context->valueFormatter()->sanitizeAttribute('' !== $name ? $name : $type) . '"';
        }

        if ( 'img' === $tag ) {
            $element = sprintf("<img%1\$s>\n", $attributes);
        } elseif ( 'input' === $tag ) {
            $element = sprintf("<input%1\$s>\n", $attributes);
        } else {
            $element = sprintf("<%1\$s%2\$s>%3\$s</%1\$s>\n", $tag, $attributes, $content);
        }

        return $this->context->links->wrapComposedElementWithLink($node, $element, $diagnostics, $parentNode, $insideLink);
    }

    /**
     * @param array<string, mixed> $button
     * @param array<int, mixed> $children
     * @return array{styles: array<int, string>, suppressed_child_ids: array<string, string>, child_rules: array<int, string>}
     */
    private function buttonLayerComposition(array $button, array $children): array
    {
        $flowComposition = $this->inferredButtonFlowComposition($button, $children);
        $backgroundChild = $this->buttonBackgroundLayerChild($button, $children);
        if ( null === $backgroundChild ) {
            return $flowComposition;
        }

        $childId = isset($backgroundChild['id']) && is_scalar($backgroundChild['id']) ? (string) $backgroundChild['id'] : '';
        if ( '' === $childId ) {
            return $flowComposition;
        }

        $styles = $this->buttonBackgroundLayerStyles($backgroundChild);
        if ( empty($styles) ) {
            return $flowComposition;
        }

        return array(
            'styles' => array_merge($flowComposition['styles'], $styles),
            'suppressed_child_ids' => array($childId => 'button_background_layer_composed_into_control'),
            'child_rules' => $flowComposition['child_rules'],
        );
    }

    /**
     * @param array<string, mixed> $button
     * @param array<int, mixed> $children
     * @return array{styles: array<int, string>, suppressed_child_ids: array<string, string>, child_rules: array<int, string>}
     */
    private function inferredButtonFlowComposition(array $button, array $children): array
    {
        $layout = is_array($button['layout'] ?? null) ? $button['layout'] : array();
        if ( in_array((string) ($layout['display'] ?? ''), array('flex', 'inline-flex', 'grid', 'inline-grid'), true) ) {
            return array('styles' => array(), 'suppressed_child_ids' => array(), 'child_rules' => array());
        }

        $textChildren = array();
        $visualChildren = array();
        foreach ( $children as $child ) {
            if ( ! is_array($child) || false === ($child['visible'] ?? true) ) {
                continue;
            }
            if ( 'TEXT' === strtoupper((string) ($child['type'] ?? '')) && '' !== trim($this->context->nodeInspector()->subtreePlainText($child)) ) {
                $textChildren[] = $child;
                continue;
            }
            if ( '' === trim($this->context->nodeInspector()->subtreePlainText($child)) && ($this->context->nodeInspector()->subtreeHasRenderableVector($child) || null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($child)) ) {
                $visualChildren[] = $child;
            }
        }
        if ( 1 !== count($textChildren) || 1 !== count($visualChildren) ) {
            return array('styles' => array(), 'suppressed_child_ids' => array(), 'child_rules' => array());
        }
        $visualBox = is_array($visualChildren[0]['figma_box'] ?? null) ? $visualChildren[0]['figma_box'] : array();
        $sourceKind = $visualBox['component_clone_source_kind'] ?? $visualBox['_geometry_provenance'] ?? null;
        if ( true !== ($visualChildren[0]['_component_source_clone_geometry'] ?? false)
            || 'local' !== ($visualBox['coordinate_space'] ?? null)
            || in_array($sourceKind, array('transform', 'absolute_transform', 'override_transform'), true) ) {
            return array('styles' => array(), 'suppressed_child_ids' => array(), 'child_rules' => array());
        }

        $height = $this->context->nodeInspector()->boxValue($button, 'height');
        $visualWidth = $this->context->nodeInspector()->boxValue($visualChildren[0], 'width');
        $visualHeight = $this->context->nodeInspector()->boxValue($visualChildren[0], 'height');
        if ( null === $height || null === $visualWidth || null === $visualHeight || $height <= 0.0 || $visualWidth <= 0.0 || $visualHeight <= 0.0 ) {
            return array('styles' => array(), 'suppressed_child_ids' => array(), 'child_rules' => array());
        }

        $visualScale = min(1.0, ($height * 0.5) / max($visualWidth, $visualHeight));
        $flowVisualWidth = $visualWidth * $visualScale;
        $flowVisualHeight = $visualHeight * $visualScale;
        $textClass = 'figma-node-' . $this->context->valueFormatter()->slug((string) ($textChildren[0]['id'] ?? '') . '-' . (string) ($textChildren[0]['name'] ?? 'Node'));
        $visualClass = 'figma-node-' . $this->context->valueFormatter()->slug((string) ($visualChildren[0]['id'] ?? '') . '-' . (string) ($visualChildren[0]['name'] ?? 'Node'));

        return array(
            'styles' => array('display:flex', 'flex-direction:row', 'justify-content:center', 'align-items:center', 'padding:0 24px', 'gap:' . $this->context->valueFormatter()->number(min(16.0, $height * 0.2)) . 'px'),
            'suppressed_child_ids' => array(),
            'child_rules' => array(
                '>.' . $textClass . '{position:relative;left:auto;right:auto;top:auto;bottom:auto;width:auto;height:auto;z-index:auto;flex-shrink:0}',
                '>.' . $visualClass . '{position:relative;left:auto;right:auto;top:auto;bottom:auto;width:' . $this->context->valueFormatter()->number($flowVisualWidth) . 'px;height:' . $this->context->valueFormatter()->number($flowVisualHeight) . 'px;z-index:auto;flex-shrink:0}',
                '>.' . $visualClass . '>*{position:relative;left:auto;right:auto;top:auto;bottom:auto;width:100%;height:100%;z-index:auto}',
            ),
        );
    }

    /**
     * @param array<string, mixed> $button
     * @param array<int, mixed> $children
     * @return array<string, mixed>|null
     */
    private function buttonBackgroundLayerChild(array $button, array $children): ?array
    {
        $matches = array();
        foreach ( $children as $child ) {
            if ( ! is_array($child) || ! $this->isSimpleButtonBackgroundLayer($child, $button) ) {
                continue;
            }

            $matches[] = $child;
        }

        return 1 === count($matches) ? $matches[0] : null;
    }

    /**
     * @param array<string, mixed> $child
     * @param array<string, mixed> $button
     */
    private function isSimpleButtonBackgroundLayer(array $child, array $button): bool
    {
        if ( false === ($child['visible'] ?? true) || $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($child) || '' !== trim($this->context->nodeInspector()->subtreePlainText($child)) ) {
            return false;
        }
        if ( null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($child) || ! empty($this->context->emissionSession->vectorEvidence()->nodeImagePaints($child)) ) {
            return false;
        }

        $type = strtoupper((string) ($child['type'] ?? ''));
        if ( ! in_array($type, array('RECTANGLE', 'ROUNDED_RECTANGLE', 'VECTOR', 'BOOLEAN_OPERATION'), true) ) {
            return false;
        }
        if ( null === $this->context->emissionSession->vectorEvidence()->backgroundColor($child) && empty($this->context->emissionSession->styleDeclarationBuilder()->strokeStyles($child)) ) {
            return false;
        }
        if ( 'BOOLEAN_OPERATION' === $type && count(array_filter($this->context->nodeInspector()->nodeList($child), 'is_array')) > 1 ) {
            return false;
        }

        return $this->buttonBackgroundLayerCoversButton($child, $button);
    }

    /**
     * @param array<string, mixed> $child
     * @param array<string, mixed> $button
     */
    private function buttonBackgroundLayerCoversButton(array $child, array $button): bool
    {
        $buttonWidth = $this->context->nodeInspector()->boxValue($button, 'width');
        $buttonHeight = $this->context->nodeInspector()->boxValue($button, 'height');
        $childWidth = $this->context->nodeInspector()->boxValue($child, 'width');
        $childHeight = $this->context->nodeInspector()->boxValue($child, 'height');
        if ( null === $buttonWidth || null === $buttonHeight || null === $childWidth || null === $childHeight ) {
            return false;
        }
        if ( abs($buttonWidth - $childWidth) > 1.5 || abs($buttonHeight - $childHeight) > 1.5 ) {
            return false;
        }

        $buttonBox = is_array($button['box'] ?? null) ? $button['box'] : array();
        $childBox = is_array($child['box'] ?? null) ? $child['box'] : array();
        $x = $this->context->layoutIntentClassifier()->positionOffset($childBox, $buttonBox, 'x', $button);
        $y = $this->context->layoutIntentClassifier()->positionOffset($childBox, $buttonBox, 'y', $button);
        if ( null === $x && StaticHtmlCssRuleSet::isFiniteNumeric($child['x'] ?? null) ) {
            $x = (float) $child['x'];
        }
        if ( null === $y && StaticHtmlCssRuleSet::isFiniteNumeric($child['y'] ?? null) ) {
            $y = (float) $child['y'];
        }

        return abs((float) ($x ?? 0.0)) <= 1.5 && abs((float) ($y ?? 0.0)) <= 1.5;
    }

    /**
     * @param array<string, mixed> $child
     * @return array<int, string>
     */
    private function buttonBackgroundLayerStyles(array $child): array
    {
        $styles = array();
        $background = $this->context->emissionSession->vectorEvidence()->backgroundColor($child);
        if ( null !== $background ) {
            $styles[] = 'background:' . $background;
        }

        $box = is_array($child['figma_box'] ?? null) ? $child['figma_box'] : (is_array($child['box'] ?? null) ? $child['box'] : array());
        foreach ( $this->context->emissionSession->styleDeclarationBuilder()->radiusStyles($box) as $style ) {
            $styles[] = $style;
        }
        foreach ( $this->context->emissionSession->styleDeclarationBuilder()->strokeStyles($child) as $style ) {
            $styles[] = $style;
        }

        return $styles;
    }

    /**
     * Figma exports can include opacity-zero, zero-area helper frames inside image
     * crops/masks. They add DOM/CSS noise but cannot contribute visible pixels.
     *
     * @param array<string, mixed> $node
     */
    public function isInvisibleZeroAreaScaffold(array $node): bool
    {
        $type = strtoupper((string) ($node['type'] ?? ''));
        if ( in_array($type, array('TEXT', 'VECTOR', 'BOOLEAN_OPERATION', 'LINE', 'ELLIPSE', 'STAR', 'POLYGON', 'REGULAR_POLYGON'), true) ) {
            return false;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : null;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;
        if ( null === $width || null === $height || ($width > 0.5 && $height > 0.5) ) {
            return false;
        }

        $figmaBox = is_array($node['figma_box'] ?? null) ? $node['figma_box'] : array();
        $opacity = $figmaBox['opacity'] ?? $node['opacity'] ?? null;
        if ( ! is_numeric($opacity) || (float) $opacity > 0.001 ) {
            return false;
        }

        return '' === trim($this->context->nodeInspector()->subtreePlainText($node));
    }
}
