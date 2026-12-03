<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Compares typography and node styles and collects font usage for stylesheet assembly.
 *
 * @internal
 */
final class StaticHtmlFontUsage
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function fontCss(array $options): string
    {
        if ( isset($options['font_css']) && is_scalar($options['font_css']) ) {
            return trim((string) $options['font_css']);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    public function fontFamilyOverrides(array $options): array
    {
        $overrides = $options['font_family_overrides'] ?? array();
        if ( ! is_array($overrides) ) {
            return array();
        }
        $result = array();
        foreach ( $overrides as $family => $css ) {
            if ( is_string($family) && '' !== $family && is_string($css) ) {
                $result[strtolower($family)] = $css;
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, string> $styles
     * @return array<string, mixed>
     */
    public function nodeStyleDiagnostic(array $node, string $type, string $className, string $tag, array $styles, ?array $parentNode, bool $rendersInlineVectorSvg = false): array
    {
        $expected = $this->expectedNodeStyleData($node, $type, $parentNode, $rendersInlineVectorSvg);
        $emitted = $this->emittedNodeStyleData($styles);
        $matches = array();
        $mismatches = array();

        foreach ( array_keys($expected + $emitted) as $key ) {
            $left = $expected[$key] ?? null;
            $right = $emitted[$key] ?? null;
            $matches[$key] = $left === $right;
            if ( ! $matches[$key] ) {
                $mismatches[] = $key;
            }
        }

        return array(
            'node'       => array(
                'id'    => (string) ($node['id'] ?? ''),
                'name'  => (string) ($node['name'] ?? ''),
                'type'  => $type,
                'tag'   => $tag,
                'class' => $className,
            ),
            'expected'   => $expected,
            'emitted'    => $emitted,
            'matches'    => $matches,
            'mismatches' => $mismatches,
        );
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, string|null>
     */
    private function expectedNodeStyleData(array $node, string $type, ?array $parentNode, bool $rendersInlineVectorSvg = false): array
    {
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $data = array(
            'background'  => $this->context->emissionSession->visualStyleResolver()->nodeShouldEmitCssBackground($type, null, $rendersInlineVectorSvg) ? $this->context->emissionSession->vectorEvidence()->backgroundColor($node) : null,
            'width'       => $this->expectedCssLength($box['width'] ?? null),
            'height'      => $this->expectedCssLength($box['height'] ?? null),
            'x'           => null,
            'y'           => null,
            'text_color'  => null,
            'font_family' => null,
            'font_size'   => null,
            'font_weight' => null,
            'line_height' => null,
        );

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        if ( null !== $parentNode && $this->context->layoutIntentClassifier()->isFreeformContainer($parentNode) ) {
            $parentBox = is_array($parentNode['box'] ?? null) ? $parentNode['box'] : array();
            $data['x'] = $this->expectedCssLength($this->context->layoutIntentClassifier()->positionOffset($box, $parentBox, 'x'));
            $data['y'] = $this->expectedCssLength($this->context->layoutIntentClassifier()->positionOffset($box, $parentBox, 'y'));
        } elseif ( null !== $parentNode && 'absolute' === ($layout['positioning'] ?? null) ) {
            $parentBox = is_array($parentNode['box'] ?? null) ? $parentNode['box'] : array();
            $data['x'] = $this->expectedCssLength($this->context->layoutIntentClassifier()->relativeOffset($box, $parentBox, 'x'));
            $data['y'] = $this->expectedCssLength($this->context->layoutIntentClassifier()->relativeOffset($box, $parentBox, 'y'));
        }

        if ( 'TEXT' === $type ) {
            foreach ( $this->expectedTextStyleData($node) as $key => $value ) {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, string|null>
     */
    private function expectedTextStyleData(array $node): array
    {
        $declarations = $this->context->staticHtmlCssRuleSet()->styleDeclarationMap($this->context->text->textStyles($node));
        return array(
            'text_color'  => $declarations['color'] ?? null,
            'font_family' => $declarations['font-family'] ?? null,
            'font_size'   => $declarations['font-size'] ?? null,
            'font_weight' => $declarations['font-weight'] ?? null,
            'line_height' => $declarations['line-height'] ?? null,
        );
    }

    /**
     * @param array<int, string> $styles
     * @return array<string, string|null>
     */
    private function emittedNodeStyleData(array $styles): array
    {
        $map = $this->context->staticHtmlCssRuleSet()->styleDeclarationMap($styles);
        return array(
            'background'  => $map['background'] ?? null,
            'width'       => $map['width'] ?? null,
            'height'      => $map['height'] ?? null,
            'x'           => $map['left'] ?? null,
            'y'           => $map['top'] ?? null,
            'text_color'  => $map['color'] ?? null,
            'font_family' => $map['font-family'] ?? null,
            'font_size'   => $map['font-size'] ?? null,
            'font_weight' => $map['font-weight'] ?? null,
            'line_height' => $map['line-height'] ?? null,
        );
    }

    private function expectedCssLength(mixed $value): ?string
    {
        return is_numeric($value) ? $this->context->valueFormatter()->number((float) $value) . 'px' : null;
    }

    /**
     * @param array<int, array<string, mixed>> $nodeStyleDiagnostics
     */
    public function countNodeStyleMismatches(array $nodeStyleDiagnostics): int
    {
        $count = 0;
        foreach ( $nodeStyleDiagnostics as $diagnostic ) {
            $count += count(is_array($diagnostic['mismatches'] ?? null) ? $diagnostic['mismatches'] : array());
        }

        return $count;
    }

    /**
     * @param array<int, array<string, mixed>> $nodeStyleDiagnostics
     * @return array<int, array<string, mixed>>
     */
    public function fontUsage(array $nodeStyleDiagnostics, string $css = '', string $html = ''): array
    {
        $usageByFamily = array();
        foreach ( $nodeStyleDiagnostics as $diagnostic ) {
            $expected = is_array($diagnostic['expected'] ?? null) ? $diagnostic['expected'] : array();
            if ( ! isset($expected['font_family']) || ! is_scalar($expected['font_family']) ) {
                continue;
            }

            $family = $this->primaryFontFamily((string) $expected['font_family']);
            if ( '' === $family ) {
                continue;
            }

            $node = is_array($diagnostic['node'] ?? null) ? $diagnostic['node'] : array();
            $weight = isset($expected['font_weight']) && is_numeric($expected['font_weight']) ? (int) $expected['font_weight'] : 400;
            $usageByFamily[$family] ??= array('weights' => array(), 'weight_counts' => array(), 'text_node_count' => 0, 'visible_text_area_px' => 0.0, 'sample_nodes' => array());
            $usageByFamily[$family]['weights'][] = $weight;
            $usageByFamily[$family]['weight_counts'][(string) $weight] = ($usageByFamily[$family]['weight_counts'][(string) $weight] ?? 0) + 1;
            $usageByFamily[$family]['text_node_count']++;
            $usageByFamily[$family]['visible_text_area_px'] += $this->diagnosticTextArea($expected);
            if ( count($usageByFamily[$family]['sample_nodes']) < 10 ) {
                $usageByFamily[$family]['sample_nodes'][] = array(
                    'node_id' => (string) ($node['id'] ?? ''),
                    'name' => (string) ($node['name'] ?? ''),
                    'weight' => $weight,
                );
            }
        }

        foreach ( $this->fontUsageEntriesFromMaterializedCss($css) as $entry ) {
            $this->addFontUsageEntry($usageByFamily, $entry);
        }

        foreach ( $this->fontUsageEntriesFromInlineHtml($html) as $entry ) {
            $this->addFontUsageEntry($usageByFamily, $entry);
        }

        ksort($usageByFamily);
        $usage = array();
        foreach ( $usageByFamily as $family => $data ) {
            $weights = array_values(array_unique($data['weights']));
            sort($weights);
            ksort($data['weight_counts']);
            $usage[] = array(
                'family' => $family,
                'weights' => $weights,
                'weight_counts' => $data['weight_counts'],
                'text_node_count' => (int) $data['text_node_count'],
                'visible_text_area_px' => (int) round((float) $data['visible_text_area_px']),
                'sample_nodes' => $data['sample_nodes'],
            );
        }

        return $usage;
    }

    /**
     * @param array<string, array<string, mixed>> $usageByFamily
     * @param array<string, mixed> $entry
     */
    private function addFontUsageEntry(array &$usageByFamily, array $entry): void
    {
        $family = $this->primaryFontFamily((string) ($entry['family'] ?? ''));
        if ( '' === $family ) {
            return;
        }

        $weight = isset($entry['weight']) && is_numeric($entry['weight']) ? (int) $entry['weight'] : 400;
        $usageByFamily[$family] ??= array('weights' => array(), 'weight_counts' => array(), 'text_node_count' => 0, 'visible_text_area_px' => 0.0, 'sample_nodes' => array());
        $usageByFamily[$family]['weights'][] = $weight;
        if ( false !== ($entry['counts_as_text_node'] ?? true) ) {
            $usageByFamily[$family]['weight_counts'][(string) $weight] = ($usageByFamily[$family]['weight_counts'][(string) $weight] ?? 0) + 1;
            $usageByFamily[$family]['text_node_count']++;
        }
        if ( count($usageByFamily[$family]['sample_nodes']) < 10 ) {
            $usageByFamily[$family]['sample_nodes'][] = array_filter(array(
                'node_id' => (string) ($entry['node_id'] ?? ''),
                'name'    => (string) ($entry['name'] ?? ''),
                'weight'  => $weight,
                'source'  => (string) ($entry['source'] ?? ''),
            ), static fn (mixed $value): bool => '' !== $value);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fontUsageEntriesFromMaterializedCss(string $css): array
    {
        $entries = array();
        if ( '' === trim($css) || false === preg_match_all('/font-family\s*:\s*([^;}]+)/i', $css, $matches, PREG_OFFSET_CAPTURE) ) {
            return $entries;
        }

        foreach ( $matches[1] as $match ) {
            $family = $this->primaryFontFamily((string) $match[0]);
            if ( '' === $family || $this->isCssGenericFontFamily($family) ) {
                continue;
            }
            $entries[] = array(
                'family' => $family,
                'weight' => $this->fontWeightNearCssOffset($css, (int) $match[1]),
                'source' => 'materialized_css',
                'counts_as_text_node' => false,
            );
        }

        return $entries;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fontUsageEntriesFromInlineHtml(string $html): array
    {
        $entries = array();
        if ( '' === trim($html) || false === preg_match_all('/style=(?:"([^"]*)"|\'([^\']*)\')/i', $html, $matches) ) {
            return $entries;
        }

        foreach ( $matches[1] as $index => $doubleQuotedStyle ) {
            $style = '' !== $doubleQuotedStyle ? $doubleQuotedStyle : (string) ($matches[2][$index] ?? '');
            $map = $this->context->staticHtmlCssRuleSet()->styleDeclarationMap(array_filter(array_map('trim', explode(';', html_entity_decode($style, ENT_QUOTES | ENT_HTML5, 'UTF-8')))));
            if ( ! isset($map['font-family']) || ! is_scalar($map['font-family']) ) {
                continue;
            }
            $family = $this->primaryFontFamily((string) $map['font-family']);
            if ( '' === $family || $this->isCssGenericFontFamily($family) ) {
                continue;
            }
            $entries[] = array(
                'family' => $family,
                'weight' => isset($map['font-weight']) && is_numeric($map['font-weight']) ? (int) $map['font-weight'] : 400,
                'source' => 'inline_html',
                'counts_as_text_node' => false,
            );
        }

        return $entries;
    }

    private function fontWeightNearCssOffset(string $css, int $offset): int
    {
        $blockStart = strrpos(substr($css, 0, $offset), '{');
        $blockEnd = strpos($css, '}', $offset);
        if ( false === $blockStart || false === $blockEnd ) {
            return 400;
        }

        $block = substr($css, $blockStart + 1, $blockEnd - $blockStart - 1);
        if ( 1 === preg_match('/font-weight\s*:\s*([0-9.]+)/i', $block, $matches) && is_numeric($matches[1]) ) {
            return (int) $matches[1];
        }

        return 400;
    }

    private function isCssGenericFontFamily(string $family): bool
    {
        return in_array(strtolower($family), array('serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif', 'ui-monospace', 'ui-rounded', 'emoji', 'math', 'fangsong'), true);
    }

    /**
     * @param array<string, string|null> $expected
     */
    private function diagnosticTextArea(array $expected): float
    {
        $width = $this->cssPxValue($expected['width'] ?? null);
        $height = $this->cssPxValue($expected['height'] ?? null);
        return max(0.0, $width) * max(0.0, $height);
    }

    private function cssPxValue(mixed $value): float
    {
        if ( ! is_scalar($value) ) {
            return 0.0;
        }

        $value = trim((string) $value);
        return preg_match('/^-?\d+(?:\.\d+)?px$/', $value) ? (float) substr($value, 0, -2) : 0.0;
    }

    /**
     * Extract the primary family from a (possibly multi-value) font-family
     * declaration, dropping the generic fallback so font detection keys on the
     * source family.
     */
    private function primaryFontFamily(string $value): string
    {
        $first = explode(',', $value, 2)[0];

        return trim($first, " \t\n\r\0\x0B\"'");
    }

    /**
     * Build one info diagnostic per unresolved source font family so operators
     * know exactly which families still need a supplied font.
     *
     * @param array<string, mixed> $fontResolution
     * @return array<int, array<string, mixed>>
     */
    public function unresolvedSourceFontDiagnostics(array $fontResolution): array
    {
        $diagnostics = array();
        foreach ( array_values($fontResolution['unresolved_families'] ?? array()) as $fontFamily ) {
            $diagnostics[] = array(
                'severity' => 'info',
                'code' => 'font_css_missing_for_source_font',
                'message' => 'Source font family could not be resolved to embedded or CDN font CSS; supply font_css to restore visual parity.',
                'context' => array('font_family' => (string) $fontFamily),
            );
        }

        return $diagnostics;
    }
}
