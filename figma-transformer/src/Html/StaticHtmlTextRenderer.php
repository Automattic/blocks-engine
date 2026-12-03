<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Renders text runs, paragraphs, source lists, and glyph markup.
 *
 * @internal
 */
final class StaticHtmlTextRenderer
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed> $node
     */
    public function textWordCount(array $node): int
    {
        $words = preg_split('/\s+/', trim($this->context->nodeInspector()->nodePlainText($node)));
        if ( ! is_array($words) ) {
            return 0;
        }

        return count(array_filter($words, static fn (string $word): bool => '' !== $word));
    }

    /**
     * @param array<string, mixed> $node
     */
    public function rawDecodedText(array $node): string
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $segments = is_array($text['segments'] ?? null) ? $text['segments'] : array();
        if ( ! empty($segments) ) {
            $content = '';
            foreach ( $segments as $segment ) {
                if ( is_array($segment) && isset($segment['characters']) && is_scalar($segment['characters']) ) {
                    $content .= (string) $segment['characters'];
                }
            }
            if ( '' !== $content ) {
                return $content;
            }
        }

        if ( isset($text['characters']) && is_scalar($text['characters']) ) {
            return (string) $text['characters'];
        }

        return (string) ($node['characters'] ?? $node['text'] ?? '');
    }

    /**
     * @param array<string, mixed> $node
     */
    public function textContent(array $node, ?array $parentNode = null): string
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $segments = is_array($text['segments'] ?? null) ? $text['segments'] : array();
        if ( ! empty($segments) ) {
            $content = '';
            foreach ( $segments as $segment ) {
                if ( ! is_array($segment) ) {
                    continue;
                }

                $segmentText = (string) ($segment['characters'] ?? '');
                if ( '' === $segmentText ) {
                    continue;
                }

                $content .= $this->segmentRunHtml($segmentText, is_array($segment['style'] ?? null) ? $segment['style'] : null);
            }

            if ( '' !== $content ) {
                return $content;
            }
        }

        if ( isset($text['characters']) && is_scalar($text['characters']) ) {
            $characters = (string) $text['characters'];
            if ( StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $characters) ) {
                return '';
            }

            return $this->context->valueFormatter()->sanitizeText($this->normalizeTextContentWhitespace($characters));
        }

        $characters = (string) ($node['characters'] ?? $node['text'] ?? '');
        if ( StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $characters) ) {
            return '';
        }

        return $this->context->valueFormatter()->sanitizeText($this->normalizeTextContentWhitespace($characters));
    }

    private function normalizeTextContentWhitespace(string $characters): string
    {
        $characters = str_replace(array("\r\n", "\r"), "\n", trim($characters));

        return preg_replace('/[^\S\n]+/u', ' ', $characters) ?? $characters;
    }

    /**
     * Packed navigation text is a single visual text layer containing labels
     * separated by designer-authored spacing. Preserve the layer and spacing,
     * but restore links for labels that resolve to planned routes or anchors.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    public function packedNavigationTextContent(array $node, ?array $parentNode): ?string
    {
        $characters = $this->rawTextCharacters($node);
        if ( ! $this->isPackedNavigationRouteText($node, $parentNode, $characters) ) {
            return null;
        }

        $parts = preg_split('/(\s{2,})/', $characters, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ( ! is_array($parts) ) {
            return null;
        }

        $content = '';
        foreach ( $parts as $part ) {
            if ( '' === $part ) {
                continue;
            }

            if ( 1 === preg_match('/^\s+$/', $part) ) {
                $content .= $this->context->valueFormatter()->sanitizeText($part);
                continue;
            }

            $label = trim($part);
            $href = $this->context->links->routePathForLabel($label, $node, $parentNode, true)
                ?? $this->context->links->currentPageAnchorHrefForLabel($label);
            if ( null === $href ) {
                $content .= $this->context->valueFormatter()->sanitizeText($part);
                continue;
            }

            $this->context->linkState->increment('implicit_route_links');
            $this->context->linkState->increment('anchors_emitted');
            $content .= sprintf(
                '<a class="figma-link" href="%1$s" data-figma-link-type="implicit-route">%2$s</a>',
                $this->context->valueFormatter()->sanitizeAttribute($href),
                $this->context->valueFormatter()->sanitizeText($part)
            );
        }

        return '' !== $content ? $content : null;
    }

    /** @param array<string, mixed> $node */
    private function rawTextCharacters(array $node): string
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        if ( isset($text['characters']) && is_scalar($text['characters']) ) {
            return (string) $text['characters'];
        }

        return (string) ($node['characters'] ?? $node['text'] ?? '');
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     */
    private function isPackedNavigationRouteText(array $node, ?array $parentNode, string $characters): bool
    {
        $trimmed = trim($characters);
        if ( '' === $trimmed || ! preg_match('/\s{2,}/', $characters) ) {
            return false;
        }

        if ( str_word_count($trimmed) > 24 || strlen($trimmed) > 240 ) {
            return false;
        }

        $context = strtolower((string) ($node['name'] ?? ''));
        if ( null !== $parentNode ) {
            $context .= ' ' . strtolower((string) ($parentNode['name'] ?? ''));
        }
        if ( ! preg_match('/\b(nav|navigation|menu|header|footer|link|links)\b/', $context) ) {
            return false;
        }

        $labels = preg_split('/\s{2,}/', $trimmed);
        if ( ! is_array($labels) || count($labels) < 2 ) {
            return false;
        }

        $linkable = 0;
        foreach ( $labels as $label ) {
            $label = trim((string) $label);
            if ( '' === $label ) {
                continue;
            }
            if ( $this->context->links->hasImplicitRouteForLabel($label) || null !== $this->context->links->currentPageAnchorHrefForLabel($label) ) {
                $linkable++;
            }
        }

        return $linkable >= 2 && $linkable >= (int) ceil(count($labels) / 2);
    }

    /**
     * Render source-backed Figma text lists as semantic HTML lists.
     *
     * Figma can encode an ordered/bulleted list as one TEXT node whose visible
     * characters are only the item bodies; marker data lives in TextLineData.
     * Plain text rendering drops those generated markers, so use the source line
     * metadata when every rendered line maps to a list item.
     *
     * @param array<string, mixed> $node
     * @return array{tag: string, content: string, start?: int}|null
     */
    public function sourceTextListMarkup(array $node): ?array
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        if ( $this->context->renderTextGlyphPaths && ! empty($derivedLayout['glyph_paths']) && $this->textAllowsGlyphRendering((string) ($text['characters'] ?? ''), $text) ) {
            return null;
        }

        $lines = is_array($derivedLayout['lines'] ?? null) ? array_values(array_filter($derivedLayout['lines'], 'is_array')) : array();
        if ( empty($lines) ) {
            return null;
        }

        $listKinds = array();
        foreach ( $lines as $line ) {
            $kind = $this->sourceTextLineListKind($line);
            if ( null === $kind ) {
                return null;
            }
            $listKinds[] = $kind;
        }

        $characters = isset($text['characters']) && is_scalar($text['characters'])
            ? (string) $text['characters']
            : (string) ($node['characters'] ?? $node['text'] ?? '');
        if ( '' === trim($characters) || StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $characters) ) {
            return null;
        }

        $lineItems = $this->sourceTextListLineItems($node, $text, $characters, $lines);
        if ( count($lineItems) !== count($lines) ) {
            return null;
        }

        $rootKind = $listKinds[0];
        $rootIndent = $this->sourceTextListIndent($lines[0]);
        $stack = array();
        $content = '';
        foreach ( $lineItems as $index => $lineItem ) {
            $line = $lineItem['line'];
            $kind = $listKinds[$index];
            $indent = $this->sourceTextListIndent($line);
            $item = $this->sourceTextListItemHtml($lineItem['html']);
            if ( '' === $item || $indent < $rootIndent ) {
                return null;
            }

            if ( $lineItem['continues_previous'] && ! empty($stack) ) {
                $current = $stack[count($stack) - 1];
                if ( $indent === $current['indent'] && $kind === $this->sourceTextListKindForTag($current['tag']) ) {
                    $content .= '<br>' . $item;
                    continue;
                }
            }

            while ( ! empty($stack) && $indent < $stack[count($stack) - 1]['indent'] ) {
                $content .= '</li></' . $stack[count($stack) - 1]['tag'] . '>';
                array_pop($stack);
            }

            if ( empty($stack) ) {
                if ( $indent !== $rootIndent || $kind !== $rootKind ) {
                    return null;
                }
            } elseif ( $indent > $stack[count($stack) - 1]['indent'] ) {
                $tag = 'ordered' === $kind ? 'ol' : 'ul';
                $content .= '<' . $tag . $this->sourceNestedListAttributes($tag, $line) . '>';
                $stack[] = array('indent' => $indent, 'tag' => $tag);
            } elseif ( $kind !== $this->sourceTextListKindForTag($stack[count($stack) - 1]['tag']) ) {
                $content .= '</li></' . $stack[count($stack) - 1]['tag'] . '>';
                array_pop($stack);
                if ( empty($stack) || $indent !== $stack[count($stack) - 1]['indent'] ) {
                    return null;
                }
                $tag = 'ordered' === $kind ? 'ol' : 'ul';
                $content .= '<' . $tag . $this->sourceNestedListAttributes($tag, $line) . '>';
                $stack[] = array('indent' => $indent, 'tag' => $tag);
            } else {
                $content .= '</li>';
            }

            if ( empty($stack) ) {
                $tag = 'ordered' === $kind ? 'ol' : 'ul';
                $content .= '<' . $tag . $this->sourceNestedListAttributes($tag, $line) . '>';
                $stack[] = array('indent' => $indent, 'tag' => $tag);
            }
            $content .= '<li>' . $item;
        }

        while ( ! empty($stack) ) {
            $content .= '</li></' . $stack[count($stack) - 1]['tag'] . '>';
            array_pop($stack);
        }

        $tag = 'ordered' === $rootKind ? 'ol' : 'ul';
        $open = '<' . $tag . $this->sourceNestedListAttributes($tag, $lines[0]) . '>';
        $close = '</' . $tag . '>';
        if ( str_starts_with($content, $open) && str_ends_with($content, $close) ) {
            $content = substr($content, strlen($open), -strlen($close));
        }

        $result = array(
            'tag'     => $tag,
            'content' => $content,
        );

        if ( 'ol' === $tag ) {
            $start = $this->sourceTextListStart($lines[0]);
            if ( null !== $start && 1 !== $start ) {
                $result['start'] = $start;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function sourceTextListIndent(array $line): int
    {
        return isset($line['indentation_level']) && is_numeric($line['indentation_level']) ? max(0, (int) $line['indentation_level']) : 0;
    }

    private function sourceTextListKindForTag(string $tag): string
    {
        return 'ol' === $tag ? 'ordered' : 'unordered';
    }

    /**
     * @param array<string, mixed> $line
     */
    private function sourceNestedListAttributes(string $tag, array $line): string
    {
        $attributes = ' style="list-style:' . ( 'ol' === $tag ? 'decimal' : 'disc' ) . ';padding-left:1.5em"';
        if ( 'ol' === $tag ) {
            $start = $this->sourceTextListStart($line);
            if ( null !== $start && 1 !== $start ) {
                $attributes .= ' start="' . $this->context->valueFormatter()->sanitizeAttribute((string) $start) . '"';
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $text
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array{line: array<string, mixed>, html: string, continues_previous: bool}>
     */
    private function sourceTextListLineItems(array $node, array $text, string $characters, array $lines): array
    {
        $lineHtml = $this->sourceTextListLineHtml($node, $text, $characters, count($lines));
        if ( count($lineHtml) !== count($lines) ) {
            return array();
        }

        $hardBreakBefore = $this->sourceTextListHardBreakBeforeMap($text, $characters, count($lines));
        $items = array();
        foreach ( $lines as $index => $line ) {
            $continuesPrevious = $index > 0
                && false === ($line['is_first_line_of_list'] ?? null)
                && false === ($hardBreakBefore[$index] ?? true);
            $items[] = array(
                'line'               => $line,
                'html'               => $lineHtml[$index],
                'continues_previous' => $continuesPrevious,
            );
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $text
     * @return array<int, bool>
     */
    private function sourceTextListHardBreakBeforeMap(array $text, string $characters, int $lineCount): array
    {
        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        $baselines = is_array($derivedLayout['baselines'] ?? null) ? $derivedLayout['baselines'] : array();
        if ( count($baselines) !== $lineCount ) {
            return array_fill(0, $lineCount, true);
        }

        $hardBreakBefore = array_fill(0, $lineCount, true);
        for ( $index = 1; $index < $lineCount; $index++ ) {
            $previous = is_array($baselines[$index - 1] ?? null) ? $baselines[$index - 1] : array();
            if ( ! isset($previous['endCharacter']) || ! is_numeric($previous['endCharacter']) ) {
                continue;
            }
            $offset = (int) $previous['endCharacter'];
            $hardBreakBefore[$index] = "\n" === mb_substr($characters, $offset, 1);
        }

        return $hardBreakBefore;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $text
     * @return array<int, string>
     */
    private function sourceTextListLineHtml(array $node, array $text, string $characters, int $lineCount): array
    {
        $segments = is_array($text['segments'] ?? null) ? $text['segments'] : array();
        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        $baselines = is_array($derivedLayout['baselines'] ?? null) ? $derivedLayout['baselines'] : array();
        if ( ! empty($segments) && count($baselines) === $lineCount ) {
            $lines = array();
            foreach ( $baselines as $baseline ) {
                if ( ! is_array($baseline) || ! isset($baseline['firstCharacter'], $baseline['endCharacter']) || ! is_numeric($baseline['firstCharacter']) || ! is_numeric($baseline['endCharacter']) ) {
                    return array();
                }
                $lines[] = $this->sourceTextListSegmentRangeHtml($segments, (int) $baseline['firstCharacter'], (int) $baseline['endCharacter']);
            }
            return $lines;
        }

        $lineTexts = preg_split('/\R/u', $this->derivedLineBreakText($characters, $text));
        if ( ! is_array($lineTexts) || count($lineTexts) !== $lineCount ) {
            return array();
        }

        return array_map(fn (string $lineText): string => $this->context->valueFormatter()->sanitizeText($lineText), array_values($lineTexts));
    }

    /**
     * @param array<int, mixed> $segments
     */
    private function sourceTextListSegmentRangeHtml(array $segments, int $start, int $end): string
    {
        $html = '';
        $cursor = 0;
        foreach ( $segments as $segment ) {
            if ( ! is_array($segment) || ! isset($segment['characters']) || ! is_scalar($segment['characters']) ) {
                continue;
            }
            $segmentText = (string) $segment['characters'];
            $length = mb_strlen($segmentText);
            $segmentStart = $cursor;
            $segmentEnd = $cursor + $length;
            $cursor = $segmentEnd;
            if ( $segmentEnd <= $start || $segmentStart >= $end ) {
                continue;
            }
            $sliceStart = max(0, $start - $segmentStart);
            $sliceLength = min($segmentEnd, $end) - max($segmentStart, $start);
            if ( $sliceLength <= 0 ) {
                continue;
            }
            $html .= $this->segmentRunHtml(mb_substr($segmentText, $sliceStart, $sliceLength), is_array($segment['style'] ?? null) ? $segment['style'] : null);
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function sourceTextLineListKind(array $line): ?string
    {
        $lineType = strtoupper((string) ($line['line_type'] ?? ''));
        if ( '' === $lineType ) {
            return null;
        }

        if ( str_contains($lineType, 'BULLET') || str_contains($lineType, 'UNORDERED') ) {
            return 'unordered';
        }

        if ( str_contains($lineType, 'ORDER') || str_contains($lineType, 'NUMBER') ) {
            return 'ordered';
        }

        return null;
    }

    private function sourceTextListItemHtml(string $lineHtml): string
    {
        $lineHtml = trim($lineHtml);
        $lineHtml = preg_replace('/^\s*(?:[\x{2022}\x{2023}\x{25E6}\x{2043}\x{2219}\-*+]|\d+[.)])\s+/u', '', $lineHtml);

        return null === $lineHtml ? '' : trim($lineHtml);
    }

    /**
     * @param array<string, mixed> $line
     */
    private function sourceTextListStart(array $line): ?int
    {
        if ( ! isset($line['list_start_offset']) || ! is_numeric($line['list_start_offset']) ) {
            return null;
        }

        return max(1, (int) $line['list_start_offset']);
    }

    /**
     * Renders a single styled text run, wrapping it in a minimal `<span style>`
     * only when the run carries overriding style declarations. Mirrors the inline
     * segment rendering in {@see textContent} so per-character override spans
     * (color/weight/etc.) emit identically whether the text node is a single
     * element or split into per-paragraph boxes.
     *
     * @param array<string, mixed>|null $style
     */
    private function segmentRunHtml(string $characters, ?array $style): string
    {
        if ( '' === $characters ) {
            return '';
        }

        $segmentStyles = is_array($style) ? $this->context->emissionSession->textStyleDeclarationResolver()->declarations($style) : array();
        if ( empty($segmentStyles) ) {
            return $this->context->valueFormatter()->sanitizeText($characters);
        }

        return '<span style="' . $this->context->valueFormatter()->sanitizeAttribute(implode(';', $segmentStyles)) . '">' . $this->context->valueFormatter()->sanitizeText($characters) . '</span>';
    }

    /**
     * Splits a text node into per-paragraph buckets of styled runs.
     *
     * Figma encodes a hard paragraph break (the Enter key, the boundary
     * `paragraphSpacing` applies between) as a `\n` in the node's characters.
     * Soft line wraps are not present in the source characters — they are
     * recovered separately as derived baselines — so this split keys only on the
     * real `\n` separators and never treats a wrapped line as a paragraph.
     *
     * Each bucket is an ordered list of `['characters' => string, 'style' =>
     * ?array]` runs. When a styled run straddles a `\n` it is divided at the
     * break and the same style is carried into both paragraphs, so per-character
     * override spans land in the correct paragraph. Leading/trailing empty
     * paragraphs (from a stray boundary `\n`) are dropped; interior blank
     * paragraphs are preserved.
     *
     * @param array<string, mixed> $node
     * @return array<int, array<int, array{characters: string, style: array<string, mixed>|null}>>
     */
    private function paragraphBuckets(array $node): array
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $segments = is_array($text['segments'] ?? null) ? $text['segments'] : array();

        $runs = array();
        foreach ( $segments as $segment ) {
            if ( ! is_array($segment) ) {
                continue;
            }
            $segmentText = (string) ($segment['characters'] ?? '');
            if ( '' === $segmentText ) {
                continue;
            }
            $runs[] = array(
                'characters' => $segmentText,
                'style'      => is_array($segment['style'] ?? null) ? $segment['style'] : null,
            );
        }

        if ( empty($runs) ) {
            $characters = isset($text['characters']) && is_scalar($text['characters'])
                ? (string) $text['characters']
                : (string) ($node['characters'] ?? $node['text'] ?? '');
            if ( '' === $characters || StaticHtmlNodeInspector::isUnresolvedComponentPlaceholderText($node, $characters) ) {
                return array();
            }
            $runs[] = array('characters' => $characters, 'style' => null);
        }

        $paragraphs = array(array());
        foreach ( $runs as $run ) {
            $parts = explode("\n", (string) $run['characters']);
            foreach ( $parts as $index => $part ) {
                if ( $index > 0 ) {
                    $paragraphs[] = array();
                }
                if ( '' !== $part ) {
                    $paragraphs[count($paragraphs) - 1][] = array(
                        'characters' => $part,
                        'style'      => $run['style'],
                    );
                }
            }
        }

        // Drop empty paragraphs at the head and tail (a stray boundary newline),
        // while keeping interior blank paragraphs that carry a real blank line.
        while ( ! empty($paragraphs) && empty($paragraphs[0]) ) {
            array_shift($paragraphs);
        }
        while ( ! empty($paragraphs) && empty($paragraphs[count($paragraphs) - 1]) ) {
            array_pop($paragraphs);
        }

        return array_values($paragraphs);
    }

    /**
     * Whether a text node carries real paragraph spacing that can be rendered by
     * splitting it into separate per-paragraph boxes.
     *
     * Requires a positive `paragraphSpacing` and at least two real paragraphs
     * (`\n`-separated). Glyph-rendered text has no paragraph boxes to carry a
     * margin, so it is excluded and reported via {@see paragraphSpacingDiagnostic}.
     *
     * @param array<string, mixed> $node
     */
    private function shouldSplitParagraphs(array $node): bool
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        if ( ! isset($style['paragraph_spacing']) || ! is_numeric($style['paragraph_spacing']) || 0.0 >= (float) $style['paragraph_spacing'] ) {
            return false;
        }

        if ( null !== $this->textGlyphSvg($node) ) {
            return false;
        }

        return count($this->paragraphBuckets($node)) >= 2;
    }

    /**
     * Renders a multi-paragraph text node as one block element per paragraph so
     * Figma `paragraphSpacing` lands as a real `margin-bottom` between paragraphs.
     *
     * Each paragraph is a block-level `<span>` (valid inside the node's `<p>` /
     * heading container) and carries the spacing as `margin-bottom` on every
     * paragraph except the last. Inline override spans are preserved within each
     * paragraph via {@see segmentRunHtml}. Returns null when the node is not a
     * splittable multi-paragraph node, so the caller falls back to {@see
     * textContent}.
     *
     * @param array<string, mixed> $node
     */
    public function multiParagraphTextContent(array $node): ?string
    {
        if ( ! $this->shouldSplitParagraphs($node) ) {
            return null;
        }

        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        $spacing = (float) $style['paragraph_spacing'];

        $paragraphs = $this->paragraphBuckets($node);
        $last = count($paragraphs) - 1;

        $html = '';
        foreach ( $paragraphs as $index => $runs ) {
            $inner = '';
            foreach ( $runs as $run ) {
                $inner .= $this->segmentRunHtml((string) $run['characters'], $run['style']);
            }

            $styles = array('display:block');
            if ( $index < $last ) {
                $styles[] = 'margin-bottom:' . $this->context->valueFormatter()->number($spacing) . 'px';
            }

            $html .= '<span style="' . $this->context->valueFormatter()->sanitizeAttribute(implode(';', $styles)) . '">' . $inner . '</span>';
        }

        return '' === $html ? null : $html;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function textGlyphSvg(array $node): ?string
    {
        if ( ! $this->context->renderTextGlyphPaths ) {
            return null;
        }

        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        $glyphPaths = is_array($derivedLayout['glyph_paths'] ?? null) ? $derivedLayout['glyph_paths'] : array();
        if ( empty($glyphPaths) ) {
            return null;
        }

        $label = isset($text['characters']) && is_scalar($text['characters']) ? (string) $text['characters'] : (string) ($node['characters'] ?? $node['text'] ?? '');
        if ( ! $this->textAllowsGlyphRendering($label, $text) ) {
            return null;
        }

        $size = is_array($derivedLayout['size'] ?? null) ? $derivedLayout['size'] : array();
        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($size['width']) && is_numeric($size['width']) ? (float) $size['width'] : ( isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : 0.0 );
        $height = isset($size['height']) && is_numeric($size['height']) ? (float) $size['height'] : ( isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : 0.0 );
        if ( 0.0 >= $width || 0.0 >= $height ) {
            return null;
        }

        $paths = '';
        $cursors = array();
        foreach ( $glyphPaths as $glyphPath ) {
            if ( ! is_array($glyphPath) ) {
                continue;
            }

            $fontSize = isset($glyphPath['fontSize']) && is_numeric($glyphPath['fontSize']) ? (float) $glyphPath['fontSize'] : $this->textGlyphFallbackFontSize($text);
            $baseline = $this->textGlyphBaseline($glyphPath, $derivedLayout);
            $baselineKey = (string) $baseline['index'];
            if ( ! isset($cursors[$baselineKey]) ) {
                $cursors[$baselineKey] = $baseline['x'];
            }
            $x = isset($glyphPath['position_x']) && is_numeric($glyphPath['position_x']) ? (float) $glyphPath['position_x'] : ( isset($glyphPath['x']) && is_numeric($glyphPath['x']) ? (float) $glyphPath['x'] : (float) $cursors[$baselineKey] );
            $y = isset($glyphPath['position_y']) && is_numeric($glyphPath['position_y']) ? (float) $glyphPath['position_y'] : ( isset($glyphPath['y']) && is_numeric($glyphPath['y']) ? (float) $glyphPath['y'] : $baseline['y'] );
            $transform = 'translate(' . $this->context->valueFormatter()->number($x) . ' ' . $this->context->valueFormatter()->number($y) . ')';
            if ( 0.0 < $fontSize ) {
                $transform .= ' scale(' . $this->context->valueFormatter()->number($fontSize) . ' -' . $this->context->valueFormatter()->number($fontSize) . ')';
            }
            if ( isset($glyphPath['advance']) && is_numeric($glyphPath['advance']) ) {
                $cursors[$baselineKey] += (float) $glyphPath['advance'] * ( 0.0 < $fontSize ? $fontSize : 1.0 );
            }
            if ( ! isset($glyphPath['data']) || ! is_scalar($glyphPath['data']) ) {
                continue;
            }
            if ( isset($glyphPath['character']) && is_scalar($glyphPath['character']) && '' !== (string) $glyphPath['character'] && ctype_space((string) $glyphPath['character']) ) {
                continue;
            }

            $attributes = ' d="' . $this->context->valueFormatter()->sanitizeAttribute((string) $glyphPath['data']) . '" fill="currentColor" transform="' . $transform . '"';
            $paths .= '<path' . $attributes . '></path>';
        }

        if ( '' === $paths ) {
            return null;
        }

        return '<svg class="figma-text-glyphs" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $this->context->valueFormatter()->number($width) . ' ' . $this->context->valueFormatter()->number($height) . '" width="100%" height="100%" role="img" aria-label="' . $this->context->valueFormatter()->sanitizeAttribute($label) . '" data-figma-text-glyphs="true">' . $paths . '</svg>';
    }

    /**
     * @param array<string, mixed> $text
     */
    private function textAllowsGlyphRendering(string $characters, array $text): bool
    {
        if ( $this->textNeedsDomSymbolFallback($characters) ) {
            return false;
        }

        if ( mb_strlen($characters) > 80 ) {
            return false;
        }

        if ( mb_strlen($characters) > 45 && 1 === preg_match('/[.!?。！？]$/u', trim($characters)) ) {
            return false;
        }

        if ( str_contains($characters, "\n") && ! $this->textLooksLikeDisplayText($text) ) {
            return false;
        }

        if ( ! empty($text['segments'] ?? array()) ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $text
     */
    private function textLooksLikeDisplayText(array $text): bool
    {
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        if ( isset($style['font_weight']) && is_numeric($style['font_weight']) && 700 <= (float) $style['font_weight'] ) {
            return true;
        }

        if ( isset($style['font_size']) && is_numeric($style['font_size']) && 30 <= (float) $style['font_size'] ) {
            return true;
        }

        $derivedLineHeight = $this->context->emissionSession->textSizingResolver()->derivedBaselineLineHeight($text);
        return null !== $derivedLineHeight && 36 <= $derivedLineHeight;
    }

    private function textNeedsDomSymbolFallback(string $characters): bool
    {
        return 1 === preg_match('/[✔✖✕✓✗•▪■□☑]/u', $characters);
    }

    /**
     * @param array<string, mixed> $text
     */
    private function textGlyphFallbackFontSize(array $text): float
    {
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        return isset($style['font_size']) && is_numeric($style['font_size']) ? (float) $style['font_size'] : 0.0;
    }

    /**
     * @param array<string, mixed> $glyphPath
     * @param array<string, mixed> $derivedLayout
     * @return array{index: int, x: float, y: float}
     */
    private function textGlyphBaseline(array $glyphPath, array $derivedLayout): array
    {
        $baselines = is_array($derivedLayout['baselines'] ?? null) ? $derivedLayout['baselines'] : array();
        $character = isset($glyphPath['firstCharacter']) && is_numeric($glyphPath['firstCharacter']) ? (float) $glyphPath['firstCharacter'] : null;
        foreach ( $baselines as $index => $baseline ) {
            if ( ! is_array($baseline) ) {
                continue;
            }
            $x = isset($baseline['position_x']) && is_numeric($baseline['position_x']) ? (float) $baseline['position_x'] : 0.0;
            $y = isset($baseline['position_y']) && is_numeric($baseline['position_y']) ? (float) $baseline['position_y'] : ( isset($baseline['lineAscent']) && is_numeric($baseline['lineAscent']) ? (float) $baseline['lineAscent'] : 0.0 );
            if ( null === $character || ! isset($baseline['firstCharacter'], $baseline['endCharacter']) || ! is_numeric($baseline['firstCharacter']) || ! is_numeric($baseline['endCharacter']) ) {
                return array('index' => (int) $index, 'x' => $x, 'y' => $y);
            }
            if ( $character >= (float) $baseline['firstCharacter'] && $character < (float) $baseline['endCharacter'] ) {
                return array('index' => (int) $index, 'x' => $x, 'y' => $y);
            }
        }

        return array('index' => 0, 'x' => 0.0, 'y' => 0.0);
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, string>
     */
    public function textStyles(array $node, ?array $parentNode = null, ?array $grandParentNode = null): array
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        $fallbackColor = null;
        if ( ! isset($style['color']) ) {
            $paints = is_array($node['figma_paints']['fills'] ?? null) ? $node['figma_paints']['fills'] : array();
            $fallbackColor = $this->context->emissionSession->vectorEvidence()->firstSolidPaint($paints);
        }

        return $this->context->emissionSession->textStyleDeclarationResolver()->nodeDeclarations(
            $node,
            $fallbackColor,
            $this->isSemanticListItemBodyText($node, $parentNode, $grandParentNode),
            $this->textShouldPreserveChromeSpacing($node, $parentNode, $grandParentNode),
            $this->shouldSplitParagraphs($node),
            $this->textIsAtomicSingleLineLabel($node, $text),
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     * @param array<string, mixed>|null $grandParentNode
     */
    public function isSemanticListItemBodyText(array $node, ?array $parentNode, ?array $grandParentNode): bool
    {
        if ( null === $parentNode || null === $grandParentNode || ! $this->nodeHasTextContent($node) ) {
            return false;
        }

        return $this->context->semantics->isListItemOf($parentNode, $grandParentNode) && ! $this->context->semantics->isListMarkerTextChild($node);
    }

    /** @param array<string, mixed> $node */
    private function nodeHasTextContent(array $node): bool
    {
        if ( 'TEXT' === strtoupper((string) ($node['type'] ?? '')) ) {
            return true;
        }

        if ( is_array($node['figma_text'] ?? null) && '' !== trim($this->rawDecodedText($node)) ) {
            return true;
        }

        return isset($node['characters']) && is_scalar($node['characters']) && '' !== trim((string) $node['characters']);
    }

    public function hasBodyTextNameIntent(string $lowerName): bool
    {
        foreach ( array('paragraph', 'body', 'supporting text', 'caption', 'description', 'excerpt', 'copy') as $needle ) {
            if ( str_contains($lowerName, $needle) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed>|null $parentNode
     * @param array<string, mixed>|null $grandParentNode
     */
    public function textShouldPreserveChromeSpacing(array $node, ?array $parentNode, ?array $grandParentNode): bool
    {
        $characters = $this->rawDecodedText($node);
        if ( ! preg_match('/ {2,}/', $characters) ) {
            return false;
        }

        foreach ( array($parentNode, $grandParentNode) as $candidate ) {
            if ( is_array($candidate) && $this->context->layout->isFooterChromeNode($candidate, null, 1) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports a Figma `paragraphSpacing` value that genuinely cannot be applied.
     *
     * Multi-paragraph text is normally split into per-paragraph boxes that carry
     * the spacing as `margin-bottom` ({@see multiParagraphTextContent}), so no
     * diagnostic is emitted in that case. The value is only surfaced as an `info`
     * diagnostic when the node has multiple real paragraphs but cannot be split —
     * for example glyph-rendered text, which has no paragraph boxes to carry a
     * margin. Single-paragraph nodes (including soft-wrap-only text) are ignored
     * because paragraph spacing has no paragraph boundary to apply between.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>|null
     */
    public function paragraphSpacingDiagnostic(array $node): ?array
    {
        $text = is_array($node['figma_text'] ?? null) ? $node['figma_text'] : array();
        $style = is_array($text['style'] ?? null) ? $text['style'] : array();
        if ( ! isset($style['paragraph_spacing']) || ! is_numeric($style['paragraph_spacing']) || 0.0 >= (float) $style['paragraph_spacing'] ) {
            return null;
        }

        // Spacing is actually applied as per-paragraph margins — nothing to report.
        if ( $this->shouldSplitParagraphs($node) ) {
            return null;
        }

        // Only a node with multiple real paragraphs that could not be split is a
        // genuine "not applied" case. Single-paragraph text has no boundary.
        if ( count($this->paragraphBuckets($node)) < 2 ) {
            return null;
        }

        return array(
            'severity' => 'info',
            'code'     => 'paragraph_spacing_not_applied',
            'message'  => 'Figma paragraphSpacing could not be applied: this multi-paragraph text node cannot be split into per-paragraph boxes (for example glyph-rendered text); the value is reported but not emitted as CSS.',
            'context'  => array(
                'node_id'           => (string) ($node['id'] ?? ''),
                'paragraph_spacing' => (float) $style['paragraph_spacing'],
            ),
        );
    }

    /**
     * @param array<string, mixed> $text
     */
    private function derivedLineBreakText(string $characters, array $text): string
    {
        if ( str_contains($characters, "\n") ) {
            return $characters;
        }

        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        $baselines = is_array($derivedLayout['baselines'] ?? null) ? $derivedLayout['baselines'] : array();
        if ( 2 > count($baselines) ) {
            return $characters;
        }

        $chars = preg_split('//u', $characters, -1, PREG_SPLIT_NO_EMPTY);
        if ( ! is_array($chars) || empty($chars) ) {
            return $characters;
        }

        $lines = array();
        foreach ( $baselines as $baseline ) {
            if ( ! is_array($baseline) || ! isset($baseline['firstCharacter'], $baseline['endCharacter']) || ! is_numeric($baseline['firstCharacter']) || ! is_numeric($baseline['endCharacter']) ) {
                return $characters;
            }
            $start = max(0, (int) $baseline['firstCharacter']);
            $end = min(count($chars), (int) $baseline['endCharacter']);
            if ( $end <= $start ) {
                continue;
            }
            $lines[] = implode('', array_slice($chars, $start, $end - $start));
        }

        return empty($lines) ? $characters : implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $text
     */
    public function textIsAtomicSingleLineLabel(array $node, array $text): bool
    {
        if ( $this->context->emissionSession->textSizingResolver()->hasLineBreaks($node) || $this->context->emissionSession->textSizingResolver()->hasDerivedLineBreaks($node) ) {
            return false;
        }

        $characters = trim(strip_tags($this->textContent($node)));
        if ( '' === $characters || ! str_contains($characters, ' ') || strlen($characters) > 48 ) {
            return false;
        }

        $derivedLayout = is_array($text['derived_layout'] ?? null) ? $text['derived_layout'] : array();
        if ( isset($derivedLayout['baseline_count']) && is_numeric($derivedLayout['baseline_count']) && 1 !== (int) $derivedLayout['baseline_count'] ) {
            return false;
        }

        $layout = is_array($node['layout'] ?? null) ? $node['layout'] : array();
        $sizing = strtoupper((string) ($layout['sizing_horizontal'] ?? ''));
        $textAutoResize = strtoupper((string) ($text['auto_resize'] ?? $node['text_auto_resize'] ?? ''));
        if ( ! in_array($sizing, array('HUG', ''), true) && ! in_array($textAutoResize, array('WIDTH_AND_HEIGHT', 'HEIGHT'), true) ) {
            return false;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : null;
        $lineHeight = $this->context->emissionSession->textSizingResolver()->derivedBaselineLineHeight($text);
        if ( null === $height || null === $lineHeight || $lineHeight <= 0.0 ) {
            return false;
        }

        return $height <= ( $lineHeight * 1.25 );
    }
}
