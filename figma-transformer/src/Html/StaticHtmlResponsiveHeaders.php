<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Projects responsive header topology and its media rules.
 *
 * @internal
 */
final class StaticHtmlResponsiveHeaders
{
    /** @var array<string, array{children: array<int, array<string, mixed>>, breakpoint: int, class: string, height: float}> */
    public array $responsiveHeaderVariantProjections = array();

    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /** @return array<string, array{children: array<int, array<string, mixed>>, breakpoint: int, class: string, height: float}> */
    public function responsiveHeaderVariantProjections(array $frameNode, array $page, array $nodeMap): array
    {
        $projections = array();
        $matcher = new ResponsiveNodeMatcher($this->context->valueFormatter());
        $primaryWidth = $this->context->nodeInspector()->boxValue($frameNode, 'width') ?? 0.0;
        foreach ( is_array($page['variants'] ?? null) ? $page['variants'] : array() as $variant ) {
            $id = is_scalar($variant['frame_id'] ?? null) ? (string) $variant['frame_id'] : '';
            $width = is_numeric($variant['viewport_width'] ?? null) ? (int) round((float) $variant['viewport_width']) : 0;
            if ( '' !== $id && $width > 0 && isset($nodeMap[$id]) && is_array($nodeMap[$id]) ) {
                $breakpoint = $width < $primaryWidth ? (int) round(($primaryWidth + $width) / 2) : $width;
                $this->collectResponsiveHeaderVariantProjections($frameNode, $nodeMap[$id], null, 0, $breakpoint, $matcher, $projections);
            }
        }
        return $projections;
    }

    /** @param array<string, array{children: array<int, array<string, mixed>>, breakpoint: int, class: string, height: float}> $projections */
    private function collectResponsiveHeaderVariantProjections(array $base, array $variant, ?array $parent, int $depth, int $width, ResponsiveNodeMatcher $matcher, array &$projections): void
    {
        $baseChildren = array_values(array_filter($this->context->nodeInspector()->nodeList($base), 'is_array'));
        $variantChildren = array_values(array_filter($this->context->nodeInspector()->nodeList($variant), 'is_array'));
        $id = is_scalar($base['id'] ?? null) ? (string) $base['id'] : '';
        if ( '' !== $id && $this->context->layoutIntentClassifier()->chromeGroupRole($base, $parent, $depth) === LayoutIntentClassifier::CHROME_GROUP_ROLE_HEADER && $this->responsiveChildTopology($baseChildren, $matcher) !== $this->responsiveChildTopology($variantChildren, $matcher) ) {
            $height = $this->context->nodeInspector()->boxValue($variant, 'height') ?? 0.0;
            $projections[$id] = array('children' => $variantChildren, 'breakpoint' => $width, 'class' => 'figma-node-' . $this->context->valueFormatter()->slug($id . '-' . (string) ($base['name'] ?? '')), 'height' => $height);
            return;
        }
        $baseCounts = $matcher->siblingSignatureCounts($baseChildren);
        $baseSources = $matcher->siblingSourceIdentityCounts($baseChildren);
        $variantCounts = $matcher->siblingSignatureCounts($variantChildren);
        $variantSources = $matcher->siblingSourceIdentityCounts($variantChildren);
        $byKey = array();
        foreach ( $variantChildren as $index => $child ) {
            foreach ( $matcher->childKeys($child, $index, $variantCounts, $variantSources) as $key ) {
                $byKey[$key] = $child;
            }
        }
        foreach ( $baseChildren as $index => $child ) {
            foreach ( $matcher->childKeys($child, $index, $baseCounts, $baseSources) as $key ) {
                if ( isset($byKey[$key]) ) {
                    $this->collectResponsiveHeaderVariantProjections($child, $byKey[$key], $base, $depth + 1, $width, $matcher, $projections);
                    break;
                }
            }
        }
    }

    /** @param array<int, array<string, mixed>> $children */
    private function responsiveChildTopology(array $children, ResponsiveNodeMatcher $matcher): array
    {
        $counts = $matcher->siblingSignatureCounts($children);
        $sources = $matcher->siblingSourceIdentityCounts($children);
        $topology = array();
        foreach ( $children as $index => $child ) {
            $topology[] = $matcher->childKeys($child, $index, $counts, $sources)[0] ?? (string) $index;
        }
        return $topology;
    }

    /** @return array<int, string> */
    public function responsiveHeaderVariantProjectionRules(): array
    {
        $rules = array();
        foreach ( $this->responsiveHeaderVariantProjections as $projection ) {
            $class = $projection['class'];
            $rules[] = '.' . $class . '>[data-figma-responsive-variant="header"]{display:none}';
            $height = $projection['height'] > 0 ? ';height:' . $this->context->valueFormatter()->number($projection['height']) . 'px;min-height:' . $this->context->valueFormatter()->number($projection['height']) . 'px' : '';
            $rules[] = '@media (max-width:' . $projection['breakpoint'] . 'px){.' . $class . '>[data-figma-responsive-variant="header"]{display:contents}.' . $class . '>:not([data-figma-responsive-variant="header"]){display:none}.' . $class . '{width:100%;max-width:100%;' . ltrim($height, ';') . '}}';
        }
        return $rules;
    }
}
