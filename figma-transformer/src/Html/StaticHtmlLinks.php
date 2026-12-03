<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Plans link targets and emits explicit, inferred, and table-of-contents links.
 *
 * @internal
 */
final class StaticHtmlLinks
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /** @param array<string, mixed> $node */
    public function nodeIntroducesLinkContext(array $node, ?array $parentNode, bool $insideLink): bool
    {
        return ! $insideLink && $this->nodeWouldWrapWithLink($node, $parentNode);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, array<string, mixed>> $diagnostics
     */
    public function wrapComposedElementWithLink(array $node, string $element, array &$diagnostics, ?array $parentNode, bool $insideLink): string
    {
        return $this->wrapWithLink($node, $element, $diagnostics, $this->context->staticHtmlSemanticClassifier()->isButtonLike($node), $parentNode, $insideLink);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function subtreeHasLink(array $node): bool
    {
        if ( ! empty($node['figma_link']) ) {
            return true;
        }
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) && $this->subtreeHasLink($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $nodes
     */
    public function prepareHeadingAnchors(array $nodes): void
    {
        $used = array();
        $this->collectHeadingAnchors($nodes, 0, null, false, $used);
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, int> $used
     */
    private function collectHeadingAnchors(array $nodes, int $depth, ?array $parentNode, bool $insideToc, array &$used): void
    {
        foreach ( $nodes as $node ) {
            if ( ! is_array($node) ) {
                continue;
            }

            $isToc = $insideToc || $this->isTocContainer($node);
            if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) && ! $isToc ) {
                $text = $this->normalizedAnchorText($this->context->nodeInspector()->nodePlainText($node));
                $heading = $this->context->semantics->headingLevel($node, strtolower((string) ($node['name'] ?? '')), $depth, $parentNode);
                $nodeId = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
                if ( null !== $heading && '' !== $nodeId && '' !== $text ) {
                    $base = $this->context->valueFormatter()->slug($text);
                    $count = ($used[$base] ?? 0) + 1;
                    $used[$base] = $count;
                    $anchorId = 1 === $count ? $base : $base . '-' . $count;
                    $this->context->pageState->headingAnchorIds[$nodeId] = $anchorId;
                    $this->context->pageState->tocHrefByText[$text] ??= '#' . $anchorId;
                }
            }

            $this->collectHeadingAnchors($this->context->nodeInspector()->nodeList($node), $depth + 1, $node, $isToc, $used);
        }
    }

    public function headingAnchorId(array $node, string $tag): ?string
    {
        if ( ! preg_match('/^h[1-6]$/', $tag) ) {
            return null;
        }

        $nodeId = isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '';
        return '' !== $nodeId && isset($this->context->pageState->headingAnchorIds[$nodeId]) ? $this->context->pageState->headingAnchorIds[$nodeId] : null;
    }

    private function implicitTocHref(array $node): ?string
    {
        $text = $this->normalizedAnchorText($this->context->nodeInspector()->nodePlainText($node));
        return '' !== $text && isset($this->context->pageState->tocHrefByText[$text]) ? $this->context->pageState->tocHrefByText[$text] : null;
    }

    private function normalizedAnchorText(string $text): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $text)));
    }

    private function isTocContainer(array $node): bool
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        if ( str_contains($name, 'table of contents') || preg_match('/\btoc\b/', $name) ) {
            return true;
        }

        return in_array($this->normalizedAnchorText($this->context->nodeInspector()->nodePlainText($node)), array('contents', 'table of contents'), true)
            && 2 <= $this->context->nodeInspector()->textDescendantCount($node);
    }

    public function isTocEntryText(array $node, ?array $parentNode): bool
    {
        if ( null === $parentNode || ! $this->isTocContainer($parentNode) ) {
            return false;
        }

        return ! in_array($this->normalizedAnchorText($this->context->nodeInspector()->nodePlainText($node)), array('contents', 'table of contents'), true);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    public function normalizeLinkTargetPaths(array $options): array
    {
        $map = array();
        $raw = is_array($options['link_target_paths'] ?? null) ? $options['link_target_paths'] : array();
        foreach ( $raw as $nodeId => $path ) {
            if ( is_scalar($nodeId) && is_scalar($path) && '' !== (string) $nodeId && '' !== (string) $path ) {
                $map[(string) $nodeId] = (string) $path;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    public function linkDiagnosticsDelta(array $before, array $after): array
    {
        $delta = array('schema' => (string) ($after['schema'] ?? 'blocks-engine/figma-transformer/link-coverage/v1'));
        foreach ( array('sources_found', 'anchors_emitted', 'url_links', 'node_links', 'toc_links', 'implicit_route_links', 'implicit_route_self_suppressed', 'implicit_route_unresolved', 'unresolved') as $key ) {
            $delta[$key] = max(0, (int) ($after[$key] ?? 0) - (int) ($before[$key] ?? 0));
        }
        // Route discovery describes the site map, not links emitted by this page.
        $delta['route_targets'] = array();
        foreach ( array('implicit_route_unresolved_targets', 'implicit_route_self_suppressed_targets', 'unresolved_targets') as $key ) {
            $beforeValues = is_array($before[$key] ?? null) ? $before[$key] : array();
            $afterValues = is_array($after[$key] ?? null) ? $after[$key] : array();
            $delta[$key] = array_slice($afterValues, count($beforeValues));
        }

        return $delta;
    }

    /**
     * @param array<string, mixed> $pagePlan
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function linkTargetPathsFromPagePlan(array $pagePlan, array $options): array
    {
        $map = $this->normalizeLinkTargetPaths($options);
        foreach ( $this->context->pagePlan->plannedPages($pagePlan) as $index => $page ) {
            if ( ! is_array($page) ) {
                continue;
            }

            $frameId = isset($page['frame_id']) && is_scalar($page['frame_id']) ? (string) $page['frame_id'] : '';
            if ( '' === $frameId || isset($map[$frameId]) ) {
                continue;
            }

            $name = (string) ($page['name'] ?? $frameId);
            $map[$frameId] = $this->context->pagePlan->pagePath($page, $name, is_int($index) ? $index : 0);
        }

        return $map;
    }

    /**
     * Build the complete site route map alongside the page-emission lifecycle.
     * Prototype links can target descendants, while static HTML routes target
     * the page containing that descendant.
     *
     * @param array<string, mixed> $pagePlan
     * @param array<string, mixed> $scenegraph
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    public function siteLinkTargetPaths(array $pagePlan, array $scenegraph, array $options): array
    {
        $explicitPaths = $this->normalizeLinkTargetPaths($options);
        $map = $this->linkTargetPathsFromPagePlan($pagePlan, $options);
        $nodeMap = $this->context->pagePlan->nodeMap($scenegraph);
        foreach ( $this->context->pagePlan->plannedPages($pagePlan) as $index => $page ) {
            if ( ! is_array($page) ) {
                continue;
            }

            $path = $this->context->pagePlan->pagePath($page, (string) ($page['name'] ?? 'Page'), is_int($index) ? $index : 0);
            $frameIds = array((string) ($page['frame_id'] ?? ''));
            foreach ( is_array($page['variants'] ?? null) ? $page['variants'] : array() as $variant ) {
                if ( is_array($variant) ) {
                    $frameIds[] = (string) ($variant['frame_id'] ?? '');
                }
            }
            foreach ( array_values(array_unique(array_filter($frameIds))) as $frameId ) {
                if ( ! isset($explicitPaths[$frameId]) ) {
                    $map[$frameId] = $path;
                }
                if ( isset($nodeMap[$frameId]) && is_array($nodeMap[$frameId]) ) {
                    $this->mapDescendantLinkTargets($nodeMap[$frameId], $path, $map, $explicitPaths);
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, string> $map
     * @param array<string, string> $explicitPaths
     */
    private function mapDescendantLinkTargets(array $node, string $path, array &$map, array $explicitPaths): void
    {
        $rootId = (string) ($node['id'] ?? '');
        $stack = $this->context->nodeInspector()->nodeList($node);
        $visited = '' === $rootId ? array() : array($rootId => true);
        $guard = 0;
        while ( array() !== $stack && $guard < 200000 ) {
            ++$guard;
            $child = array_pop($stack);
            if ( ! is_array($child) ) {
                continue;
            }
            $id = (string) ($child['id'] ?? '');
            if ( '' === $id || isset($visited[$id]) ) {
                continue;
            }
            $visited[$id] = true;
            if ( ! isset($explicitPaths[$id]) ) {
                $map[$id] = $this->descendantLinkTargetPath($path, $child);
            }
            foreach ( $this->context->nodeInspector()->nodeList($child) as $grandchild ) {
                if ( is_array($grandchild) ) {
                    $stack[] = $grandchild;
                }
            }
        }
    }

    /** @param array<string, mixed> $node */
    private function descendantLinkTargetPath(string $path, array $node): string
    {
        if ( 'TEXT' !== strtoupper((string) ($node['type'] ?? '')) ) {
            return $path;
        }
        $name = strtolower((string) ($node['name'] ?? ''));
        $fontSize = isset($node['fontSize']) && is_numeric($node['fontSize']) ? (float) $node['fontSize'] : null;
        if ( (null !== $fontSize && $fontSize < 24.0) || (null === $fontSize && ! str_contains($name, 'heading') && ! str_contains($name, 'title')) ) {
            return $path;
        }
        $text = trim((string) ($node['characters'] ?? $node['text'] ?? $node['name'] ?? ''));
        return '' === $text || str_contains($path, '#') ? $path : $this->linkHrefWithHash($path, $this->context->valueFormatter()->slug($text));
    }

    /** @param array<string, mixed> $pagePlan */
    public function entrypointPathFromPagePlan(array $pagePlan): string
    {
        foreach ( $this->context->pagePlan->plannedPages($pagePlan) as $index => $page ) {
            if ( ! is_array($page) ) {
                continue;
            }
            $name = (string) ($page['name'] ?? 'Page');
            $path = $this->context->pagePlan->pagePath($page, $name, is_int($index) ? $index : 0);
            if ( true === ($page['entrypoint'] ?? false) ) {
                return $path;
            }
        }

        return 'index.html';
    }

    /**
     * @param array<string, mixed> $pagePlan
     * @param array<string, mixed> $scenegraph
     * @return array{paths: array<string, string>, targets: array<string, array{label:string,path:string,confidence:string,evidence:string}>}
     */
    public function implicitRouteDataFromPagePlan(array $pagePlan, array $scenegraph): array
    {
        $routes = array();
        $targets = array();
        $nodeMap = $this->context->pagePlan->nodeMap($scenegraph);

        foreach ( $this->context->pagePlan->plannedPages($pagePlan) as $index => $page ) {
            if ( ! is_array($page) ) {
                continue;
            }

            $frameId = isset($page['frame_id']) && is_scalar($page['frame_id']) ? (string) $page['frame_id'] : '';
            $frameNode = '' !== $frameId && isset($nodeMap[$frameId]) && is_array($nodeMap[$frameId]) ? $nodeMap[$frameId] : array();
            $name = (string) ($page['name'] ?? ($frameNode['name'] ?? 'Page'));
            $path = $this->context->pagePlan->pagePath($page, $name, is_int($index) ? $index : 0);
            $pageType = (string) ($page['page_type'] ?? '');

            foreach ( array($name, $this->stripDeviceSuffix($name), (string) ($page['slug'] ?? '')) as $label ) {
                $this->addImplicitRoute($routes, $targets, $label, $path, 'high', 'planned_page_identity');
            }

            if ( true === ($page['entrypoint'] ?? false) || 'front_page' === $pageType ) {
                foreach ( array('home', 'homepage', 'front page') as $label ) {
                    $this->addImplicitRoute($routes, $targets, $label, $path, 'high', 'front_page_alias');
                }
            }
            if ( 'archive' === $pageType ) {
                foreach ( array('archive', 'archives', 'blog', 'posts', 'news') as $label ) {
                    $this->addImplicitRoute($routes, $targets, $label, $path, 'high', 'archive_page_type_alias');
                }
            }

            if ( 'front_page' !== $pageType ) {
                foreach ( $this->pageHeadingLabels($frameNode) as $label ) {
                    $this->addImplicitRoute($routes, $targets, $label, $path, 'medium', 'page_heading');
                    if ( 'page' === $pageType && str_ends_with($this->routeKey($label), '-us') ) {
                        $this->addImplicitRoute($routes, $targets, preg_replace('/\s+us$/i', '', $label) ?? $label, $path, 'medium', 'page_heading_alias');
                    }
                }
            }
        }

        return array('paths' => $routes, 'targets' => $targets);
    }

    /**
     * @param array<string, string> $routes
     * @param array<string, array{label:string,path:string,confidence:string,evidence:string}> $targets
     */
    private function addImplicitRoute(array &$routes, array &$targets, string $label, string $path, string $confidence, string $evidence): void
    {
        $label = trim($label);
        if ( '' === $label ) {
            return;
        }

        $key = $this->routeKey($label);
        if ( '' === $key ) {
            return;
        }

        $existing = is_array($targets[$key] ?? null) ? $targets[$key] : null;
        if ( null !== $existing && $this->implicitRouteEvidencePriority((string) ($existing['evidence'] ?? '')) >= $this->implicitRouteEvidencePriority($evidence) ) {
            return;
        }

        if ( null === $existing || $this->implicitRouteEvidencePriority((string) ($existing['evidence'] ?? '')) < $this->implicitRouteEvidencePriority($evidence) ) {
            $routes[$key] = $path;
            $targets[$key] = array(
                'label'      => $label,
                'path'       => $path,
                'confidence' => $confidence,
                'evidence'   => $evidence,
            );
        }
    }

    private function implicitRouteEvidencePriority(string $evidence): int
    {
        return match ( $evidence ) {
            'planned_page_identity' => 40,
            'front_page_alias' => 30,
            'page_heading', 'page_heading_alias' => 20,
            'archive_page_type_alias' => 10,
            default => 0,
        };
    }

    private function routeKey(string $label): string
    {
        return $this->context->valueFormatter()->slug($this->stripDeviceSuffix($label));
    }

    private function stripDeviceSuffix(string $label): string
    {
        return trim((string) preg_replace('/\s+[–-]\s*(desktop|mobile|tablet)\s*$/i', '', $label));
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, string>
     */
    private function pageHeadingLabels(array $node): array
    {
        $candidates = array();
        $this->collectPageHeadingLabels($node, $candidates);
        if ( empty($candidates) ) {
            return array();
        }

        $maxSize = max(array_map(static fn (array $candidate): float => (float) ($candidate['font_size'] ?? 0), $candidates));
        $labels = array();
        foreach ( $candidates as $candidate ) {
            if ( abs((float) ($candidate['font_size'] ?? 0) - $maxSize) < 0.5 ) {
                $labels[] = (string) ($candidate['label'] ?? '');
            }
        }

        return array_values(array_unique(array_filter($labels, static fn (string $label): bool => '' !== trim($label))));
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, array{label:string,font_size:float}> $labels
     */
    private function collectPageHeadingLabels(array $node, array &$labels): void
    {
        if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) ) {
            $name = strtolower((string) ($node['name'] ?? ''));
            $text = trim($this->context->nodeInspector()->nodePlainText($node));
            $fontSize = $this->context->semantics->textFontSize($node) ?? 0.0;
            if ( '' !== $text && (str_contains($name, 'heading') || $fontSize >= 24.0) ) {
                $labels[] = array('label' => $text, 'font_size' => $fontSize);
            }
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $this->collectPageHeadingLabels($child, $labels);
            }
        }
    }

    /**
     * Wrap an emitted element in a real anchor when the node carries Figma link data.
     *
     * @param array<string, mixed>             $node
     * @param array<int, array<string, mixed>> $diagnostics
     */
    private function wrapWithLink(array $node, string $element, array &$diagnostics, bool $buttonLike = false, ?array $parentNode = null, bool $insideLink = false): string
    {
        if ( $insideLink ) {
            return $element;
        }

        $link = is_array($node['figma_link'] ?? null) ? $node['figma_link'] : array();
        if ( empty($link) ) {
            $tocHref = $this->isTocEntryText($node, $parentNode) ? $this->implicitTocHref($node) : null;
            if ( null !== $tocHref ) {
                $this->context->linkState->increment('toc_links');
                $this->context->linkState->increment('anchors_emitted');

                return $this->linkedElementMarkup($element, $tocHref, 'toc', 'figma-link figma-toc-link', $buttonLike);
            }

            $implicitHref = $this->implicitRouteHref($node, $parentNode, true);
            if ( null !== $implicitHref ) {
                $this->context->linkState->increment('implicit_route_links');
                $this->context->linkState->increment('anchors_emitted');

                return $this->linkedElementMarkup($element, $implicitHref, 'implicit-route', $buttonLike ? 'figma-link button' : 'figma-link', $buttonLike);
            }

            return $element;
        }

        $this->context->linkState->increment('sources_found');
        $type = (string) ($link['type'] ?? '');
        $nodeId = (string) ($node['id'] ?? '');
        $targetNodeId = (string) ($link['target_node_id'] ?? '');
        $href = null;
        $resolved = false;

        if ( 'url' === $type ) {
            $this->context->linkState->increment('url_links');
            $href = $this->sanitizeLinkUrl((string) ($link['url'] ?? ''));
            $resolved = '#' !== $href;
        } elseif ( 'node' === $type ) {
            $this->context->linkState->increment('node_links');
            $targetPath = '' !== $targetNodeId ? $this->context->linkState->linkTargetPath($targetNodeId) : null;
            if ( null !== $targetPath ) {
                $href = $targetPath;
                if ( isset($this->context->pageState->headingAnchorIds[$targetNodeId]) ) {
                    $href = $this->linkHrefWithHash($href, $this->context->pageState->headingAnchorIds[$targetNodeId]);
                }
                $resolved = true;
            } elseif ( '' !== $targetNodeId && isset($this->context->pageState->headingAnchorIds[$targetNodeId]) ) {
                $href = '#' . $this->context->pageState->headingAnchorIds[$targetNodeId];
                $resolved = true;
            } else {
                $href = '#';
            }
        }

        if ( null === $href ) {
            return $element;
        }

        if ( ! $resolved ) {
            $this->context->linkState->increment('unresolved');
            $this->context->linkState->appendTarget('unresolved_targets', array(
                'node_id'        => $nodeId,
                'link_type'      => $type,
                'target_node_id' => $targetNodeId,
                'source'         => (string) ($link['source'] ?? ''),
            ));
            $diagnostics[] = array(
                'severity' => 'info',
                'code'     => 'link_target_unresolved',
                'message'  => 'Figma link target could not be resolved to a generated page, so no anchor was emitted.',
                'context'  => array(
                    'node_id'        => $nodeId,
                    'link_type'      => $type,
                    'target_node_id' => $targetNodeId,
                    'source'         => (string) ($link['source'] ?? ''),
                ),
            );

            return $element;
        }

        $this->context->linkState->increment('anchors_emitted');

        return $this->linkedElementMarkup($element, $href, $type, $buttonLike ? 'figma-link button' : 'figma-link', $buttonLike);
    }

    /**
     * @param array<string, mixed>|null $parentNode
     */
    private function nodeWouldWrapWithLink(array $node, ?array $parentNode): bool
    {
        $link = is_array($node['figma_link'] ?? null) ? $node['figma_link'] : array();
        if ( ! empty($link) ) {
            $type = (string) ($link['type'] ?? '');
            return 'url' === $type || 'node' === $type;
        }

        if ( $this->isTocEntryText($node, $parentNode) && null !== $this->implicitTocHref($node) ) {
            return true;
        }

        return null !== $this->implicitRouteHref($node, $parentNode, false);
    }

    private function linkedElementMarkup(string $element, string $href, string $type, string $className, bool $buttonLike): string
    {
        $anchor = sprintf(
            '<a class="%1$s" href="%2$s" data-figma-link-type="%3$s">',
            $this->context->valueFormatter()->sanitizeAttribute($className),
            $this->context->valueFormatter()->sanitizeAttribute($href),
            $this->context->valueFormatter()->sanitizeAttribute($type)
        );

        if ( 1 === preg_match('/^<li([^>]*)>(.*)<\/li>\n?$/s', $element, $matches) ) {
            return '<li' . $matches[1] . '>' . $anchor . $matches[2] . "</a></li>\n";
        }

        if ( $buttonLike && 1 === preg_match('/^<button([^>]*)>(.*)<\/button>\n?$/s', $element, $matches) ) {
            $attributes = preg_replace('/\s+type="[^"]*"/', '', $matches[1]) ?? $matches[1];
            $element = '<div' . $attributes . '>' . $matches[2] . "</div>\n";
        }

        return $anchor . $element . "</a>\n";
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function implicitRouteHref(array $node, ?array $parentNode, bool $recordUnresolved = false): ?string
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        if ( str_contains($name, 'logo') && ! $this->isSocialIconNode($node) ) {
            return $this->context->linkState->entrypointPath();
        }

        if ( null !== $parentNode && $this->context->semantics->isNavigationLabelText($node, $parentNode) ) {
            $label = $this->context->nodeInspector()->subtreePlainText($node);
            return $this->routePathForLabel($label, $node, $parentNode, $recordUnresolved)
                ?? $this->currentPageAnchorHrefForLabel($label)
                ?? $this->recordImplicitRouteUnresolved($label, $node, 'navigation_label_unresolved', $recordUnresolved && ! $this->hasImplicitRouteForLabel($label));
        }

        if ( StaticHtmlNodeInspector::isMenuItemName($name) || str_contains($name, 'nav item') ) {
            $label = $this->context->nodeInspector()->subtreePlainText($node);
            return $this->routePathForLabel($label, $node, $parentNode, $recordUnresolved)
                ?? $this->currentPageAnchorHrefForLabel($label)
                ?? $this->recordImplicitRouteUnresolved($label, $node, 'menu_item_unresolved', $recordUnresolved && ! $this->hasImplicitRouteForLabel($label));
        }

        if ( null !== $parentNode && $this->context->nodeInspector()->isPaginationContainer($parentNode) ) {
            $label = strtolower($this->context->nodeInspector()->subtreePlainText($node));
            if ( str_contains($label, 'next') && $this->context->linkState->hasImplicitRoute('news') ) {
                return $this->routePathForLabel('news');
            }
        }

        if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) ) {
            $text = trim($this->context->nodeInspector()->nodePlainText($node));
            if ( '' !== $text ) {
                return $this->routePathForLabel($text, $node, $parentNode, $recordUnresolved);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isSocialIconNode(array $node): bool
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        foreach ( array('facebook', 'instagram', 'twitter', 'x-twitter', 'linkedin', 'youtube', 'tiktok', 'pinterest', 'mastodon', 'bluesky') as $network ) {
            if ( str_contains($name, $network) ) {
                return true;
            }
        }

        return false;
    }

    public function routePathForLabel(string $label, ?array $node = null, ?array $parentNode = null, bool $recordUnresolved = false): ?string
    {
        $key = $this->routeKey($label);
        $path = $this->context->linkState->implicitRoutePath($key);
        if ( '' === $key || null === $path ) {
            return null;
        }

        if ( $path === $this->context->linkState->entrypointPath() && ! $this->isHomeRouteKey($key) && ! $this->isLogoNode($node) ) {
            $this->recordImplicitRouteUnresolved($label, $node ?? array(), 'entrypoint_label_not_home', $recordUnresolved, $this->context->linkState->implicitRouteTarget($key));
            return null;
        }

        if ( $path === $this->context->pageState->path ) {
            $routeTarget = $this->context->linkState->implicitRouteTarget($key);
            $this->context->linkState->increment('implicit_route_self_suppressed');
            if ( $recordUnresolved ) {
                $this->context->linkState->appendTarget('implicit_route_self_suppressed_targets', array_filter(array(
                    'node_id' => is_array($node) ? (string) ($node['id'] ?? '') : '',
                    'label'   => trim($label),
                    'path'    => $path,
                    'route_confidence' => (string) ($routeTarget['confidence'] ?? ''),
                    'route_evidence'   => (string) ($routeTarget['evidence'] ?? ''),
                ), static fn (mixed $value): bool => '' !== $value));
            }
            return null;
        }

        return $path;
    }

    public function hasImplicitRouteForLabel(string $label): bool
    {
        $key = $this->routeKey($label);
        return $this->context->linkState->hasImplicitRoute($key);
    }

    private function isHomeRouteKey(string $key): bool
    {
        return in_array($key, array('home', 'homepage', 'front-page', 'home-page', 'frontpage'), true);
    }

    /** @param array<string, mixed>|null $node */
    private function isLogoNode(?array $node): bool
    {
        return null !== $node && str_contains(strtolower((string) ($node['name'] ?? '')), 'logo');
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $routeTarget
     */
    private function recordImplicitRouteUnresolved(string $label, array $node, string $reason, bool $record, array $routeTarget = array()): ?string
    {
        if ( ! $record || '' === trim($label) ) {
            return null;
        }

        $this->context->linkState->increment('implicit_route_unresolved');
        $this->context->linkState->appendTarget('implicit_route_unresolved_targets', array_filter(array(
                'node_id' => (string) ($node['id'] ?? ''),
                'label'   => trim($label),
                'reason'  => $reason,
                'route_path' => (string) ($routeTarget['path'] ?? ''),
                'route_confidence' => (string) ($routeTarget['confidence'] ?? ''),
                'route_evidence' => (string) ($routeTarget['evidence'] ?? ''),
            ), static fn (mixed $value): bool => '' !== $value));

        return null;
    }

    public function currentPageAnchorHrefForLabel(string $label): ?string
    {
        $text = $this->normalizedAnchorText($label);
        if ( '' === $text || ! isset($this->context->pageState->tocHrefByText[$text]) ) {
            return null;
        }

        return $this->context->pageState->tocHrefByText[$text];
    }

    private function sanitizeLinkUrl(string $url): string
    {
        $url = trim($url);
        if ( '' === $url ) {
            return '#';
        }

        if ( str_starts_with($url, '#') || str_starts_with($url, '/') || str_starts_with($url, '?') ) {
            return $url;
        }

        if ( 1 === preg_match('/^(https?:|mailto:|tel:)/i', $url) ) {
            return $url;
        }

        // Reject unsafe or unsupported schemes (javascript:, data:, etc.).
        if ( 1 === preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url) ) {
            return '#';
        }

        // Schemeless relative reference (e.g. about.html, ../contact/).
        return $url;
    }

    private function linkHrefWithHash(string $href, string $anchorId): string
    {
        $base = preg_replace('/#.*$/', '', $href) ?? $href;
        if ( '' === $base || $base === $this->context->pageState->path ) {
            return '#' . $anchorId;
        }

        return $base . '#' . $anchorId;
    }
}
