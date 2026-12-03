<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Emits static HTML artifacts from a normalized scenegraph.
 */
final class StaticHtmlEmitter
{
    private StaticHtmlRenderContext $context;

    public function __construct(?LayoutGapResolver $layoutGapResolver = null)
    {
        $this->context = new StaticHtmlRenderContext($layoutGapResolver);
    }

    public function __clone(): void
    {
        // A cloned emitter must not share mutable render state with the original.
        $this->context = new StaticHtmlRenderContext($this->context->layoutGapResolver);
    }

    /**
     * Prepare state whose lifetime is one emitted HTML page.
     *
     * @param array<int, mixed> $nodes
     */
    private function beginPage(array $nodes, string $path, string $templateType, string $templateSlug, int $sectionDepth): void
    {
        $this->context->pageState->reset($path, $templateType, $templateSlug, $sectionDepth);
        $this->context->semantics->prepareHeadingRanking($nodes);
        $this->context->links->prepareHeadingAnchors($nodes);
    }

    /**
     * Set up artifact-wide state shared by single-page and site emission.
     *
     * @param array<string, mixed> $scenegraph
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function prepareArtifactEmission(array $scenegraph, array $options, array $roots): array
    {
        $diagnostics = array();
        $designSystem = $this->context->designSystemExtractor()->extract($scenegraph);
        $this->context->emissionSession->typographyState()->replace(is_array($designSystem['type_token_map'] ?? null) ? $designSystem['type_token_map'] : array());
        $assetFiles = $this->context->assets->normalizeAssets($scenegraph['assets'] ?? array(), $diagnostics, $roots);

        return array(
            'diagnostics'         => $diagnostics,
            'asset_files'         => $assetFiles,
            'css_rules'           => $this->context->htmlArtifactAssembler()->baseCssRules($this->context->renderTextGlyphPaths),
            'operator_font_css'   => $this->context->fonts->fontCss($options),
            'family_overrides'    => $this->context->fonts->fontFamilyOverrides($options),
            'design_system'       => $designSystem,
        );
    }

    /**
     * Emit one HTML document root. Both public entrypoints use this so page
     * state cannot leak between site pages or diverge from single-page output.
     *
     * @param array<int, mixed> $nodes
     * @param array<int, string> $cssRules
     * @param array<int, array<string, mixed>> $diagnostics
     * @param array<int, array<string, mixed>> $nodeStyleDiagnostics
     * @param array<string, mixed> $options
     * @return array{body: string, content: string}
     */
    private function emitPageDocument(array $nodes, string $path, string $documentTitle, string $metadataTitle, string $templateType, string $templateSlug, int $sectionDepth, array &$cssRules, array &$diagnostics, array &$nodeStyleDiagnostics, array $options): array
    {
        $this->beginPage($nodes, $path, $templateType, $templateSlug, $sectionDepth);
        $body = $this->context->nodes->emitPageBody($nodes, $cssRules, $diagnostics, $nodeStyleDiagnostics);

        return $this->assemblePageDocument($body, $path, $documentTitle, $metadataTitle, $options);
    }

    /**
     * @return array{body: string, content: string}
     */
    private function assemblePageDocument(string $body, string $path, string $documentTitle, string $metadataTitle, array $options): array
    {
        return array(
            'body'    => $body,
            'content' => $this->context->htmlArtifactAssembler()->htmlDocument($documentTitle, $this->stylesheetHref($path), $body, $this->headMetadata($options, $path, $metadataTitle, $this->context->pageState->templateType, $this->context->pageState->templateSlug)),
        );
    }

