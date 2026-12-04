<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Wires the render collaborators for one emitter. They share the current
 * emission session and call one another directly without going through the emitter.
 *
 * @internal
 */
final class StaticHtmlRenderContext
{
    public readonly StaticHtmlNodeEmitter $nodes;
    public readonly StaticHtmlNodeSemantics $semantics;
    public readonly StaticHtmlAssets $assets;
    public readonly StaticHtmlLayoutStyles $layout;
    public readonly StaticHtmlLinks $links;
    public readonly StaticHtmlTextRenderer $text;
    public readonly StaticHtmlFontUsage $fonts;
    public readonly StaticHtmlCoverageReport $coverage;
    public readonly StaticHtmlGeometryReport $geometry;
    public readonly StaticHtmlComponentCoverage $components;
    public readonly StaticHtmlResponsiveHeaders $responsiveHeaders;
    public readonly StaticHtmlPagePlan $pagePlan;

    public readonly LayoutGapResolver $layoutGapResolver;

    public bool $renderTextGlyphPaths = false;

    private ?FontResolver $fontResolver = null;

    private ?TypographyModel $typographyModel = null;

    private ?DesignSystemExtractor $designSystemExtractor = null;

    private ?TransformDiagnosticsBuilder $transformDiagnosticsBuilder = null;

    private ?StaticHtmlEmissionDiagnostics $staticHtmlEmissionDiagnostics = null;

    private ?EffectOverflowPolicy $effectOverflowPolicy = null;

    private ?ClipMaskStyleResolver $clipMaskStyleResolver = null;

    private ?CssPositioningResolver $cssPositioningResolver = null;

    private ?CanvasShellResolver $canvasShellResolver = null;

    private ?PositioningStyleResolver $positioningStyleResolver = null;

    private ?StickyLayoutCoordinator $stickyLayoutCoordinator = null;

    private ?HtmlArtifactAssembler $htmlArtifactAssembler = null;

    private ?BreakpointMediaDiffBuilder $breakpointMediaDiffBuilder = null;

    private ?BreakpointDimensionPolicy $breakpointDimensionPolicy = null;

    private ?LocalBorderShellClusterResolver $localBorderShellClusterResolver = null;

    private ?StaticHtmlCssRuleSet $staticHtmlCssRuleSet = null;

    private ?SourceGeometryFlexGapResolver $sourceGeometryFlexGapResolver = null;

    private ?LayoutIntentClassifier $layoutIntentClassifier = null;

    private ?StaticHtmlNodeInspector $nodeInspector = null;

    private ?StaticHtmlValueFormatter $valueFormatter = null;

    public StaticHtmlEmissionSession $emissionSession;

    private ?LayoutFrameRoleClassifier $layoutFrameRoleClassifier = null;

    private ?StaticHtmlSemanticClassifier $staticHtmlSemanticClassifier = null;

    public StaticHtmlLinkState $linkState;

    public StaticHtmlPageState $pageState;

    /**
     * Source node id => emitted DOM metadata used to connect result JSON back to
     * the emitted HTML/CSS artifact.
     *
     * @var array<string, array{class: string, tag: string, page_path: string}>
     */
    public array $emittedNodeMetadata = array();

    /**
     * @var array<string, string>
     */
    public array $suppressedVisualNodeIds = array();

    public function __construct(?LayoutGapResolver $layoutGapResolver)
    {
        $this->layoutGapResolver = $layoutGapResolver ?? new LayoutGapResolver();
        $this->nodes = new StaticHtmlNodeEmitter($this);
        $this->semantics = new StaticHtmlNodeSemantics($this);
        $this->assets = new StaticHtmlAssets($this);
        $this->layout = new StaticHtmlLayoutStyles($this);
        $this->links = new StaticHtmlLinks($this);
        $this->text = new StaticHtmlTextRenderer($this);
        $this->fonts = new StaticHtmlFontUsage($this);
        $this->coverage = new StaticHtmlCoverageReport($this);
        $this->geometry = new StaticHtmlGeometryReport($this);
        $this->components = new StaticHtmlComponentCoverage($this);
        $this->responsiveHeaders = new StaticHtmlResponsiveHeaders($this);
        $this->pagePlan = new StaticHtmlPagePlan($this);
        $this->emissionSession = $this->newEmissionSession();
        $this->linkState = $this->emissionSession->linkState();
        $this->pageState = $this->emissionSession->pageState();
    }

