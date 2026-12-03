<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Derives semantic attributes, headings, lists, and form markup.
 *
 * @internal
 */
final class StaticHtmlNodeSemantics
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed>      $node
     * @param array<string, mixed>|null $parentNode
     */
    public function semanticHintAttributes(array $node, string $tag, ?array $parentNode, ?array $grandParentNode): string
    {
        $name = strtolower((string) ($node['name'] ?? ''));
        $attributes = '';
        if ( in_array($tag, array('section', 'div'), true) && $this->hasQueryContainerName($name) ) {
            $attributes .= ' data-figma-collection="posts"';
            $attributes .= ' data-figma-template-hint="archive"';
        }
        if ( 'article' === $tag && $this->hasPostCardName($name) ) {
            $inQueryContainer = false;
            foreach ( array($parentNode, $grandParentNode) as $ancestor ) {
                if ( ! is_array($ancestor) ) {
                    continue;
                }
                $ancestorName = strtolower((string) ($ancestor['name'] ?? ''));
                if ( $this->hasQueryContainerName($ancestorName) ) {
                    $inQueryContainer = true;
                    break;
                }
            }
            $attributes .= ' data-figma-content-kind="' . ( $inQueryContainer ? 'post-card' : 'post' ) . '"';
            if ( $inQueryContainer ) {
                $attributes .= ' data-figma-query-item="true"';
            }
        }
        if ( 'nav' === $tag && str_contains($name, 'pagination') ) {
            $attributes .= ' aria-label="Pagination"';
        }

        return $attributes;
    }

    private function hasQueryContainerName(string $name): bool
    {
        return 1 === preg_match('/(^|[^a-z])(query|archive|index|search results)([^a-z]|$)/', $name);
    }

    private function hasPostCardName(string $name): bool
    {
        if ( str_contains($name, 'comment') || str_contains($name, 'navigation') || str_contains($name, 'content') ) {
            return false;
        }

        return 1 === preg_match('/(^|[^a-z])(post|article|preview|card)([^a-z]|$)/', $name);
    }

    /**
     * Selects a semantic HTML element for a node from its type, name, position,
     * and content. Landmarks (header/nav/section/footer/article) come from
     * structure and position; content tags (h1-h6/p/ul/li/button/span) come from
     * the page-relative typographic hierarchy and node shape. Falls back to the
     * historical name-based mapping and a generic section/div when no stronger
     * signal exists.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    public function semanticTag(array $node, string $type, string $name, int $depth, ?array $parentNode, ?array $grandParentNode = null): string
    {
        return $this->context->staticHtmlSemanticClassifier()->semanticTag($node, $type, $name, $depth, $this->context->pageState->sectionDepth, $parentNode, $grandParentNode);
    }

    /** @param array<string, mixed> $node */
    public function semanticRoleMetadata(array $node, string $tag, string $type, string $name): ?string
    {
        if ( 'TEXT' === $type ) {
            return null;
        }

        if ( in_array($tag, array('header', 'nav', 'footer'), true) ) {
            return $tag;
        }

        $nameHaystack = strtolower(trim($name));
        if ( '' === $nameHaystack ) {
            return null;
        }

        if ( 'article' === $tag ) {
            if ( $this->containsSemanticRoleToken($nameHaystack, array('comment', 'reply')) ) {
                return 'comment';
            }
            if ( $this->containsSemanticRoleToken($nameHaystack, array('card', 'preview')) ) {
                return 'post-card';
            }
            if ( $this->containsSemanticRoleToken($nameHaystack, array('query', 'loop')) ) {
                return 'query-item';
            }

            return 'article';
        }

        if ( 'section' === $tag && $this->hasQueryContainerName($nameHaystack) ) {
            return 'query';
        }

        if ( $this->containsSemanticRoleToken($nameHaystack, array('nav', 'navigation', 'menu')) ) {
            return 'nav';
        }
        if ( $this->containsSemanticRoleToken($nameHaystack, array('service', 'services', 'treatment', 'treatments', 'tratamiento', 'tratamientos')) ) {
            return 'services';
        }
        if ( $this->containsSemanticRoleToken($nameHaystack, array('pricing', 'price', 'prices', 'plans', 'precios', 'precio')) ) {
            return 'pricing';
        }
        if ( $this->containsSemanticRoleToken($nameHaystack, array('map', 'location', 'visit us', 'visitanos')) ) {
            return 'map';
        }
        if ( $this->containsSemanticRoleToken($nameHaystack, array('contact', 'contacto', 'phone', 'telephone', 'address', 'whatsapp')) ) {
            return 'contact';
        }
        if ( $this->containsSemanticRoleToken($nameHaystack, array('cta', 'call to action', 'book now', 'reserve', 'reservar', 'appointment', 'cita')) ) {
            return 'cta';
        }

        $subtreeHaystack = strtolower(trim(strip_tags($this->context->nodeInspector()->subtreePlainText($node))));
        if ( '' === $subtreeHaystack ) {
            return null;
        }

        if ( in_array($tag, array('button', 'a'), true) ) {
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('contact', 'contacto', 'phone', 'telephone', 'address', 'whatsapp')) ) {
                return 'contact';
            }
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('cta', 'call to action', 'book now', 'reserve', 'reservar', 'appointment', 'cita')) ) {
                return 'cta';
            }
        }

        if ( 'section' === $tag ) {
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('service', 'services', 'treatment', 'treatments', 'tratamiento', 'tratamientos')) ) {
                return 'services';
            }
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('pricing', 'price', 'prices', 'plans', 'precios', 'precio')) ) {
                return 'pricing';
            }
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('map', 'location', 'visit us', 'visitanos')) ) {
                return 'map';
            }
            if ( $this->containsSemanticRoleToken($subtreeHaystack, array('contact', 'contacto', 'phone', 'telephone', 'address', 'whatsapp')) ) {
                return 'contact';
            }
        }

        return null;
    }

    /**
     * @param array<int, string> $tokens
     */
    private function containsSemanticRoleToken(string $haystack, array $tokens): bool
    {
        foreach ( $tokens as $token ) {
            if ( str_contains($haystack, $token) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determines the tree depth at which top-level page bands live for a set of
     * root nodes. When the page is a single frame that wraps several band
     * frames, the bands are its direct children (depth 1). When the bands are
     * emitted as sibling root nodes — or when the single root frame is itself a
     * content region rather than a wrapper — the bands sit at the root (depth 0).
     *
     * @param array<int, mixed> $rootNodes
     */
    public function sectionDepthFor(array $rootNodes): int
    {
        $frames = array_values(array_filter(
            $rootNodes,
            static fn ($node): bool => is_array($node) && 'FRAME' === strtoupper((string) ($node['type'] ?? ''))
        ));

        // A single root frame is a page wrapper only when it groups several band
        // frames of its own. Otherwise it is itself a content region.
        if ( 1 === count($frames) ) {
            $childFrames = array_filter(
                $this->context->nodeInspector()->nodeList($frames[0]),
                static fn ($child): bool => is_array($child) && 'FRAME' === strtoupper((string) ($child['type'] ?? ''))
            );

            return count($childFrames) >= 2 ? 1 : 0;
        }

        return 0;
    }

    /**
     * Builds the page-relative heading ranking. The most common text size is
     * treated as body copy; distinct larger sizes are ranked descending into
     * h1..h6 (largest/boldest first).
     *
     * @param array<int, mixed> $nodes
     */
    public function prepareHeadingRanking(array $nodes): void
    {
        $sizes = array();
        $this->collectTextSizes($nodes, $sizes);
        if ( empty($sizes) ) {
            return;
        }

        $bodySize = $this->modeFontSize($sizes);
        $headingSizes = array();
        foreach ( $sizes as $size ) {
            if ( $size > $bodySize ) {
                $headingSizes[$this->sizeKey($size)] = $size;
            }
        }
        if ( empty($headingSizes) ) {
            return;
        }

        $values = array_values($headingSizes);
        rsort($values);
        $level = 1;
        foreach ( $values as $size ) {
            $this->context->pageState->headingLevels[$this->sizeKey($size)] = 'h' . min($level, 6);
            $level++;
        }
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<int, float> $sizes
     */
    private function collectTextSizes(array $nodes, array &$sizes): void
    {
        foreach ( $nodes as $node ) {
            if ( ! is_array($node) ) {
                continue;
            }
            if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) ) {
                $size = $this->textFontSize($node);
                if ( null !== $size ) {
                    $sizes[] = $size;
                }
            }
            $this->collectTextSizes($this->context->nodeInspector()->nodeList($node), $sizes);
        }
    }

    /**
     * @param array<int, float> $sizes
     */
    private function modeFontSize(array $sizes): float
    {
        $counts = array();
        foreach ( $sizes as $size ) {
            $key = $this->sizeKey($size);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $bestCount = -1;
        $bestSize = 0.0;
        foreach ( $sizes as $size ) {
            $count = $counts[$this->sizeKey($size)];
            if ( $count > $bestCount || ( $count === $bestCount && $size < $bestSize ) ) {
                $bestCount = $count;
                $bestSize = $size;
            }
        }

        return $bestSize;
    }

    private function sizeKey(float $size): string
    {
        return number_format($size, 1, '.', '');
    }

    /**
     * @param array<string, mixed> $node
     */
    public function headingLevel(array $node, string $lowerName, int $depth, ?array $parentNode = null): ?string
    {
        if ( $this->context->links->isTocEntryText($node, $parentNode) ) {
            return null;
        }

        if ( null !== $parentNode && $this->isNavigationLabelText($node, $parentNode) ) {
            return null;
        }

        $size = $this->textFontSize($node);
        if ( null !== $size ) {
            $key = $this->sizeKey($size);
            // Long running text at a heading size still reads as a paragraph.
            if ( isset($this->context->pageState->headingLevels[$key]) && $this->context->text->textWordCount($node) <= 24 ) {
                return $this->context->pageState->headingLevels[$key];
            }
        }

        // Name-based fallback preserves explicit title/heading/headline intent.
        if ( str_contains($lowerName, 'title') || str_contains($lowerName, 'heading') || str_contains($lowerName, 'headline') ) {
            return 0 === $depth ? 'h1' : 'h2';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function textFontSize(array $node): ?float
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        if ( isset($style['font_size']) && is_numeric($style['font_size']) ) {
            return (float) $style['font_size'];
        }
        if ( isset($node['fontSize']) && is_numeric($node['fontSize']) ) {
            return (float) $node['fontSize'];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    public function isNavigationLabelText(array $node, array $parentNode): bool
    {
        if ( 'TEXT' !== strtoupper((string) ($node['type'] ?? '')) ) {
            return false;
        }

        $parentName = strtolower((string) ($parentNode['name'] ?? ''));
        if ( StaticHtmlNodeInspector::isMenuItemName($parentName) ) {
            return true;
        }

        return (str_contains($parentName, 'nav') || str_contains($parentName, 'menu')) && ! StaticHtmlNodeInspector::isMenuItemName($parentName);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function syntheticFormControlMarkup(array $node, string $className, string $tag = 'input', ?array $parentNode = null): string
    {
        $tag = 'textarea' === $tag ? 'textarea' : 'input';
        $attributes = $this->formControlAttributes($node, $tag, $parentNode);
        if ( 'textarea' === $tag ) {
            return sprintf(
                '<textarea class="%1$s__control" data-figma-synthetic-control="textarea"%2$s></textarea>' . "\n",
                $this->context->valueFormatter()->sanitizeAttribute($className),
                $attributes
            );
        }

        return sprintf(
            '<input class="%1$s__control" data-figma-synthetic-control="input"%2$s>' . "\n",
            $this->context->valueFormatter()->sanitizeAttribute($className),
            $attributes
        );
    }

    public function syntheticFormControlResetCss(string $className, string $tag): string
    {
        $css = '.' . $className . '__control{border:0;background:transparent;padding:0;margin:0;min-width:0;flex:1;font:inherit;color:inherit;outline:none';
        if ( 'textarea' === $tag ) {
            $css .= ';resize:none';
        }

        return $css . '}';
    }

    /**
     * @param array<string, mixed> $node
     */
    public function formControlAttributes(array $node, string $tag, ?array $parentNode = null): string
    {
        $attributes = $this->context->staticHtmlSemanticClassifier()->formControlAttributes($node, $tag, $parentNode);
        if ( 1 !== preg_match('/\bname="([^"]+)"/', $attributes, $matches) ) {
            return $attributes;
        }

        $name = $matches[1];
        $count = $this->context->pageState->formControlNameCounts[$name] ?? 0;
        $this->context->pageState->formControlNameCounts[$name] = $count + 1;
        if ( 0 === $count ) {
            return $attributes;
        }

        $suffix = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($node['id'] ?? ''))), '-');
        if ( '' === $suffix ) {
            $suffix = (string) ($count + 1);
        }

        return preg_replace('/\bname="[^"]+"/', 'name="' . $this->context->valueFormatter()->sanitizeAttribute($name . '-' . $suffix) . '"', $attributes, 1) ?? $attributes;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function formAttributes(array $node): string
    {
        $text = strtolower($this->context->nodeInspector()->subtreePlainText($node));
        $name = strtolower((string) ($node['name'] ?? ''));
        $haystack = $name . ' ' . $text;

        if ( str_contains($haystack, 'search') ) {
            return ' method="get" action="' . $this->context->valueFormatter()->sanitizeAttribute($this->context->linkState->entrypointPath()) . '" role="search"';
        }

        return ' method="post"';
    }

    /**
     * @param array<string, mixed> $node
     */
    public function buttonControlAttributes(array $node, bool $insideForm): string
    {
        $label = trim($this->context->nodeInspector()->subtreePlainText($node));
        $name = (string) ($node['name'] ?? '');
        $haystack = strtolower($name . ' ' . $label);
        $submitIntent = 1 === preg_match('/(^|[^a-z])(submit|send|post|search|sign up|subscribe)([^a-z]|$)/', $haystack);
        $type = $insideForm && $submitIntent ? 'submit' : 'button';

        $attributes = ' type="' . $type . '"';
        if ( ! $insideForm && $submitIntent ) {
            $attributes .= ' data-figma-action-intent="submit"';
        }
        if ( '' === $label && '' !== $name ) {
            $attributes .= ' aria-label="' . $this->context->valueFormatter()->sanitizeAttribute($name) . '"';
        }

        return $attributes;
    }

    /**
     * Returns the ids of a container's children when they form a list: at least
     * three structurally-similar, text-bearing siblings of one type that are not
     * a navigation/landmark cluster. Empty otherwise.
     *
     * @param array<string, mixed> $container
     * @return array<int, string>
     */
    public function listItemIds(array $container): array
    {
        $id = (string) ($container['id'] ?? '');
        if ( '' !== $id && array_key_exists($id, $this->context->pageState->listItemIdCache) ) {
            return $this->context->pageState->listItemIdCache[$id];
        }

        $result = $this->context->layoutIntentClassifier()->semanticListItemIds($container);
        if ( '' !== $id ) {
            $this->context->pageState->listItemIdCache[$id] = $result;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    public function isListItemOf(array $node, array $parentNode): bool
    {
        $id = (string) ($node['id'] ?? '');
        if ( '' === $id ) {
            return false;
        }

        return in_array($id, $this->listItemIds($parentNode), true);
    }

    /**
     * @param array<string, mixed> $container
     */
    public function listShouldRenderMarkers(array $container, bool $sourceTextList): bool
    {
        if ( $sourceTextList ) {
            return true;
        }

        foreach ( $this->listItemIds($container) as $index => $itemId ) {
            foreach ( $this->context->nodeInspector()->nodeList($container) as $child ) {
                if ( ! is_array($child) || (string) ($child['id'] ?? '') !== $itemId ) {
                    continue;
                }
                if ( $this->isSemanticListItemNode($child) ) {
                    continue 2;
                }
                foreach ( $this->context->nodeInspector()->nodeList($child) as $itemChild ) {
                    if ( is_array($itemChild) && $this->isListMarkerTextChild($itemChild, $index + 1) ) {
                        continue 3;
                    }
                }

                return false;
            }
        }

        return ! empty($this->listItemIds($container));
    }

    /**
     * @param array<string, mixed> $node
     */
    private function isSemanticListItemNode(array $node): bool
    {
        $children = array_values(array_filter($this->context->nodeInspector()->nodeList($node), 'is_array'));
        if ( empty($children) ) {
            return false;
        }

        $name = strtolower((string) ($node['name'] ?? ''));
        if ( str_contains($name, 'list item') ) {
            return true;
        }

        foreach ( $children as $child ) {
            if ( $this->isListMarkerTextChild($child) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $node */
    public function semanticListMarkerMarkup(array $node, string $tag, ?array $parentNode, ?array $grandParentNode): string
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( 'li' !== $tag || null === $parentNode || 'flex' !== ($layout['display'] ?? null) || ! $this->semanticListItemHasNumberedMarker($node) || $this->context->layoutIntentClassifier()->isChromeListContext($node, $parentNode, $grandParentNode) ) {
            return '';
        }

        $itemId = (string) ($node['id'] ?? '');
        $ordinal = array_search($itemId, array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['id'] ?? '') : '', $this->context->layout->childrenInEmissionOrder($parentNode)), true);
        if ( false === $ordinal ) {
            return '';
        }

        return '<span class="figma-list-marker" aria-hidden="true" style="flex:0 0 ' . $this->semanticListMarkerInlineSize($node) . '">' . (string) ($ordinal + 1) . '.</span>';
    }

    /** @param array<string, mixed> $node */
    private function semanticListItemHugsVerticalSize(array $node): bool
    {
        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        return 'HUG' === strtoupper((string) ($layout['sizing_vertical'] ?? ''));
    }

    /** @param array<string, mixed> $container */
    public function semanticListHasExplicitMarkers(array $container): bool
    {
        foreach ( $this->context->nodeInspector()->nodeList($container) as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }
            $layout = is_array($child['layout'] ?? null) ? $child['layout'] : array();
            if ( 'flex' === ($layout['display'] ?? null) && $this->semanticListItemHasNumberedMarker($child) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $container */
    public function semanticListHasVerticallyHuggedItems(array $container): bool
    {
        foreach ( $this->context->nodeInspector()->nodeList($container) as $child ) {
            if ( is_array($child) && $this->semanticListItemHugsVerticalSize($child) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $node */
    private function semanticListMarkerInlineSize(array $node): string
    {
        $markerX = null;
        $contentX = null;
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( ! is_array($child) ) {
                continue;
            }
            $box = is_array($child['box'] ?? null) ? $child['box'] : array();
            $x = isset($box['x']) && is_numeric($box['x']) ? (float) $box['x'] : null;
            if ( null === $x ) {
                continue;
            }
            if ( $this->isListMarkerTextChild($child) ) {
                $markerX = $x;
            } elseif ( null === $contentX || $x < $contentX ) {
                $contentX = $x;
            }
        }

        if ( null !== $markerX && null !== $contentX && $contentX > $markerX ) {
            return $this->context->valueFormatter()->number($contentX - $markerX) . 'px';
        }

        return '1.5em';
    }

    /** @param array<string, mixed> $node */
    private function semanticListItemHasNumberedMarker(array $node): bool
    {
        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) && $this->isListMarkerTextChild($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function isListMarkerTextChild(array $node, ?int $expectedNumber = null): bool
    {
        if ( 'TEXT' !== strtoupper((string) ($node['type'] ?? '')) ) {
            return false;
        }

        $text = trim($this->context->nodeInspector()->subtreePlainText($node));
        if ( '' === $text ) {
            return false;
        }

        if ( null !== $expectedNumber ) {
            return 1 === preg_match('/^' . preg_quote((string) $expectedNumber, '/') . '[.)]?$/', $text);
        }

        return 1 === preg_match('/^\d+[.)]?$/', $text);
    }

    public function formControlComposesChild(array $parent, array $child): bool
    {
        $parentIsControl = ($this->context->staticHtmlSemanticClassifier()->isInputLike($parent) || $this->context->staticHtmlSemanticClassifier()->isTextareaLike($parent)) && $this->context->staticHtmlSemanticClassifier()->hasFormControlAccessoryChildren($parent);
        return $parentIsControl && ($this->context->staticHtmlSemanticClassifier()->isFormControlPlaceholderChild($child) || $this->context->staticHtmlSemanticClassifier()->isInputLike($child, $parent) || $this->context->staticHtmlSemanticClassifier()->isTextareaLike($child, $parent));
    }

    /**
     * @param array<string, mixed>      $node
     * @param array<string, mixed>|null $parentNode
     */
    public function semanticArea(string $tag, array $node, ?array $parentNode): string
    {
        if ( in_array($tag, array('header', 'footer', 'nav', 'article', 'form'), true) ) {
            return 'nav' === $tag ? 'navigation' : $tag;
        }

        $name = strtolower((string) ($node['name'] ?? ''));
        $isStructuralContainer = ! in_array($tag, array('p', 'span', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'input', 'textarea', 'button'), true);
        if ( $isStructuralContainer ) {
            if ( str_contains($name, 'header') || str_contains($name, 'site head') ) {
                return 'header';
            }
            if ( str_contains($name, 'footer') || str_contains($name, 'site foot') ) {
                return 'footer';
            }
            if ( str_contains($name, 'navigation') || str_contains($name, 'nav menu') || str_contains($name, 'main nav') ) {
                return 'navigation';
            }
        }
        if ( str_contains($name, 'entry content') || str_contains($name, 'post content') || str_contains($name, 'page content') || str_contains($name, 'content area') ) {
            return 'content';
        }

        if ( null !== $parentNode ) {
            $parentName = strtolower((string) ($parentNode['name'] ?? ''));
            if ( str_contains($parentName, 'comments') || str_contains($name, 'comment') ) {
                return 'comments';
            }
        }

        return '';
    }
}