    /**
     * Apply shared CSS, resolve fonts, append assets, and build diagnostics.
     *
     * @param array<string, mixed> $scenegraph
     * @param array<string, mixed> $options
     * @param array<string, mixed> $emission
     * @return array<string, mixed>
     */
    private function finalizeArtifactEmission(array $scenegraph, array $options, array $emission): array
    {
        $assetFiles = array_merge($this->context->emissionSession->assetRegistry()->referencedFiles($emission['asset_files']), array_values($this->context->assets->generatedAssetFiles()));
        $shared = ! empty($emission['styles_precompacted'])
            ? array('rules' => $emission['css_rules'], 'class_map' => array())
            : $this->context->staticHtmlCssRuleSet()->applySharedStyleClasses($emission['css_rules'], $emission['complete_shared_styles']);
        $cssRules = $shared['rules'];
        $files = $emission['files'];
        if ( ! empty($shared['class_map']) ) {
            foreach ( $files as $fileIndex => $file ) {
                if ( 'text/html' === ($file['mime_type'] ?? '') && isset($file['content']) ) {
                    $files[$fileIndex]['content'] = $this->context->staticHtmlCssRuleSet()->applySharedClassMapToHtml((string) $file['content'], $shared['class_map']);
                }
            }
        }

        $htmlForFontUsage = $emission['html_for_font_usage'] ?? $this->context->htmlArtifactAssembler()->htmlFilesContent($files);
        if ( ! empty($shared['class_map']) && isset($emission['html_for_font_usage']) ) {
            $htmlForFontUsage = $this->context->staticHtmlCssRuleSet()->applySharedClassMapToHtml($htmlForFontUsage, $shared['class_map']);
        }
        $transformHtml = null;
        if ( isset($emission['transform_html']) ) {
            $transformHtml = (string) $emission['transform_html'];
            if ( ! empty($shared['class_map']) ) {
                $transformHtml = $this->context->staticHtmlCssRuleSet()->applySharedClassMapToHtml($transformHtml, $shared['class_map']);
            }
        }
        $cssWithoutFontCss = $this->context->htmlArtifactAssembler()->stylesheet('', (string) $emission['design_system']['css'], $cssRules, $emission['media_blocks'], $emission['site_stylesheet']);
        $fontUsage = $this->context->fonts->fontUsage($emission['node_style_diagnostics'], $cssWithoutFontCss, $htmlForFontUsage);
        $fontFamilies = array_column($fontUsage, 'family');
        $fontResolution = $this->context->fontResolver()->resolve($fontUsage, $emission['operator_font_css'], $emission['family_overrides']);
        $css = $this->context->htmlArtifactAssembler()->stylesheet((string) $fontResolution['css'], (string) $emission['design_system']['css'], $cssRules, $emission['media_blocks'], $emission['site_stylesheet']);
        $diagnostics = $emission['diagnostics'];
        foreach ( $this->context->coverage->designSystemDiagnostics($emission['design_system']) as $diagnostic ) {
            $diagnostics[] = $diagnostic;
        }
        $files[] = array('path' => 'style.css', 'role' => 'stylesheet', 'mime_type' => 'text/css', 'content' => $css);
        foreach ( $assetFiles as $assetFile ) {
            $files[] = $assetFile;
        }
        if ( $emission['inline_css'] ) {
            $files = (new InlineCssFileInjector())->inject($files, $css);
        }
        if ( null === $transformHtml ) {
            $transformHtml = $this->context->htmlArtifactAssembler()->htmlFilesContent($files);
        }

        $visualNodeMap = $this->context->coverage->visualNodeMap($emission['rendered_nodes']);
        $transformDiagnostics = $this->context->coverage->transformDiagnostics($emission['rendered_nodes'], $visualNodeMap, $assetFiles, $fontFamilies, $fontUsage, $fontResolution, $css, array_merge(is_array($scenegraph['diagnostics'] ?? null) ? $scenegraph['diagnostics'] : array(), $diagnostics), $transformHtml, is_array($options['source_loss_evidence'] ?? null) ? $options['source_loss_evidence'] : array());
        foreach ( $this->context->fonts->unresolvedSourceFontDiagnostics($fontResolution) as $diagnostic ) {
            $diagnostics[] = $diagnostic;
        }

        return array('diagnostics' => $diagnostics, 'files' => $files, 'asset_files' => $assetFiles, 'font_families' => $fontFamilies, 'font_usage' => $fontUsage, 'font_resolution' => $fontResolution, 'visual_node_map' => $visualNodeMap, 'transform_diagnostics' => $transformDiagnostics, 'design_system' => $emission['design_system'], 'css' => $css);
    }