    public function fontResolver(): FontResolver
    {
        return $this->fontResolver ??= new FontResolver();
    }

    private function typographyModel(): TypographyModel
    {
        return $this->typographyModel ??= new TypographyModel($this->fontResolver());
    }

    public function designSystemExtractor(): DesignSystemExtractor
    {
        return $this->designSystemExtractor ??= new DesignSystemExtractor($this->fontResolver());
    }

    private function newEmissionSession(): StaticHtmlEmissionSession
    {
        return new StaticHtmlEmissionSession(
            $this->nodeInspector(),
            $this->valueFormatter(),
            $this->typographyModel(),
        );
    }

    public function staticHtmlCssRuleSet(): StaticHtmlCssRuleSet
    {
        return $this->staticHtmlCssRuleSet ??= new StaticHtmlCssRuleSet();
    }

    public function sourceGeometryFlexGapResolver(): SourceGeometryFlexGapResolver
    {
        return $this->sourceGeometryFlexGapResolver ??= new SourceGeometryFlexGapResolver(
            $this->layoutIntentClassifier(),
            fn (array $node, array $parentNode): bool => $this->layout->normalFlexFlowChild($node, $parentNode),
        );
    }

    public function transformDiagnosticsBuilder(): TransformDiagnosticsBuilder
    {
        return $this->transformDiagnosticsBuilder ??= new TransformDiagnosticsBuilder();
    }

    public function staticHtmlEmissionDiagnostics(): StaticHtmlEmissionDiagnostics
    {
        return $this->staticHtmlEmissionDiagnostics ??= new StaticHtmlEmissionDiagnostics();
    }

    public function visualGeometryResolver(): VisualGeometryResolver
    {
        return new VisualGeometryResolver($this->layoutIntentClassifier());
    }

    private function effectOverflowPolicy(): EffectOverflowPolicy
    {
        return $this->effectOverflowPolicy ??= new EffectOverflowPolicy();
    }

    public function clipMaskStyleResolver(): ClipMaskStyleResolver
    {
        return $this->clipMaskStyleResolver ??= new ClipMaskStyleResolver(
            $this->effectOverflowPolicy(),
            fn (array $node): bool => $this->stickyLayoutCoordinator()->containsStickyPrimary($node),
            $this->emissionSession->assetRegistry(),
        );
    }

    public function cssPositioningResolver(): CssPositioningResolver
    {
        return $this->cssPositioningResolver ??= new CssPositioningResolver(
            $this->layoutIntentClassifier(),
            $this->valueFormatter(),
        );
    }

    public function canvasShellResolver(): CanvasShellResolver
    {
        return $this->canvasShellResolver ??= new CanvasShellResolver(
            $this->layoutFrameRoleClassifier(),
            $this->layoutIntentClassifier(),
            fn (array $node): bool => $this->layout->freeformContainerShouldUseFlow($node),
            $this->visualGeometryResolver(),
            $this->breakpointDimensionPolicy(),
        );
    }

    public function positioningStyleResolver(): PositioningStyleResolver
    {
        return $this->positioningStyleResolver ??= new PositioningStyleResolver(
            $this->cssPositioningResolver(),
            $this->canvasShellResolver(),
        );
    }

    public function stickyLayoutCoordinator(): StickyLayoutCoordinator
    {
        return $this->stickyLayoutCoordinator ??= new StickyLayoutCoordinator(
            fn (array $node): array => $this->nodeInspector()->nodeList($node),
            fn (array $node): string => $this->text->textContent($node),
        );
    }

    public function htmlArtifactAssembler(): HtmlArtifactAssembler
    {
        return $this->htmlArtifactAssembler ??= new HtmlArtifactAssembler(
            fn (string $value): string => $this->valueFormatter()->sanitizeAttribute($value),
        );
    }

