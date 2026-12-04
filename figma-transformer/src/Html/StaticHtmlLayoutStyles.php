<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Resolves node render plans and assembles layout and positioning declarations.
 *
 * @internal
 */
final class StaticHtmlLayoutStyles
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * Resolve layout and stacking facts once for both markup and CSS emission.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     * @param array<string, mixed>|null $grandParentNode
     */
    public function nodeRenderPlan(array $node, ?array $parentNode, ?array $grandParentNode): NodeRenderPlan
    {
        $layoutIntentClassifier = $this->context->layoutIntentClassifier();
        $layoutIntent = $layoutIntentClassifier->layoutIntent($node, $parentNode);
        $parentIsFreeform = null !== $parentNode && $layoutIntentClassifier->isFreeformContainer($parentNode);
        $parentFreeformUsesFlow = null !== $parentNode && $this->freeformContainerShouldUseFlow($parentNode);

        return new NodeRenderPlan(
            strtoupper((string) ($node['type'] ?? 'FRAME')),
            $this->childrenInEmissionOrder($node, $layoutIntentClassifier->layoutIntent($node)),
            $layoutIntent,
            $this->context->canvasShellResolver()->resolve($node, $parentNode, $grandParentNode),
            $layoutIntentClassifier->stackingContextPlan($node, $parentNode),
            $parentIsFreeform,
            $parentFreeformUsesFlow,
            null !== $parentNode && $layoutIntentClassifier->isDecorativeFlexUnderlay($node, $parentNode),
            null !== $parentNode && $layoutIntentClassifier->hasDecorativeFlexUnderlayChild($parentNode),
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    private function isHeadingSeparatorChild(array $node, array $parentNode): bool
    {
        $parentLayout = is_array($parentNode['layout'] ?? null) ? $parentNode['layout'] : array();
        if ( 'flex' !== ($parentLayout['display'] ?? null) || 'row' !== ($parentLayout['flex_direction'] ?? null) ) {
            return false;
        }

        if ( ! $this->subtreeIsDecorativeSeparator($node) ) {
            return false;
        }

        $textChildren = 0;
        $separatorChildren = 0;
        foreach ( $this->context->nodeInspector()->nodeList($parentNode) as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }
            if ( 'TEXT' === strtoupper((string) ($child['type'] ?? '')) && '' !== trim($this->context->text->textContent($child)) ) {
                ++$textChildren;
            } elseif ( $this->subtreeIsDecorativeSeparator($child) ) {
                ++$separatorChildren;
            }
        }

        return 1 === $textChildren && $separatorChildren >= 1;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    private function isFlexiblePaginationControl(array $node, array $parentNode): bool
    {
        if ( ! $this->context->nodeInspector()->isPaginationContainer($parentNode) ) {
            return false;
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( ! isset($layout['grow']) || ! is_numeric($layout['grow']) || (float) $layout['grow'] <= 0.0 ) {
            return false;
        }

        $text = strtolower(' ' . preg_replace('/\s+/', ' ', trim($this->context->nodeInspector()->subtreePlainText($node))) . ' ');
        return str_contains($text, ' previous ') || str_contains($text, ' next ');
    }

    /**
     * @param array<string, mixed> $node
     */
    public function freeformContainerShouldUseFlow(array $node): bool
    {
        $layoutIntent = $this->context->layoutIntentClassifier()->layoutIntent($node);
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( empty($layout['display'] ?? null) && null !== $this->freeformContainerFlowIntent($node) ) {
            return true;
        }
        if ( empty($layout['display'] ?? null) && $this->layoutIntentCanUseFlow($layoutIntent) && $this->isContentOnlyFlowScaffold($node) ) {
            return true;
        }

        if ( ! empty($this->context->semantics->listItemIds($node)) ) {
            return false;
        }

        if ( ! $this->context->layoutIntentClassifier()->isFreeformContainer($node) ) {
            return false;
        }

        $children = array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array'));
        if ( count($children) < 2 ) {
            return false;
        }

        $contentChildren = array();
        $originY = null;
        foreach ( $children as $child ) {
            if ( $this->subtreeIsDecorativeSeparator($child) || $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($child, $node) ) {
                continue;
            }
            if ( ! $this->context->nodeInspector()->subtreeHasText($child) ) {
                continue;
            }
            $layout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($layout['positioning'] ?? null) ) {
                return false;
            }
            $box = is_array($child['box'] ?? null) ? $child['box'] : array();
            if ( ! isset($box['y']) || ! is_numeric($box['y']) ) {
                return false;
            }
            $y = (float) $box['y'];
            if ( null === $originY ) {
                $originY = $y;
            } elseif ( abs($originY - $y) > 0.5 ) {
                return false;
            }
            $contentChildren[] = $child;
        }

        return count($contentChildren) >= 2;
    }

    /**
     * Convert simple media/content bands to intrinsic flow while preserving
     * layered freeform compositions as positioned geometry.
     *
     * @param array<string, mixed> $node
     * @return array{intent: string, display: string, direction: string, collection: null, item_count: int, column_count: int, gap: float|null, confidence: string}|null
     */
    private function freeformContainerFlowIntent(array $node): ?array
    {
        if ( ! $this->context->layoutIntentClassifier()->isFreeformContainer($node) ) {
            return null;
        }

        $parentBox = is_array($node['box'] ?? null) ? $node['box'] : array();
        $bands = array();
        $hasText = false;
        $hasMedia = false;
        foreach ( array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array')) as $child ) {
            if ( $this->subtreeIsDecorativeSeparator($child) || $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($child, $node) || $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($child, $node) ) {
                continue;
            }
            $childLayout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($childLayout['positioning'] ?? null) ) {
                return null;
            }
            $childBox = is_array($child['box'] ?? null) ? $child['box'] : array();
            $mainStart = $this->context->layoutIntentClassifier()->positionOffset($childBox, $parentBox, 'y');
            $crossStart = $this->context->layoutIntentClassifier()->positionOffset($childBox, $parentBox, 'x');
            $mainSize = $childBox['height'] ?? null;
            if ( null === $mainStart || null === $crossStart || ! is_numeric($mainSize) || (float) $mainSize <= 0.0 || $mainStart < -0.5 ) {
                return null;
            }

            $childHasText = $this->context->nodeInspector()->subtreeHasText($child) || $this->context->links->subtreeHasLink($child);
            $childHasMedia = $this->subtreeHasImageEvidence($child);
            if ( ! $childHasText && ! $childHasMedia ) {
                return null;
            }
            $hasText = $hasText || $childHasText;
            $hasMedia = $hasMedia || $childHasMedia;
            $bands[] = array('start' => $mainStart, 'end' => $mainStart + (float) $mainSize, 'cross' => $crossStart);
        }

        if ( count($bands) < 2 || ! $hasText || ! $hasMedia ) {
            return null;
        }

        usort($bands, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);
        $crossOrigin = $bands[0]['cross'];
        $previousEnd = null;
        $gaps = array();
        foreach ( $bands as $band ) {
            if ( abs($band['cross'] - $crossOrigin) > 0.5 || (null !== $previousEnd && $band['start'] < $previousEnd - 0.5) ) {
                return null;
            }
            if ( null !== $previousEnd ) {
                $gaps[] = max(0.0, $band['start'] - $previousEnd);
            }
            $previousEnd = $band['end'];
        }

        return array(
            'intent'       => LayoutIntentClassifier::LAYOUT_INTENT_STACK,
            'display'      => 'flex',
            'direction'    => 'column',
            'collection'   => null,
            'item_count'   => count($bands),
            'column_count' => 1,
            'gap'          => empty($gaps) ? null : array_sum($gaps) / count($gaps),
            'confidence'   => 'high',
        );
    }

    /** @param array<string, mixed> $node */
    private function subtreeHasImageEvidence(array $node): bool
    {
        if ( null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node) || $this->context->assets->hasImagePaintEvidence($node) ) {
            return true;
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) && $this->subtreeHasImageEvidence($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function subtreeIsDecorativeSeparator(array $node): bool
    {
        if ( $this->context->nodeInspector()->subtreeHasText($node) || null !== $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node) ) {
            return false;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : null;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;
        if ( null !== $width && null !== $height && $width >= 24.0 && $height <= 12.0 ) {
            return true;
        }

        $children = array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array'));
        if ( empty($children) ) {
            return in_array(strtoupper((string) ($node['type'] ?? '')), array('VECTOR', 'LINE', 'RECTANGLE'), true)
                && null !== $width
                && null !== $height
                && $width >= 24.0
                && $height <= 12.0;
        }

        foreach ( $children as $child ) {
            if ( ! $this->subtreeIsDecorativeSeparator($child) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $parentNode
     */
    private function headingSeparatorBaselineOffset(array $parentNode): ?float
    {
        foreach ( $this->context->nodeInspector()->nodeList($parentNode) as $child ) {
            if ( ! is_array($child) || 'TEXT' !== strtoupper((string) ($child['type'] ?? '')) ) {
                continue;
            }

            $text = is_array($child['figma_text'] ?? null) ? $child['figma_text'] : array();
            $style = is_array($text['style'] ?? null) ? $text['style'] : array();
            $fontSize = isset($style['font_size']) && is_numeric($style['font_size']) ? (float) $style['font_size'] : null;
            $lineHeight = null;
            foreach ( array('line_height_px', 'line_height') as $key ) {
                if ( isset($style[$key]) && is_numeric($style[$key]) ) {
                    $lineHeight = (float) $style[$key];
                    break;
                }
            }
            if ( null === $fontSize || null === $lineHeight || $lineHeight <= $fontSize ) {
                return null;
            }

            return -($lineHeight - $fontSize) / 2.0;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, string>
     */
    public function styleDeclarations(array $node, string $type, ?array $parentNode, ?array $grandParentNode, bool $rendersInlineVectorSvg = false, ?NodeRenderPlan $plan = null): array
    {
        $styles = array();

        $plan ??= $this->nodeRenderPlan($node, $parentNode, $grandParentNode);

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $layoutBox = $box;
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $canvasShell = $plan->canvasShell;
        $canvasWidthDecision = null;
        $zeroHeightVectorFallbackHeight = $this->context->emissionSession->vectorSvgRenderer()->zeroHeightVectorFallbackHeight($node, $type);
        foreach ( array('width', 'height') as $dimension ) {
            $sizingKey = 'width' === $dimension ? 'sizing_horizontal' : 'sizing_vertical';
            $sizing = strtoupper((string) ($layout[$sizingKey] ?? ''));
            if ( 'height' === $dimension && isset($box['height']) && is_numeric($box['height']) && $this->context->canvasShellResolver()->nodeShouldUseContentDrivenHeight($type, $canvasShell, (float) $box['height']) ) {
                $this->context->coverage->recordDecisionTrace('layout_geometry', 'content_driven_canvas_shell_height', $node, 'omit_source_canvas_height', $parentNode, array(
                    'source_box' => $this->context->visualGeometryResolver()->nodeSourceBoxEvidence($node),
                    'canvas_shell' => array(
                        'frame_width_role' => $canvasShell->frameWidthRole,
                        'canvas_child_role' => $canvasShell->canvasChildRole,
                    ),
                    'omitted_css_box' => array('height' => (float) $box['height']),
                ));
                continue;
            }
            if ( 'height' === $dimension && isset($box['height']) && is_numeric($box['height']) && ($this->context->canvasShellResolver()->nodeShouldUseFlowHeight($type, $layout, $canvasShell) || $this->freeformContainerShouldUseFlow($node) || (empty($layout['display'] ?? null) && $this->layoutIntentShouldEmitClass($this->context->layoutIntentClassifier()->layoutIntent($node, $parentNode)))) ) {
                $styles[] = 'min-height:' . $this->context->valueFormatter()->number((float) $box['height']) . 'px';
                continue;
            }
            if ( 'width' === $dimension && null !== $parentNode && $this->isFlexiblePaginationControl($node, $parentNode) ) {
                $styles[] = 'width:auto';
                continue;
            }
            if ( 'TEXT' === $type && $this->textShouldUseFluidFlowBox($node, $parentNode) ) {
                if ( 'width' === $dimension && isset($box['width']) && is_numeric($box['width']) ) {
                    $styles[] = 'width:100%';
                    $styles[] = 'max-width:' . $this->textFlowMaxWidth($node, (float) $box['width']);
                }
                continue;
            }
            if ( 'height' === $dimension && isset($box['height']) && is_numeric($box['height']) && 'TEXT' === $type && $this->textShouldUseIntrinsicFlowHeight($node, $parentNode) ) {
                $styles[] = 'min-height:' . $this->context->valueFormatter()->number((float) $box['height']) . 'px';
                continue;
            }
            if ( 'height' === $dimension && isset($box['height']) && is_numeric($box['height']) && $this->flexContainerShouldUseIntrinsicFlowHeight($node) ) {
                $styles[] = 'min-height:' . $this->context->valueFormatter()->number((float) $box['height']) . 'px';
                continue;
            }
            if ( 'width' === $dimension ) {
                $canvasWidthDecision = $this->context->breakpointDimensionPolicy()->canvasWidthDecision(
                    $canvasShell,
                    $this->context->layoutFrameRoleClassifier()->isFluidPageWidth($box, $layout, $parentNode),
                    isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : null,
                );
                if ( ! empty($canvasWidthDecision['declarations']) ) {
                    array_push($styles, ...$canvasWidthDecision['declarations']);
                    continue;
                }
            }
            if ( 'HUG' === $sizing ) {
                $derivedTextSizeDecision = 'TEXT' === $type ? $this->context->emissionSession->textSizingResolver()->derivedLayoutSizeDecision($node, $dimension) : null;
                if ( null !== $derivedTextSizeDecision ) {
                    $derivedTextSize = $derivedTextSizeDecision['size'];
                    if ( 'source_box' === $derivedTextSizeDecision['authority'] ) {
                        $this->context->coverage->recordDecisionTrace('layout_geometry', 'derived_hug_text_size_conflicts_with_source_box', $node, 'emit_source_box_size', $parentNode, array(
                            'dimension' => $dimension,
                            'source_box' => $this->context->visualGeometryResolver()->nodeSourceBoxEvidence($node),
                            'derived_text_layout_size' => $derivedTextSizeDecision['derived_size'],
                            'agreement_tolerance' => $derivedTextSizeDecision['agreement_tolerance'],
                            'emitted_css_box' => array($dimension => $derivedTextSize),
                        ));
                    }
                    if ( 'height' === $dimension && $this->context->emissionSession->textSizingResolver()->shouldAvoidTinyFixedHeight($node, $derivedTextSize) && ! $this->context->emissionSession->textSizingResolver()->shouldUseMeasuredFlexHeight($node, $parentNode) ) {
                        continue;
                    }
                    $styles[] = $dimension . ':' . $this->context->valueFormatter()->number($derivedTextSize) . 'px';
                } elseif ( 'flex' === ($layout['display'] ?? null) && StaticHtmlCssRuleSet::isFiniteNumeric($box[$dimension] ?? null) ) {
                    $intrinsicMainAxisSize = $this->flexHugMainAxisIntrinsicSizeStyle($node, $dimension);
                    $styles[] = $dimension . ':' . (null === $intrinsicMainAxisSize ? $this->context->valueFormatter()->number((float) $box[$dimension]) . 'px' : $intrinsicMainAxisSize);
                } else {
                    $styles[] = $dimension . ':fit-content';
                }
            } elseif ( 'FILL' === $sizing ) {
                $styles[] = $dimension . ':100%';
            } elseif ( StaticHtmlCssRuleSet::isFiniteNumeric($box[$dimension] ?? null) ) {
                $property = $dimension;
                $value = 'height' === $dimension && null !== $zeroHeightVectorFallbackHeight ? $zeroHeightVectorFallbackHeight : (float) $box[$dimension];
                if ( 'height' === $dimension && 'TEXT' === $type && $this->context->emissionSession->textSizingResolver()->shouldAvoidTinyFixedHeight($node, $value) && ! $this->context->emissionSession->textSizingResolver()->shouldUseMeasuredFlexHeight($node, $parentNode) ) {
                    continue;
                }
                $styles[] = $property . ':' . $this->context->valueFormatter()->number($value) . 'px';
            }
        }

        $absoluteChildReserveHeightDecision = $this->context->visualGeometryResolver()->absoluteChildReserveHeightDecision($node);
        $absoluteChildReserveHeight = is_array($absoluteChildReserveHeightDecision) && isset($absoluteChildReserveHeightDecision['height']) && is_numeric($absoluteChildReserveHeightDecision['height']) ? (float) $absoluteChildReserveHeightDecision['height'] : null;
        if ( null !== $absoluteChildReserveHeight && ! $this->context->staticHtmlCssRuleSet()->stylesDeclareProperty($styles, 'min-height') ) {
            $layoutMinHeight = isset($layout['min_height']) && is_numeric($layout['min_height']) ? (float) $layout['min_height'] : null;
            $emittedMinHeight = null === $layoutMinHeight ? $absoluteChildReserveHeight : max($layoutMinHeight, $absoluteChildReserveHeight);
            $styles[] = 'min-height:' . $this->context->valueFormatter()->number($emittedMinHeight) . 'px';
            $this->context->coverage->recordDecisionTrace('layout_geometry', 'absolute_child_reserve_height_from_visual_bounds', $node, 'emit_min_height', $parentNode, array(
                'source_box' => $this->context->visualGeometryResolver()->nodeSourceBoxEvidence($node),
                'emitted_css_box' => array('min_height' => $emittedMinHeight),
                'child_bounds' => $absoluteChildReserveHeightDecision['children'] ?? array(),
            ));
        }

        // Auto Layout min/max constraints (Kiwi minSize/maxSize). Skip a property
        // the width/height pass already emitted (e.g. the fluid root max-width).
        foreach ( array(
            'min_width'  => 'min-width',
            'max_width'  => 'max-width',
            'min_height' => 'min-height',
            'max_height' => 'max-height',
        ) as $layoutKey => $property ) {
            if ( StaticHtmlCssRuleSet::isFiniteNumeric($layout[$layoutKey] ?? null) && ! $this->context->staticHtmlCssRuleSet()->stylesDeclareProperty($styles, $property) ) {
                $styles[] = $property . ':' . $this->context->valueFormatter()->number((float) $layout[$layoutKey]) . 'px';
            }
        }

        foreach ( $this->context->clipMaskStyleResolver()->resolve($node) as $style ) {
            $styles[] = $style;
        }

        $positioningStyleDecision = $this->context->positioningStyleResolver()->resolve($node, $parentNode, $box, $layout, $plan, $styles);
        foreach ( $positioningStyleDecision->styles as $style ) {
            $styles[] = $style;
        }
        $fullBleedBreakoutDecision = $this->context->canvasShellResolver()->fullBleedViewportBreakoutDecision($canvasShell);

        array_push($styles, ...$this->context->emissionSession->visualStyleResolver()->backgroundDeclarations($node, $type, $zeroHeightVectorFallbackHeight, $rendersInlineVectorSvg));

        $box = is_array($node['figma_box'] ?? null) ? $node['figma_box'] : array();
        $transform = $this->isNearZeroHeightContainer($node, $type) || $this->hasAbsoluteVisualBounds($node) ? null : $this->transformStyle($box);
        if ( null !== $transform ) {
            $styles[] = 'transform:' . $transform;
            $transformOrigin = $this->transformOriginStyle($box);
            if ( null !== $transformOrigin ) {
                $styles[] = 'transform-origin:' . $transformOrigin;
            } elseif ( $canvasShell->fullBleedCanvasChildReflected ) {
                $styles[] = 'transform-origin:50% 50%';
            } elseif ( $this->hasExplicitTransformMatrix($box) ) {
                $styles[] = 'transform-origin:0 0';
            }
        }

        array_push($styles, ...$this->context->emissionSession->visualStyleResolver()->decorationDeclarations($node, $type, $parentNode, $canvasShell->fullBleedCanvasChild, $layoutBox));

        if ( 'TEXT' === $type ) {
            foreach ( $this->context->text->textStyles($node, $parentNode, $grandParentNode) as $style ) {
                if ( ($this->textShouldUseFluidFlowBox($node, $parentNode) || $this->textShouldUseIntrinsicFlowHeight($node, $parentNode)) && str_starts_with($style, 'white-space:') ) {
                    continue;
                }
                $styles[] = $style;
            }
            if ( $this->textShouldUseFluidFlowBox($node, $parentNode) || $this->textShouldUseIntrinsicFlowHeight($node, $parentNode) ) {
                $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
                $tag = $this->context->semantics->semanticTag($node, $type, strtolower((string) ($node['name'] ?? '')), 1, $parentNode, $grandParentNode);
                foreach ( $this->context->emissionSession->textWrappingResolver()->declarations(
                    $node,
                    $tag,
                    $this->context->text->textIsAtomicSingleLineLabel($node, $text),
                    $this->textIsLongFallbackWrappingHeading($node),
                    $this->context->text->textShouldPreserveChromeSpacing($node, $parentNode, $grandParentNode),
                ) as $style ) {
                    $styles[] = $style;
                }
            }
            if ( $this->context->emissionSession->textSizingResolver()->shouldUseMeasuredFlexHeight($node, $parentNode) ) {
                $styles[] = 'overflow:visible';
            }
        }

        array_push($styles, ...$this->context->emissionSession->visualStyleResolver()->effectDeclarations($node, $type));

        $layoutIntent = $plan->layoutIntent;
        $freeformFlowIntent = empty($layout['display'] ?? null) ? $this->freeformContainerFlowIntent($node) : null;
        if ( null !== $freeformFlowIntent ) {
            $layoutIntent = $freeformFlowIntent;
        }
        if ( empty($layout['display'] ?? null) && is_array($layoutIntent) && ($this->layoutIntentShouldEmitClass($layoutIntent) || ($this->freeformContainerShouldUseFlow($node) && ! $positioningStyleDecision->willPositionAbsolute)) ) {
            foreach ( $this->layoutIntentStyles($layoutIntent) as $style ) {
                $styles[] = $style;
            }
        }

        foreach ( array(
            'display'         => array('flex', 'inline-flex', 'grid', 'inline-grid', 'block', 'inline', 'inline-block', 'none', 'contents'),
            'flex_direction'  => array('row', 'column', 'row-reverse', 'column-reverse'),
            'justify_content' => array('normal', 'start', 'end', 'flex-start', 'flex-end', 'center', 'space-between', 'space-around', 'space-evenly', 'baseline', 'stretch'),
            'align_items'     => array('normal', 'start', 'end', 'flex-start', 'flex-end', 'center', 'baseline', 'stretch'),
            'flex_wrap'       => array('nowrap', 'wrap', 'wrap-reverse'),
        ) as $source => $keywords ) {
            $value = $layout[$source] ?? null;
            if ( in_array($value, $keywords, true) ) {
                $styles[] = str_replace('_', '-', $source) . ':' . $value;
            }
        }
        if ( 'wrap' === ($layout['flex_wrap'] ?? null) ) {
            $styles[] = 'align-content:flex-start';
        }

        if ( isset($layout['padding']) && is_array($layout['padding']) ) {
            foreach ( array('top', 'right', 'bottom', 'left') as $edge ) {
                if ( StaticHtmlCssRuleSet::isFiniteNumeric($layout['padding'][$edge] ?? null) ) {
                    $paddingValue = $this->cssPaddingValue($node, $edge, $parentNode);
                    $styles[] = 'padding-' . $edge . ':' . (is_string($paddingValue) ? $paddingValue : $this->context->valueFormatter()->number($paddingValue) . 'px');
                }
            }
        }

        if ( null !== $parentNode && $this->isHeadingSeparatorChild($node, $parentNode) ) {
            $styles[] = 'align-self:center';
            $offset = $this->headingSeparatorBaselineOffset($parentNode);
            if ( null !== $offset ) {
                $styles[] = 'margin-top:' . $this->context->valueFormatter()->number($offset) . 'px';
            }
        }

        $justifyContent = (string) ($layout['justify_content'] ?? '');
        $usesDistributedMainAxis = in_array($justifyContent, array('space-between', 'space-around', 'space-evenly'), true);
        $gap = $this->context->layoutGapResolver->resolve($layout);
        if ( ! $usesDistributedMainAxis && null !== $gap ) {
            if ( 'wrap' === ($layout['flex_wrap'] ?? null) && $gap['row'] !== $gap['column'] ) {
                // CSS `gap` shorthand is `row-gap column-gap`.
                $styles[] = 'gap:' . $this->context->valueFormatter()->number($gap['row']) . 'px ' . $this->context->valueFormatter()->number($gap['column']) . 'px';
            } else {
                $styles[] = 'gap:' . $this->context->valueFormatter()->number($gap['column']) . 'px';
            }
        }

        if ( ! $positioningStyleDecision->isDecorativeFlexUnderlay ) {
            foreach ( $this->flexItemStyles($node, $layout, $parentNode) as $style ) {
                $styles[] = $style;
            }
            if ( ! $positioningStyleDecision->willPositionAbsolute ) {
                foreach ( $this->inferredGridItemStyles($node, $parentNode) as $style ) {
                    $styles[] = $style;
                }
            }
        }

        $styles = $this->context->assets->mergeBoxShadowDeclarations(array_values(array_unique($styles)));
        $this->context->coverage->recordGeometryDecisionDiagnostics($node, $type, $parentNode, $layoutBox, $box, $layout, $canvasShell, $canvasWidthDecision, $fullBleedBreakoutDecision, $positioningStyleDecision, $styles, $transform);

        return $styles;
    }

    /**
     * @param array{intent: string, display: string, direction: string, collection: string|null, item_count: int, column_count: int|null, gap: float|null, confidence: string} $layoutIntent
     * @return array<int, string>
     */
    private function layoutIntentStyles(array $layoutIntent): array
    {
        $styles = array();
        if ( 'grid' === ($layoutIntent['display'] ?? null) ) {
            $columns = isset($layoutIntent['column_count']) && is_int($layoutIntent['column_count']) && $layoutIntent['column_count'] > 1 ? $layoutIntent['column_count'] : 2;
            $styles[] = 'display:grid';
            $styles[] = 'grid-template-columns:repeat(' . (string) $columns . ',minmax(0,1fr))';
        } else {
            $styles[] = 'display:flex';
            $styles[] = 'flex-direction:' . ('row' === ($layoutIntent['direction'] ?? null) ? 'row' : 'column');
            if ( in_array($layoutIntent['intent'] ?? '', array(LayoutIntentClassifier::LAYOUT_INTENT_CARD_ROW, LayoutIntentClassifier::LAYOUT_INTENT_NAV_ROW), true) ) {
                $styles[] = 'align-items:center';
            }
        }

        if ( isset($layoutIntent['gap']) && is_numeric($layoutIntent['gap']) && (float) $layoutIntent['gap'] > 0.0 ) {
            $styles[] = 'gap:' . $this->context->valueFormatter()->number((float) $layoutIntent['gap']) . 'px';
        }

        return $styles;
    }

    /** @param array<string, mixed>|null $layoutIntent */
    public function layoutIntentShouldEmitClass(?array $layoutIntent): bool
    {
        return is_array($layoutIntent) && null !== ($layoutIntent['collection'] ?? null);
    }

    /** @param array<string, mixed>|null $layoutIntent */
    private function layoutIntentCanUseFlow(?array $layoutIntent): bool
    {
        return is_array($layoutIntent) && in_array($layoutIntent['intent'] ?? '', array(
            LayoutIntentClassifier::LAYOUT_INTENT_FLOW_SECTION,
            LayoutIntentClassifier::LAYOUT_INTENT_STACK,
            LayoutIntentClassifier::LAYOUT_INTENT_NAV_ROW,
            LayoutIntentClassifier::LAYOUT_INTENT_CARD_ROW,
            LayoutIntentClassifier::LAYOUT_INTENT_CARD_GRID,
            LayoutIntentClassifier::LAYOUT_INTENT_PRICING_GRID,
            LayoutIntentClassifier::LAYOUT_INTENT_SERVICE_GRID,
            LayoutIntentClassifier::LAYOUT_INTENT_ARTICLE_GRID,
            LayoutIntentClassifier::LAYOUT_INTENT_CTA,
        ), true);
    }

    /**
     * Inferred flow layouts use source geometry to reconstruct their visual
     * placement. Keep declared auto-layout and layered children source-ordered.
     *
     * @param array<string, mixed> $node
     * @return array<int, mixed>
     */
    public function childrenInEmissionOrder(array $node, ?array $layoutIntent = null): array
    {
        $children = $this->context->nodeInspector()->nodeList($node);
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $layoutIntent ??= $this->context->layoutIntentClassifier()->layoutIntent($node);
        if (
            ! empty($layout['display'] ?? null)
            || ! is_array($layoutIntent)
            || ! in_array($layoutIntent['display'] ?? null, array('grid', 'flex'), true)
            || ('flex' === ($layoutIntent['display'] ?? null) && 'row' !== ($layoutIntent['direction'] ?? null))
        ) {
            return $children;
        }

        $participating = array();
        foreach ( $children as $index => $child ) {
            if ( ! is_array($child) || ! $this->normalFlexFlowChild($child, $node) ) {
                continue;
            }
            $childLayout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($childLayout['positioning'] ?? null) ) {
                continue;
            }

            $stackingPlan = $this->context->layoutIntentClassifier()->stackingContextPlan($child, $node);
            if ( null !== ($stackingPlan['z_index'] ?? null) ) {
                continue;
            }

            $box = is_array($child['box'] ?? null) ? $child['box'] : $child;
            $x = $box['x'] ?? null;
            $y = $box['y'] ?? null;
            if ( ! is_numeric($x) || ('grid' === ($layoutIntent['display'] ?? null) && ! is_numeric($y)) ) {
                return $children;
            }
            $participating[] = array('index' => $index, 'child' => $child, 'x' => (float) $x, 'y' => is_numeric($y) ? (float) $y : 0.0);
        }

        if ( count($participating) < 2 ) {
            return $children;
        }

        $isGrid = 'grid' === ($layoutIntent['display'] ?? null);
        usort($participating, static function (array $left, array $right) use ($isGrid): int {
            if ( $isGrid && $left['y'] !== $right['y'] ) {
                return $left['y'] <=> $right['y'];
            }
            if ( $left['x'] !== $right['x'] ) {
                return $left['x'] <=> $right['x'];
            }

            return $left['index'] <=> $right['index'];
        });

        $slots = array_column($participating, 'index');
        sort($slots, SORT_NUMERIC);
        foreach ( $slots as $position => $index ) {
            $children[$index] = $participating[$position]['child'];
        }

        return $children;
    }

    /** @param array<string, mixed> $node */
    private function isContentOnlyFlowScaffold(array $node): bool
    {
        if ( in_array(strtoupper((string) ($node['type'] ?? '')), array('COMPONENT', 'INSTANCE'), true) ) {
            return false;
        }

        if ( $this->context->components->subtreeHasComponentCloneGeometry($node) || $this->context->layoutIntentClassifier()->hasDecorativeFlexUnderlayChild($node) || null !== $this->context->layoutIntentClassifier()->chromeGroupRole($node, null, 1) ) {
            return false;
        }

        $name = strtolower((string) ($node['name'] ?? ''));
        if ( ! preg_match('/\b(section|content|main|hero|intro|cards?|grid|columns?|services?|features?|articles?|posts?|pricing|plans?|cta|call to action)\b/', $name) ) {
            return false;
        }

        $contentChildren = 0;
        foreach ( array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array')) as $child ) {
            if ( $this->subtreeIsDecorativeSeparator($child) || $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($child, $node) || $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($child, $node) ) {
                continue;
            }
            if ( $this->context->components->subtreeHasComponentCloneGeometry($child) ) {
                return false;
            }
            if ( ! $this->context->nodeInspector()->subtreeHasText($child) && ! $this->context->links->subtreeHasLink($child) ) {
                return false;
            }
            $layout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' !== ($layout['positioning'] ?? null) ) {
                return false;
            }
            ++$contentChildren;
        }

        return $contentChildren >= 2;
    }

    /**
     * @param array<string, mixed>      $node
     * @param array<string, mixed>|null $parentNode
     */
    public function nodeWillPositionAbsolute(array $node, ?array $parentNode): bool
    {
        if ( null === $parentNode ) {
            return false;
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        return ($this->context->layoutIntentClassifier()->isFreeformContainer($parentNode) && ! $this->freeformContainerShouldUseFlow($parentNode))
            || ('absolute' === ($layout['positioning'] ?? null) && ! $this->freeformContainerShouldUseFlow($parentNode))
            || $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($node, $parentNode);
    }

    /**
     * @param array{intent: string, display: string, direction: string, collection: string|null, item_count: int, column_count: int|null, gap: float|null, confidence: string} $layoutIntent
     */
    public function layoutIntentAttributes(array $layoutIntent): string
    {
        $attributes = ' data-figma-layout-intent="' . $this->context->valueFormatter()->sanitizeAttribute((string) ($layoutIntent['intent'] ?? '')) . '"';
        $attributes .= ' data-figma-layout-display="' . $this->context->valueFormatter()->sanitizeAttribute((string) ($layoutIntent['display'] ?? '')) . '"';
        $attributes .= ' data-figma-layout-direction="' . $this->context->valueFormatter()->sanitizeAttribute((string) ($layoutIntent['direction'] ?? '')) . '"';
        if ( null !== ($layoutIntent['collection'] ?? null) ) {
            $attributes .= ' data-figma-collection="' . $this->context->valueFormatter()->sanitizeAttribute((string) $layoutIntent['collection']) . '"';
        }
        if ( isset($layoutIntent['column_count']) && is_int($layoutIntent['column_count']) && $layoutIntent['column_count'] > 1 ) {
            $attributes .= ' data-figma-layout-columns="' . $this->context->valueFormatter()->sanitizeAttribute((string) $layoutIntent['column_count']) . '"';
        }

        return $attributes;
    }

    /**
     * @param array<int, string> $styles
     */
    public function styleDeclarationValue(array $styles, string $property): ?string
    {
        $prefix = $property . ':';
        foreach ( $styles as $style ) {
            if ( str_starts_with($style, $prefix) ) {
                return substr($style, strlen($prefix));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function cssPaddingValue(array $node, string $edge, ?array $parentNode): float|string
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $padding = is_array($layout['padding'] ?? null) ? $layout['padding'] : array();
        $value = isset($padding[$edge]) && is_numeric($padding[$edge]) ? (float) $padding[$edge] : 0.0;
        $axis = in_array($edge, array('left', 'right'), true) ? 'horizontal' : 'vertical';
        if ( 'horizontal' === $axis ) {
            $responsiveGutter = $this->responsiveFluidCanvasGutter($node, $edge, $parentNode);
            if ( null !== $responsiveGutter ) {
                return $responsiveGutter;
            }
        }

        $dimension = 'horizontal' === $axis ? 'width' : 'height';
        $sizingKey = 'horizontal' === $axis ? 'sizing_horizontal' : 'sizing_vertical';
        if ( in_array(strtoupper((string) ($layout[$sizingKey] ?? '')), array('HUG', 'FILL'), true) ) {
            return $value;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        if ( ! isset($box[$dimension]) || ! is_numeric($box[$dimension]) ) {
            return $value;
        }

        $start = 'horizontal' === $axis ? 'left' : 'top';
        $end = 'horizontal' === $axis ? 'right' : 'bottom';
        $startValue = isset($padding[$start]) && is_numeric($padding[$start]) ? (float) $padding[$start] : 0.0;
        $endValue = isset($padding[$end]) && is_numeric($padding[$end]) ? (float) $padding[$end] : 0.0;
        $sum = $startValue + $endValue;
        $available = max(0.0, (float) $box[$dimension]);
        if ( $sum <= 0.0 || $sum <= $available ) {
            return $value;
        }

        return $value * ($available / $sum);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function responsiveFluidCanvasGutter(array $node, string $edge, ?array $parentNode): ?string
    {
        if ( ! in_array($edge, array('left', 'right'), true) ) {
            return null;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( ! $this->context->layoutFrameRoleClassifier()->isFluidPageWidth($box, $layout, $parentNode) ) {
            return null;
        }

        $padding = is_array($layout['padding'] ?? null) ? $layout['padding'] : array();
        if ( ! isset($padding['left'], $padding['right'], $box['width']) || ! is_numeric($padding['left']) || ! is_numeric($padding['right']) || ! is_numeric($box['width']) ) {
            return null;
        }

        $left = (float) $padding['left'];
        $right = (float) $padding['right'];
        $width = (float) $box['width'];
        if ( $left < 64.0 || $right < 64.0 || abs($left - $right) > 1.0 || $left + $right >= $width ) {
            return null;
        }

        $contentWidth = $width - $left - $right;
        $sourceGutter = 'left' === $edge ? $left : $right;
        return 'clamp(24px,calc((100% - ' . $this->context->valueFormatter()->number($contentWidth) . 'px) / 2),' . $this->context->valueFormatter()->number($sourceGutter) . 'px)';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function flexHugMainAxisIntrinsicSizeStyle(array $node, string $dimension): ?string
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $isRow = 'row' === ($layout['flex_direction'] ?? null);
        $mainAxis = $isRow ? 'width' : 'height';
        if ( $dimension !== $mainAxis || 'wrap' === ($layout['flex_wrap'] ?? null) || ! isset($box[$dimension]) || ! is_numeric($box[$dimension]) ) {
            return null;
        }

        $children = $this->context->nodeInspector()->nodeList($node);
        if ( empty($children) ) {
            return null;
        }

        $childCount = 0;
        $childMainSpan = 0.0;
        foreach ( $children as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }

            $childLayout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($childLayout['positioning'] ?? null) || $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($child, $node) ) {
                continue;
            }

            $childBox = is_array($child['box'] ?? null) ? $child['box'] : array();
            if ( ! isset($childBox[$mainAxis]) || ! is_numeric($childBox[$mainAxis]) ) {
                return null;
            }

            $childMainSpan += (float) $childBox[$mainAxis];
            $childCount++;
        }

        if ( 0 === $childCount ) {
            return null;
        }

        $padding = is_array($layout['padding'] ?? null) ? $layout['padding'] : array();
        $paddingStart = $isRow ? 'left' : 'top';
        $paddingEnd = $isRow ? 'right' : 'bottom';
        $paddingSpan = 0.0;
        foreach ( array($paddingStart, $paddingEnd) as $edge ) {
            if ( isset($padding[$edge]) && is_numeric($padding[$edge]) ) {
                $paddingSpan += (float) $padding[$edge];
            }
        }

        $gap = isset($layout['item_spacing']) && is_numeric($layout['item_spacing']) ? (float) $layout['item_spacing'] : 0.0;
        $intrinsicMainSpan = $childMainSpan + $paddingSpan + max(0, $childCount - 1) * $gap;

        return $intrinsicMainSpan > (float) $box[$dimension] + 1.0 ? 'max-content' : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    public function isFooterChromeNode(array $node, ?array $parentNode, int $depth): bool
    {
        return LayoutIntentClassifier::CHROME_GROUP_ROLE_FOOTER === $this->context->layoutIntentClassifier()->chromeGroupRole($node, $parentNode, $depth);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isNearZeroHeightContainer(array $node, string $type): bool
    {
        if ( ! in_array($type, array('FRAME', 'GROUP', 'COMPONENT', 'INSTANCE'), true) || empty($this->context->nodeInspector()->nodeList($node)) ) {
            return false;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        return isset($box['height']) && is_numeric($box['height']) && 0.5 >= abs((float) $box['height']);
    }

    /**
     * @param array<string, mixed> $box
     */
    private function transformStyle(array $box): ?string
    {
        if ( isset($box['transform']) && is_array($box['transform']) ) {
            $matrix = $this->cssMatrix($box['transform']);
            if ( null !== $matrix ) {
                return $matrix;
            }
        }

        if ( isset($box['rotation']) && is_numeric($box['rotation']) ) {
            return 'rotate(' . $this->context->valueFormatter()->number((float) $box['rotation']) . 'deg)';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $box
     */
    private function transformOriginStyle(array $box): ?string
    {
        $origin = is_array($box['transform_origin'] ?? null) ? $box['transform_origin'] : array();
        if ( ! isset($origin['x'], $origin['y']) || ! is_numeric($origin['x']) || ! is_numeric($origin['y']) ) {
            return null;
        }

        return $this->context->valueFormatter()->number((float) $origin['x']) . 'px ' . $this->context->valueFormatter()->number((float) $origin['y']) . 'px';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function hasAbsoluteVisualBounds(array $node): bool
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        return 'absolute' === ($box['coordinate_space'] ?? null);
    }

    /**
     * @param array<string, mixed> $box
     */
    private function hasExplicitTransformMatrix(array $box): bool
    {
        return isset($box['transform']) && is_array($box['transform']);
    }

    /**
     * @param array<int, mixed> $transform
     */
    private function cssMatrix(array $transform): ?string
    {
        $values = $this->context->visualGeometryResolver()->cssTransformMatrixValues($transform);
        if ( null === $values ) {
            return null;
        }

        return 'matrix(' . implode(',', array_map(fn (mixed $value): string => $this->context->valueFormatter()->number((float) $value), $values)) . ')';
    }

    /**
     * @param array<string, mixed> $layout
     * @return array<int, string>
     */
    private function flexItemStyles(array $node, array $layout, ?array $parentNode): array
    {
        $styles = array();
        $parentLayout = is_array($parentNode['layout'] ?? null) ? $parentNode['layout'] : array();
        $isFlexChild = in_array((string) ($parentLayout['display'] ?? ''), array('flex', 'inline-flex'), true);

        if ( $this->context->layoutIntentClassifier()->fillsParentFlexMainAxis($layout, $parentNode) ) {
            $styles[] = 'flex-grow:1';
            $styles[] = 'flex-shrink:1';
        } elseif ( $this->textShouldUseFluidFlowBox($node, $parentNode) ) {
            $styles[] = 'flex-shrink:1';
            $styles[] = 'min-width:0';
        } elseif ( StaticHtmlCssRuleSet::isFiniteNumeric($layout['grow'] ?? null) ) {
            $styles[] = 'flex-grow:' . $this->context->valueFormatter()->number((float) $layout['grow']);
        } elseif ( $isFlexChild ) {
            $styles[] = 'flex-shrink:0';
        }

        if ( isset($layout['align']) && 'STRETCH' === $layout['align'] ) {
            $styles[] = 'align-self:stretch';
        }
        if ( $isFlexChild && isset($layout['order']) && is_numeric($layout['order']) ) {
            $styles[] = 'order:' . (string) (int) $layout['order'];
        }

        if ( $isFlexChild ) {
            $sourceGapMargin = $this->context->sourceGeometryFlexGapResolver()->resolve($node, $parentNode);
            if ( null !== $sourceGapMargin ) {
                $styles[] = $sourceGapMargin['property'] . ':' . $this->context->valueFormatter()->number($sourceGapMargin['value']) . 'px';
            }
        }

        return $styles;
    }

    /**
     * Preserve source-relative placement that equal inferred grid tracks do not
     * represent, including asymmetric container insets and item widths.
     *
     * @param array<string, mixed>      $node
     * @param array<string, mixed>|null $parentNode
     * @return array<int, string>
     */
    private function inferredGridItemStyles(array $node, ?array $parentNode): array
    {
        if ( null === $parentNode || ! $this->normalFlexFlowChild($node, $parentNode) ) {
            return array();
        }

        $parentLayout = is_array($parentNode['layout'] ?? null) ? $parentNode['layout'] : array();
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $layoutIntent = $this->context->layoutIntentClassifier()->layoutIntent($parentNode);
        if (
            ! empty($parentLayout['display'] ?? null)
            || true !== ($parentLayout['freeform'] ?? null)
            || 'absolute' === ($layout['positioning'] ?? null)
            || ! is_array($layoutIntent)
            || 'grid' !== ($layoutIntent['display'] ?? null)
        ) {
            return array();
        }

        $columns = $layoutIntent['column_count'] ?? null;
        $parentBox = is_array($parentNode['box'] ?? null) ? $parentNode['box'] : array();
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        if ( ! is_int($columns) || $columns < 2 || ! is_numeric($parentBox['width'] ?? null) ) {
            return array();
        }

        $flowChildren = array_values(array_filter(
            $this->childrenInEmissionOrder($parentNode),
            function (mixed $child) use ($parentNode): bool {
                if (
                    ! is_array($child)
                    || ! $this->normalFlexFlowChild($child, $parentNode)
                    || 'absolute' === ($child['layout']['positioning'] ?? null)
                ) {
                    return false;
                }

                $childBox = is_array($child['box'] ?? null) ? $child['box'] : $child;
                $stackingPlan = $this->context->layoutIntentClassifier()->stackingContextPlan($child, $parentNode);
                return null === ($stackingPlan['z_index'] ?? null)
                    && is_numeric($childBox['x'] ?? null)
                    && is_numeric($childBox['y'] ?? null);
            }
        ));
        $index = null;
        foreach ( $flowChildren as $position => $child ) {
            if ( (string) ($child['id'] ?? '') === (string) ($node['id'] ?? '') ) {
                $index = $position;
                break;
            }
        }
        if ( null === $index ) {
            return array();
        }

        $sourceOffset = $this->context->layoutIntentClassifier()->positionOffset($box, $parentBox, 'x', $parentNode);
        $parentWidth = (float) $parentBox['width'];
        $gap = is_numeric($layoutIntent['gap'] ?? null) ? (float) $layoutIntent['gap'] : 0.0;
        $trackWidth = ($parentWidth - ($gap * ($columns - 1))) / $columns;
        if ( null === $sourceOffset || $trackWidth <= 0.0 ) {
            return array();
        }

        $gridOffset = ($index % $columns) * ($trackWidth + $gap);
        $residual = $sourceOffset - $gridOffset;
        if ( abs($residual) <= 0.5 ) {
            return array();
        }

        return array('margin-left:' . $this->context->valueFormatter()->number($residual) . 'px');
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function textShouldUseFluidFlowBox(array $node, ?array $parentNode): bool
    {
        if ( 'TEXT' !== strtoupper((string) ($node['type'] ?? '')) ) {
            return false;
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( 'absolute' === ($layout['positioning'] ?? null) || (null !== $parentNode && $this->context->layoutIntentClassifier()->isFreeformContainer($parentNode) && ! $this->freeformContainerShouldUseFlow($parentNode)) ) {
            return false;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $hasResponsiveWidth = isset($box['width']) && is_numeric($box['width']) && (float) $box['width'] >= 280.0;
        if ( null === $parentNode ) {
            $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
            $textAutoResize = strtoupper((string) ($text['auto_resize'] ?? $node['text_auto_resize'] ?? ''));
            $fontSize = $this->context->semantics->textFontSize($node);
            return $hasResponsiveWidth
                && $this->context->emissionSession->textSizingResolver()->hasDerivedLineBreaks($node)
                && ! $this->context->emissionSession->textSizingResolver()->hasLineBreaks($node)
                && ! in_array($textAutoResize, array('HEIGHT', 'WIDTH_AND_HEIGHT'), true)
                && (null === $fontSize || $fontSize <= 96.0);
        }

        $name = strtolower((string) ($node['name'] ?? ''));
        $textIntent = str_contains($name, 'paragraph')
            || str_contains($name, 'body')
            || str_contains($name, 'copy')
            || str_contains($name, 'lede')
            || str_contains($name, 'supporting text');
        if ( ! $textIntent ) {
            return false;
        }

        return $hasResponsiveWidth;
    }

    /**
     * Let ordinary wrapping text expand beyond its measured Figma box when a
     * browser substitutes fonts with different metrics.
     *
     * @param array<string, mixed>      $node
     * @param array<string, mixed>|null $parentNode
     */
    private function textShouldUseIntrinsicFlowHeight(array $node, ?array $parentNode): bool
    {
        if ( null === $parentNode || 'TEXT' !== strtoupper((string) ($node['type'] ?? '')) || '' === trim($this->context->nodeInspector()->nodePlainText($node)) ) {
            return false;
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $parentLayout = is_array($parentNode['layout'] ?? null) ? $parentNode['layout'] : array();
        if ( 'absolute' === ($layout['positioning'] ?? null) || 'flex' !== ($parentLayout['display'] ?? null) || 'column' !== ($parentLayout['flex_direction'] ?? null) || true === ($parentLayout['clips_content'] ?? false) ) {
            return false;
        }

        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        return ($this->textIsLongFallbackWrappingHeading($node) || ! $this->context->text->textIsAtomicSingleLineLabel($node, $text))
            && $this->textSourceBoxAllowsMultipleLines($node, $text);
    }

    /** @param array<string, mixed> $node */
    private function textIsLongFallbackWrappingHeading(array $node): bool
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        return strlen(trim($this->context->nodeInspector()->nodePlainText($node))) > 32 && (bool) preg_match('/\b(?:heading|headline|title)\b/', $name);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $text
     */
    private function textSourceBoxAllowsMultipleLines(array $node, array $text): bool
    {
        if ( $this->context->emissionSession->textSizingResolver()->hasLineBreaks($node) || $this->context->emissionSession->textSizingResolver()->hasDerivedLineBreaks($node) ) {
            return true;
        }

        if ( $this->textIsLongFallbackWrappingHeading($node) ) {
            return true;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;
        $lineHeight = null;
        foreach ( array('line_height_px', 'line_height') as $key ) {
            if ( isset($style[$key]) && is_numeric($style[$key]) && (float) $style[$key] > 0.0 ) {
                $lineHeight = (float) $style[$key];
                break;
            }
        }
        if ( null === $lineHeight ) {
            $fontSize = $this->context->semantics->textFontSize($node);
            $lineHeight = null === $fontSize ? null : $fontSize * 1.2;
        }

        return null !== $height && null !== $lineHeight && $height > $lineHeight * 1.25;
    }

    /** @param array<string, mixed> $node */
    private function flexContainerShouldUseIntrinsicFlowHeight(array $node): bool
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $usesFlow = 'flex' === ($layout['display'] ?? null) || $this->freeformContainerShouldUseFlow($node);
        if ( ! $usesFlow || true === ($layout['clips_content'] ?? false) ) {
            return false;
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }
            $childLayout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'absolute' === ($childLayout['positioning'] ?? null) ) {
                continue;
            }
            if ( $this->textShouldUseIntrinsicFlowHeight($child, $node) || $this->flexContainerShouldUseIntrinsicFlowHeight($child) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $node */
    private function textFlowMaxWidth(array $node, float $pixelWidth): string
    {
        $px = $this->context->valueFormatter()->number($pixelWidth) . 'px';
        $characters = trim(strip_tags($this->context->text->textContent($node)));
        if ( '' === $characters ) {
            return $px;
        }

        $name = strtolower((string) ($node['name'] ?? ''));
        $wordCount = $this->context->text->textWordCount($node);
        if ( $wordCount >= 12 || $this->context->text->hasBodyTextNameIntent($name) ) {
            return 'min(' . $px . ',72ch)';
        }
        if ( str_contains($name, 'title') || str_contains($name, 'heading') || str_contains($name, 'headline') ) {
            return 'min(' . $px . ',18ch)';
        }

        return $px;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    public function normalFlexFlowChild(array $node, array $parentNode): bool
    {
        if ( $this->context->stickyLayoutCoordinator()->isSuppressedStickyGhost($node) || false === ($node['visible'] ?? null) ) {
            return false;
        }
        if ( $this->context->visualGeometryResolver()->isFullyClippedDecorativeChild($node, $parentNode) || $this->context->layoutIntentClassifier()->isDecorativeFlexUnderlay($node, $parentNode) ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function nodeDimension(array $node, string $key): ?float
    {
        if ( isset($node[$key]) && is_numeric($node[$key]) && (float) $node[$key] > 0 ) {
            return (float) $node[$key];
        }

        if ( is_array($node['absoluteRenderBounds'] ?? null) && isset($node['absoluteRenderBounds'][$key]) && is_numeric($node['absoluteRenderBounds'][$key]) && (float) $node['absoluteRenderBounds'][$key] > 0 ) {
            return (float) $node['absoluteRenderBounds'][$key];
        }

        return null;
    }
}