    /**
     * @param array<string, mixed> $scenegraph Normalized Figma scenegraph.
     * @param array<string, mixed> $options Transformation options.
     * @return array<string, mixed>
     */
    public function emit(array $scenegraph, array $options = array()): array
    {
        $this->context->beginEmission($options);
        $this->context->linkState->resetForSinglePage($this->context->links->normalizeLinkTargetPaths($options));
        $title = $this->context->valueFormatter()->sanitizeText((string) ($scenegraph['name'] ?? 'Figma Site'));
        $nodes = $this->context->nodeInspector()->nodeList($scenegraph);
        $pagePath = (string) ($options['static_site_page_path'] ?? 'index.html');
        $this->context->stickyLayoutCoordinator()->detectStickyGhostCandidates($nodes);
        $templateType = is_scalar($options['static_site_template_type'] ?? null) ? (string) $options['static_site_template_type'] : '';
        $templateSlug = is_scalar($options['static_site_template_slug'] ?? null) ? (string) $options['static_site_template_slug'] : $this->templateSlugFromPath($pagePath);
        $emission = $this->prepareArtifactEmission($scenegraph, $options, $nodes);
        $diagnostics = $emission['diagnostics'];
        $nodeStyleDiagnostics = array();
        $page = $this->emitPageDocument($nodes, $pagePath, $title, html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $templateType, $templateSlug, $this->context->semantics->sectionDepthFor($nodes), $emission['css_rules'], $diagnostics, $nodeStyleDiagnostics, $options);
        $emission['diagnostics'] = $diagnostics;
        $emission['node_style_diagnostics'] = $nodeStyleDiagnostics;
        $emission['rendered_nodes'] = $nodes;
        $emission['files'] = array(array('path' => 'index.html', 'role' => 'entrypoint', 'mime_type' => 'text/html', 'content' => $page['content']));
        $emission['html_for_font_usage'] = $page['body'];
        $emission['transform_html'] = $page['body'];
        $emission['media_blocks'] = $this->desktopOnlyFallbackMediaBlocks($scenegraph, $nodes);
        $emission['complete_shared_styles'] = false;
        $emission['site_stylesheet'] = false;
        $emission['inline_css'] = false !== ($options['inline_css'] ?? true);
        $result = $this->finalizeArtifactEmission($scenegraph, $options, $emission);

        return array(
            'status'        => 'success',
            'diagnostics'   => $result['diagnostics'],
            'files'         => $result['files'],
            'assets'        => $this->context->assets->assetReport($result['asset_files']),
            'source_report' => array(
                'name'                         => $title,
                'node_count'                   => $this->context->pagePlan->countNodes($nodes),
                'schema'                       => $scenegraph['schema'] ?? null,
                'node_style_diagnostic_count'  => count($nodeStyleDiagnostics),
                'node_style_mismatch_count'    => $this->context->fonts->countNodeStyleMismatches($nodeStyleDiagnostics),
                'node_style_diagnostics'       => $nodeStyleDiagnostics,
                'visual_node_count'            => count($result['visual_node_map']),
                'visual_node_map'              => $result['visual_node_map'],
                'font_families'                => $result['font_families'],
                'font_usage'                   => $result['font_usage'],
                'font_css_supplied'            => (bool) $result['font_resolution']['operator_supplied'],
                'render_text_glyph_paths'      => $this->context->renderTextGlyphPaths,
                'design_system'                => array(
                    'coverage'                  => $result['design_system']['coverage'],
                    'frame_names'               => $result['design_system']['frame_names'],
                    'type_token_map'            => $result['design_system']['type_token_map'] ?? array(),
                    'materialized_node_classes' => $result['design_system']['materialized_node_classes'] ?? array(),
                ),
                'transform_diagnostics'        => $result['transform_diagnostics'],
            ),
            'metrics'       => array(
                'node_count'  => $this->context->pagePlan->countNodes($nodes),
                'asset_count' => count($result['asset_files']),
            ),
        );
    }