    public function breakpointMediaDiffBuilder(): BreakpointMediaDiffBuilder
    {
        return $this->breakpointMediaDiffBuilder ??= new BreakpointMediaDiffBuilder(
            $this->stickyLayoutCoordinator(),
            $this->nodeInspector(),
            $this->visualGeometryResolver(),
            $this->emissionSession->vectorSvgRenderer(),
            fn (array $node, string $type, ?array $parentNode, ?array $grandParentNode): array => $this->layout->styleDeclarations($node, $type, $parentNode, $grandParentNode),
            $this->valueFormatter(),
            null,
            $this->breakpointDimensionPolicy(),
        );
    }

    public function breakpointDimensionPolicy(): BreakpointDimensionPolicy
    {
        return $this->breakpointDimensionPolicy ??= new BreakpointDimensionPolicy($this->valueFormatter());
    }

    public function localBorderShellClusterResolver(): LocalBorderShellClusterResolver
    {
        return $this->localBorderShellClusterResolver ??= new LocalBorderShellClusterResolver();
    }

    public function layoutIntentClassifier(): LayoutIntentClassifier
    {
        return $this->layoutIntentClassifier ??= new LayoutIntentClassifier($this->emissionSession->assetRegistry()->index());
    }

    public function nodeInspector(): StaticHtmlNodeInspector
    {
        return $this->nodeInspector ??= new StaticHtmlNodeInspector();
    }

    public function valueFormatter(): StaticHtmlValueFormatter
    {
        return $this->valueFormatter ??= new StaticHtmlValueFormatter();
    }

    public function layoutFrameRoleClassifier(): LayoutFrameRoleClassifier
    {
        return $this->layoutFrameRoleClassifier ??= new LayoutFrameRoleClassifier();
    }

    public function staticHtmlSemanticClassifier(): StaticHtmlSemanticClassifier
    {
        return $this->staticHtmlSemanticClassifier ??= new StaticHtmlSemanticClassifier(
            $this->layoutIntentClassifier(),
            $this->nodeInspector(),
            array(
                'textContent' => fn (array $node, ?array $parentNode = null): string => $this->text->textContent($node, $parentNode),
                'backgroundColor' => fn (array $node): ?string => $this->emissionSession->vectorEvidence()->backgroundColor($node),
                'hasStrokePaint' => fn (array $node): bool => $this->assets->hasStrokePaint($node),
                'nodeAssetPath' => fn (array $node): ?string => $this->emissionSession->assetRegistry()->resolveAndMarkNode($node),
                'listItemIds' => fn (array $container): array => $this->semantics->listItemIds($container),
                'listLooksOrdered' => fn (array $container): bool => $this->layoutIntentClassifier()->semanticListLooksOrdered($container),
                'headingLevel' => fn (array $node, string $lowerName, int $depth, ?array $parentNode = null): ?string => $this->semantics->headingLevel($node, $lowerName, $depth, $parentNode),
                'sanitizeAttribute' => fn (string $value): string => $this->valueFormatter()->sanitizeAttribute($value),
            )
        );
    }

    public function invalidateSemanticClassifier(): void
    {
        $this->staticHtmlSemanticClassifier = null;
    }

    /**
     * Reset state whose lifetime is one public emission call.
     *
     * @param array<string, mixed> $options
     */
    public function beginEmission(array $options): void
    {
        $this->emissionSession = $this->newEmissionSession();
        $this->linkState = $this->emissionSession->linkState();
        $this->pageState = $this->emissionSession->pageState();
        $this->clipMaskStyleResolver = null;
        $this->breakpointMediaDiffBuilder = null;
        $this->renderTextGlyphPaths = true === ($options['render_text_glyph_paths'] ?? false);
        $this->assets->resetGeneratedAssets();
        $this->staticHtmlCssRuleSet()->resetReadableNames();
        $this->emittedNodeMetadata = array();
        $this->suppressedVisualNodeIds = array();
        $this->assets->useArchiveAssetContentResolver(is_callable($options['archive_asset_content_resolver'] ?? null) ? $options['archive_asset_content_resolver'] : null);
        $this->breakpointMediaDiffBuilder()->resetDecisionTraces();
        $this->stickyLayoutCoordinator()->reset();
        $this->cssPositioningResolver = null;
        $this->layoutIntentClassifier = null;
        $this->sourceGeometryFlexGapResolver = null;
        $this->canvasShellResolver = null;
        $this->positioningStyleResolver = null;
        $this->staticHtmlSemanticClassifier = null;
    }
}