    /**
     * @param array<string, mixed> $scenegraph
     * @param array<int, mixed> $nodes
     * @return array<int, string>
     */
    private function desktopOnlyFallbackMediaBlocks(array $scenegraph, array $nodes): array
    {
        $blocks = array();
        $nodeMap = $this->context->pagePlan->nodeMap($scenegraph);
        foreach ( $nodes as $node ) {
            if ( ! is_array($node) ) {
                continue;
            }

            $viewportWidth = $this->context->nodeInspector()->boxValue($node, 'width');
            $blocks = array_merge($blocks, $this->context->breakpointMediaDiffBuilder()->buildMediaBlocks(array(
                'variants' => array(
                    array(
                        'frame_id'       => is_scalar($node['id'] ?? null) ? (string) $node['id'] : '',
                        'viewport_width' => $viewportWidth,
                        'primary'        => true,
                    ),
                ),
            ), $node, $nodeMap));
        }

        return array_values(array_unique($blocks));
    }

    /**
     * @param array<string, mixed> $scenegraph Normalized Figma scenegraph.
     * @param array<string, mixed> $pagePlan Planned pages with frame_id, name, path, and entrypoint.
     * @param array<string, mixed> $options Transformation options.
     * @return array<string, mixed>
     */
    public function emitSite(array $scenegraph, array $pagePlan, array $options = array()): array
    {
        $this->context->beginEmission($options);
        $implicitRoutePagePlan = is_array($options['implicit_route_page_plan'] ?? null) ? $options['implicit_route_page_plan'] : $pagePlan;
        $implicitRouteData = $this->context->links->implicitRouteDataFromPagePlan($implicitRoutePagePlan, $scenegraph);
        $this->context->linkState->resetForSite(
            $this->context->links->siteLinkTargetPaths($pagePlan, $scenegraph, $options),
            $this->context->links->entrypointPathFromPagePlan($implicitRoutePagePlan),
            $implicitRouteData['paths'],
            $implicitRouteData['targets']
        );
        $title = $this->context->valueFormatter()->sanitizeText((string) ($scenegraph['name'] ?? 'Figma Site'));
        $nodeStyleDiagnostics = array();
        $nodeMap = $this->context->pagePlan->nodeMap($scenegraph);
        $files = array();
        $pages = array();
        $renderedNodes = array();
        $seenPaths = array();
        $mediaBlocks = array();
        $plannedPages = $this->context->pagePlan->plannedPages($pagePlan);
        $pageDesignSystemCss = array();
        $pageEmissionReports = array();

        $stickyDetectionRoots = array();
        foreach ( $plannedPages as $page ) {
            if ( ! is_array($page) ) {
                continue;
            }

            $frameIds = array();
            $frameId = isset($page['frame_id']) && is_scalar($page['frame_id']) ? (string) $page['frame_id'] : '';
            if ( '' !== $frameId ) {
                $frameIds[] = $frameId;
            }
            foreach ( is_array($page['variants'] ?? null) ? $page['variants'] : array() as $variant ) {
                if ( is_array($variant) && isset($variant['frame_id']) && is_scalar($variant['frame_id']) ) {
                    $frameIds[] = (string) $variant['frame_id'];
                }
            }

            foreach ( array_values(array_unique($frameIds)) as $candidateFrameId ) {
                if ( isset($nodeMap[$candidateFrameId]) && is_array($nodeMap[$candidateFrameId]) ) {
                    $stickyDetectionRoots[] = $nodeMap[$candidateFrameId];
                }
            }
        }
        $emission = $this->prepareArtifactEmission($scenegraph, $options, $stickyDetectionRoots);
        $diagnostics = $emission['diagnostics'];
        $this->context->stickyLayoutCoordinator()->detectStickyGhostCandidates($stickyDetectionRoots);

        foreach ( $plannedPages as $index => $page ) {
            if ( ! is_array($page) ) {
                continue;
            }

            $frameId = (string) ($page['frame_id'] ?? '');
            $frameNode = '' !== $frameId && isset($nodeMap[$frameId]) ? $nodeMap[$frameId] : null;
            if ( null === $frameNode ) {
                $diagnostics[] = array(
                    'severity' => 'warning',
                    'code'     => 'planned_page_frame_missing',
                    'message'  => 'Planned page frame was not found in the scenegraph.',
                    'frame_id' => $frameId,
                );
                continue;
            }

            $pageName = (string) ($page['name'] ?? $frameNode['name'] ?? 'Page');
            $path = $this->context->pagePlan->pagePath($page, $pageName, $index);
            if ( isset($seenPaths[$path]) ) {
                $diagnostics[] = array(
                    'severity' => 'warning',
                    'code'     => 'duplicate_page_path_omitted',
                    'message'  => 'Planned page path duplicates an earlier page and was omitted.',
                    'path'     => $path,
                    'frame_id' => $frameId,
                );
                continue;
            }
            $seenPaths[$path] = true;

            $pageDesignSystem = $emission['design_system'];
            if ( count($plannedPages) > 1 ) {
                $pageScenegraph = $scenegraph;
                $pageScenegraph['nodes'] = array($frameNode);
                $pageDesignSystem = $this->context->designSystemExtractor()->extract($pageScenegraph);
                $this->context->emissionSession->typographyState()->replace(is_array($pageDesignSystem['type_token_map'] ?? null) ? $pageDesignSystem['type_token_map'] : array());
                $rootClass = 'figma-node-' . $this->context->valueFormatter()->slug($frameId . '-' . $pageName);
                $pageDesignSystemCss[] = (string) preg_replace('/(^|\n):root\{/m', '$1.' . $rootClass . '{', (string) ($pageDesignSystem['css'] ?? ''));
            }

            $pageCssRuleOffset = count($emission['css_rules']);
            $pageDiagnosticOffset = count($diagnostics);
            $pageStyleDiagnosticOffset = count($nodeStyleDiagnostics);
            $pageDecisionTraceOffset = $this->context->emissionSession->decisionTraceState()->count();
            $pageResponsiveTraceOffset = count($this->context->breakpointMediaDiffBuilder()->decisionTraces());
            $pageLinkDiagnosticsBefore = $this->context->linkState->diagnostics();
            $this->context->responsiveHeaders->responsiveHeaderVariantProjections = $this->context->responsiveHeaders->responsiveHeaderVariantProjections($frameNode, $page, $nodeMap);
            $pageDocument = $this->emitPageDocument(array($frameNode), $path, $this->context->valueFormatter()->sanitizeText($pageName), $pageName, is_scalar($page['page_type'] ?? null) ? (string) $page['page_type'] : '', is_scalar($page['slug'] ?? null) ? (string) $page['slug'] : $this->templateSlugFromPath($path), 1, $emission['css_rules'], $diagnostics, $nodeStyleDiagnostics, $options);
            $pageRules = array_splice($emission['css_rules'], $pageCssRuleOffset);
            $pageSharedStyles = $this->context->staticHtmlCssRuleSet()->applySharedStyleClasses($pageRules, true);
            array_push($emission['css_rules'], ...$pageSharedStyles['rules']);
            if ( ! empty($pageSharedStyles['class_map']) ) {
                $pageDocument['body'] = $this->context->staticHtmlCssRuleSet()->applySharedClassMapToHtml($pageDocument['body'], $pageSharedStyles['class_map']);
                $pageDocument['content'] = $this->context->staticHtmlCssRuleSet()->applySharedClassMapToHtml($pageDocument['content'], $pageSharedStyles['class_map']);
            }
            $body = $pageDocument['body'];
            $pageEmissionReports[$path] = array(
                'body' => $body,
                'css_rules' => $pageSharedStyles['rules'],
                'design_system_css' => (string) ($pageDesignSystem['css'] ?? ''),
                'node_style_diagnostics' => array_slice($nodeStyleDiagnostics, $pageStyleDiagnosticOffset),
                'diagnostics' => array_merge(array_slice($diagnostics, $pageDiagnosticOffset), $this->context->coverage->designSystemDiagnostics($pageDesignSystem)),
            );
            $files[] = array(
                'path'      => $path,
                'role'      => true === ($page['entrypoint'] ?? false) ? 'entrypoint' : 'document',
                'mime_type' => 'text/html',
                'content'   => $pageDocument['content'],
            );
            $canonicalTemplatePath = $this->canonicalTemplatePath($this->context->pageState->templateType);
            $templateAliases = array();
            if ( '' !== $canonicalTemplatePath && $canonicalTemplatePath !== $path && ! isset($seenPaths[$canonicalTemplatePath]) ) {
                $templateAliases[] = $canonicalTemplatePath;
                $seenPaths[$canonicalTemplatePath] = true;
                $files[] = array(
                    'path'      => $canonicalTemplatePath,
                    'role'      => 'template-alias',
                    'mime_type' => 'text/html',
                    'content'   => $this->context->htmlArtifactAssembler()->htmlDocument($this->context->valueFormatter()->sanitizeText($pageName), $this->stylesheetHref($canonicalTemplatePath), $body, $this->headMetadata($options, $canonicalTemplatePath, $pageName, $this->context->pageState->templateType, $this->templateSlugFromPath($canonicalTemplatePath))),
                );
            }
            $renderedNodes[] = $frameNode;

            $pageMediaBlocks = $this->context->breakpointMediaDiffBuilder()->buildMediaBlocks($page, $frameNode, $nodeMap);
            $pageEmissionReports[$path]['media_blocks'] = $pageMediaBlocks;
            $pageEmissionReports[$path]['decision_traces'] = array_merge(
                $this->context->emissionSession->decisionTraceState()->slice($pageDecisionTraceOffset),
                array_slice($this->context->breakpointMediaDiffBuilder()->decisionTraces(), $pageResponsiveTraceOffset)
            );
            $pageEmissionReports[$path]['links'] = $this->context->links->linkDiagnosticsDelta($pageLinkDiagnosticsBefore, $this->context->linkState->diagnostics());
            foreach ( $pageMediaBlocks as $mediaBlock ) {
                $mediaBlocks[] = $mediaBlock;
            }
            foreach ( $this->context->responsiveHeaders->responsiveHeaderVariantProjectionRules() as $rule ) {
                $mediaBlocks[] = $rule;
            }
            $this->context->responsiveHeaders->responsiveHeaderVariantProjections = array();

            $pages[] = array(
                'frame_id'   => $frameId,
                'name'       => $pageName,
                'path'       => $path,
                'entrypoint' => true === ($page['entrypoint'] ?? false),
                'page_type'  => $this->context->pageState->templateType,
                'slug'       => $this->context->pageState->templateSlug,
                'canonical_template_path' => '' !== $canonicalTemplatePath ? $canonicalTemplatePath : null,
                'template_aliases' => $templateAliases,
                'node_count' => $this->context->pagePlan->countNodes(array($frameNode)),
            );
        }

        if ( empty($files) ) {
            $fallbackNodes = $this->context->nodeInspector()->nodeList($scenegraph);
            $this->beginPage($fallbackNodes, 'index.html', '', 'index', $this->context->semantics->sectionDepthFor($fallbackNodes));
            foreach ( $fallbackNodes as $node ) {
                if ( ! is_array($node) ) {
                    continue;
                }
                $body = $this->context->nodes->emitPageBody(array($node), $emission['css_rules'], $diagnostics, $nodeStyleDiagnostics);
                $pageDocument = $this->assemblePageDocument($body, 'index.html', $title, html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $options);
                $files[] = array(
                    'path'      => 'index.html',
                    'role'      => 'entrypoint',
                    'mime_type' => 'text/html',
                    'content'   => $pageDocument['content'],
                );
                $renderedNodes[] = $node;
            }
        }

        $emission['diagnostics'] = $diagnostics;
        $emission['node_style_diagnostics'] = $nodeStyleDiagnostics;
        $emission['rendered_nodes'] = $renderedNodes;
        $emission['files'] = $files;
        $emission['media_blocks'] = $mediaBlocks;
        if ( count($plannedPages) > 1 ) {
            $emission['design_system']['css'] = implode("\n", array_filter($pageDesignSystemCss, static fn (string $css): bool => '' !== $css));
        }
        $emission['complete_shared_styles'] = false;
        $emission['styles_precompacted'] = true;
        $emission['site_stylesheet'] = true;
        $emission['inline_css'] = true === ($options['inline_css'] ?? false);
        $result = $this->finalizeArtifactEmission($scenegraph, $options, $emission);
        foreach ( $pages as $pageIndex => $page ) {
            $path = is_array($page) && isset($page['path']) && is_scalar($page['path']) ? (string) $page['path'] : '';
            $pageEmissionReport = is_array($pageEmissionReports[$path] ?? null) ? $pageEmissionReports[$path] : array();
            $pageCss = $this->context->htmlArtifactAssembler()->stylesheet(
                '',
                (string) ($pageEmissionReport['design_system_css'] ?? ''),
                is_array($pageEmissionReport['css_rules'] ?? null) ? $pageEmissionReport['css_rules'] : array(),
                is_array($pageEmissionReport['media_blocks'] ?? null) ? $pageEmissionReport['media_blocks'] : array(),
                true
            );
            $pageFontUsage = $this->context->fonts->fontUsage(
                is_array($pageEmissionReport['node_style_diagnostics'] ?? null) ? $pageEmissionReport['node_style_diagnostics'] : array(),
                $pageCss,
                (string) ($pageEmissionReport['body'] ?? '')
            );
            $pageFontResolution = $this->context->fontResolver()->resolve($pageFontUsage, (string) $emission['operator_font_css'], is_array($emission['family_overrides'] ?? null) ? $emission['family_overrides'] : array());
            $pageDiagnostics = array_merge(
                is_array($scenegraph['diagnostics'] ?? null) ? $scenegraph['diagnostics'] : array(),
                is_array($pageEmissionReport['diagnostics'] ?? null) ? $pageEmissionReport['diagnostics'] : array(),
                $this->context->fonts->unresolvedSourceFontDiagnostics($pageFontResolution)
            );
            $frameId = isset($page['frame_id']) && is_scalar($page['frame_id']) ? (string) $page['frame_id'] : '';
            $pageNodes = '' !== $frameId && isset($nodeMap[$frameId]) && is_array($nodeMap[$frameId]) ? array($nodeMap[$frameId]) : array();
            $pageVisualNodeMap = array_values(array_filter(
                $result['visual_node_map'],
                static fn (mixed $node): bool => is_array($node) && $path === (string) ($node['page_path'] ?? '')
            ));
            $pageAssetFiles = array_values(array_filter(
                $result['asset_files'],
                static function (mixed $file) use ($pageEmissionReport, $pageCss): bool {
                    if ( ! is_array($file) || ! isset($file['path']) || ! is_scalar($file['path']) ) {
                        return false;
                    }
                    $path = (string) $file['path'];
                    return '' !== $path && (str_contains((string) ($pageEmissionReport['body'] ?? ''), $path) || str_contains($pageCss, $path));
                }
            ));
            $pages[$pageIndex]['font_families'] = array_column($pageFontUsage, 'family');
            $pages[$pageIndex]['font_usage'] = $pageFontUsage;
            $pages[$pageIndex]['font_css_supplied'] = (bool) ($pageFontResolution['operator_supplied'] ?? false);
            $pages[$pageIndex]['transform_diagnostics'] = $this->context->coverage->transformDiagnostics(
                $pageNodes,
                $pageVisualNodeMap,
                $pageAssetFiles,
                $pages[$pageIndex]['font_families'],
                $pageFontUsage,
                $pageFontResolution,
                $pageCss,
                $pageDiagnostics,
                (string) ($pageEmissionReport['body'] ?? ''),
                is_array($options['source_loss_evidence'] ?? null) ? $options['source_loss_evidence'] : array(),
                is_array($pageEmissionReport['decision_traces'] ?? null) ? $pageEmissionReport['decision_traces'] : array(),
                is_array($pageEmissionReport['links'] ?? null) ? $pageEmissionReport['links'] : array()
            );
            $pages[$pageIndex]['diagnostic_codes'] = $this->context->coverage->diagnosticCodeCounts($pageDiagnostics);
        }

        return array(
            'status'        => 'success',
            'diagnostics'   => $result['diagnostics'],
            'files'         => $result['files'],
            'assets'        => $this->context->assets->assetReport($result['asset_files']),
            'source_report' => array(
                'name'                         => $title,
                'node_count'                   => $this->context->pagePlan->countNodes($renderedNodes),
                'schema'                       => $scenegraph['schema'] ?? null,
                'pages'                        => $pages,
                'node_style_diagnostic_count'  => count($nodeStyleDiagnostics),
                'node_style_mismatch_count'    => $this->context->fonts->countNodeStyleMismatches($nodeStyleDiagnostics),
                'node_style_diagnostics'       => $nodeStyleDiagnostics,
                'visual_node_count'            => count($result['visual_node_map']),
                'visual_node_map'              => $result['visual_node_map'],
                'font_families'                => $result['font_families'],
                'font_usage'                   => $result['font_usage'],
                'font_css_supplied'            => (bool) $result['font_resolution']['operator_supplied'],
                'render_text_glyph_paths'      => $this->context->renderTextGlyphPaths,
                'design_system'                => array(
                    'coverage'                  => $result['design_system']['coverage'],
                    'frame_names'               => $result['design_system']['frame_names'],
                    'type_token_map'            => $result['design_system']['type_token_map'] ?? array(),
                    'materialized_node_classes' => $result['design_system']['materialized_node_classes'] ?? array(),
                ),
                'transform_diagnostics'        => $result['transform_diagnostics'],
            ),
            'metrics'       => array(
                'node_count'  => $this->context->pagePlan->countNodes($renderedNodes),
                'asset_count' => count($result['asset_files']),
                'page_count'  => count($pages),
            ),
        );
    }

    private function stylesheetHref(string $pagePath): string
    {
        $directory = trim(dirname($pagePath), '.');
        if ( '' === $directory || '/' === $directory ) {
            return 'style.css';
        }

        $depth = count(array_filter(explode('/', trim($directory, '/')), static fn (string $part): bool => '' !== $part));
        return str_repeat('../', $depth) . 'style.css';
    }

    private function templateSlugFromPath(string $pagePath): string
    {
        $base = basename(str_replace('\\', '/', $pagePath));
        $slug = preg_replace('/\.html?$/i', '', $base) ?? $base;
        $slug = trim($slug);

        return '' === $slug ? 'index' : $slug;
    }

    private function canonicalTemplatePath(string $templateType): string
    {
        return match ( $templateType ) {
            'single' => 'single.html',
            'archive' => 'archive.html',
            '404' => '404.html',
            default => '',
        };
    }

    /**
     * Build deterministic production head metadata from explicit transform inputs.
     * No descriptions or social text are inferred from visual copy.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function headMetadata(array $options, string $pagePath, string $title, string $templateType = '', string $templateSlug = ''): array
    {
        $global = is_array($options['site_metadata'] ?? null) ? $options['site_metadata'] : array();
        $pages = is_array($options['page_metadata'] ?? null) ? $options['page_metadata'] : array();
        $page = is_array($pages[$pagePath] ?? null) ? $pages[$pagePath] : array();
        $metadata = array_merge($global, $page);

        $canonicalUrl = $this->metadataString($metadata, 'canonical_url');
        if ( null === $canonicalUrl ) {
            $siteUrl = $this->metadataString($options, 'site_url');
            if ( null !== $siteUrl ) {
                $canonicalUrl = $this->canonicalUrlForPage($siteUrl, $pagePath);
            }
        }

        $description = $this->metadataString($metadata, 'description');
        $ogTitle = $this->metadataString($metadata, 'og_title');
        $twitterTitle = $this->metadataString($metadata, 'twitter_title');
        $ogDescription = $this->metadataString($metadata, 'og_description');
        $twitterDescription = $this->metadataString($metadata, 'twitter_description');

        return array_filter(array(
            'page_path' => $pagePath,
            'template_type' => $templateType,
            'template_slug' => $templateSlug,
            'description' => $description,
            'canonical_url' => $canonicalUrl,
            'favicon_href' => $this->metadataString($metadata, 'favicon_href'),
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'og_image' => $this->metadataString($metadata, 'og_image'),
            'twitter_card' => $this->metadataString($metadata, 'twitter_card'),
            'twitter_title' => $twitterTitle,
            'twitter_description' => $twitterDescription,
            'twitter_image' => $this->metadataString($metadata, 'twitter_image'),
        ), static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    private function canonicalUrlForPage(string $siteUrl, string $pagePath): string
    {
        $base = rtrim($siteUrl, '/');
        $path = trim(str_replace('\\', '/', $pagePath), '/');
        if ( '' === $path || 'index.html' === $path ) {
            return $base . '/';
        }

        return $base . '/' . $path;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function metadataString(array $values, string $key): ?string
    {
        if ( ! isset($values[$key]) || ! is_scalar($values[$key]) ) {
            return null;
        }

        $value = trim((string) $values[$key]);
        return '' === $value ? null : $value;
    }
}
