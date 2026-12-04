<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Normalizes source assets and emits image elements and generated SVG assets.
 *
 * @internal
 */
final class StaticHtmlAssets
{
    public const EXTERNAL_VECTOR_SVG_BYTES = 65536;
    private const INLINE_VECTOR_SVG_BUDGET_BYTES = 32768;

    /**
     * @var callable|null
     */
    private mixed $archiveAssetContentResolver = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $generatedAssetFiles = array();

    /**
     * @var array<string, string>
     */
    private array $generatedVectorSvgPathsByHash = array();

    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    public function resetGeneratedAssets(): void
    {
        $this->generatedAssetFiles = array();
        $this->generatedVectorSvgPathsByHash = array();
    }

    public function useArchiveAssetContentResolver(?callable $resolver): void
    {
        $this->archiveAssetContentResolver = $resolver;
    }

    /** @return array<string, array<string, mixed>> */
    public function generatedAssetFiles(): array
    {
        return $this->generatedAssetFiles;
    }

    /**
     * @param array<string, mixed> $node
     * @return array{asset_path: string|null, vector_svg: string|null, has_vector_asset_fallback: bool}
     */
    public function nodeAssetComposition(array $node, string $type, ?array $parentNode): array
    {
        $vectorSvg = $this->context->emissionSession->vectorSvgRenderer()->supportedVectorSvg($node, $type, $parentNode);
        $assetPath = $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node);
        if ( null !== $assetPath || $this->nodeHasCssMaskImage($node) ) {
            $vectorSvg = null;
        }

        return array(
            'asset_path' => $assetPath,
            'vector_svg' => $vectorSvg,
            'has_vector_asset_fallback' => ChildLayerCompositionResolver::isUnsupportedVectorType($type) && null !== $assetPath,
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, mixed>    $children
     * @return array{src: string, alt: string, scale_mode: string, background_size: string|null, background_position: string|null, object_fit: string, object_position: string, crop_rect: array<string, mixed>|null}|null
     */
    public function imageElementMetadata(array $node, string $type, array $children): ?array
    {
        if ( ! in_array($type, array('RECTANGLE', 'ROUNDED_RECTANGLE', 'FRAME', 'GROUP', 'INSTANCE'), true) ) {
            return null;
        }
        if ( ! empty(array_filter($children, 'is_array')) || '' !== trim($this->context->text->textContent($node)) || $this->nodeHasCssMaskImage($node) ) {
            return null;
        }

        $layers = $this->context->emissionSession->paintStackResolver()->nodeImagePaintLayers($node);
        $assetPath = null;
        $paint = array();
        if ( ! empty($layers) ) {
            $composedLayers = $this->context->emissionSession->paintStackResolver()->nodeComposedBackgroundLayers($node, $layers);
            if ( 1 !== count($composedLayers) || 'image' !== ($composedLayers[0]['type'] ?? null) ) {
                return null;
            }
            $assetPath = (string) ($layers[0]['path'] ?? '');
            $paint = is_array($layers[0]['paint'] ?? null) ? $layers[0]['paint'] : array();
        } else {
            $assetPath = $this->context->emissionSession->assetRegistry()->resolveAndMarkNode($node);
            if ( null !== $assetPath ) {
                $composedLayers = $this->context->emissionSession->paintStackResolver()->nodeComposedBackgroundLayers($node, array(array('path' => $assetPath, 'paint' => array())));
                if ( 1 !== count($composedLayers) || 'image' !== ($composedLayers[0]['type'] ?? null) ) {
                    return null;
                }
            }
        }
        if ( null === $assetPath || '' === $assetPath ) {
            return null;
        }

        $scaleMode = empty($paint) ? $this->nodeImageScaleMode($node) : $this->context->emissionSession->paintStackResolver()->imagePaintScaleMode($paint);
        $backgroundStyles = empty($paint) ? array() : $this->imagePaintLayerBackgroundStyles($node, $paint, $scaleMode);
        if ( ! $this->imagePaintCanRenderSemantically($scaleMode, $backgroundStyles) ) {
            return null;
        }

        return array(
            'src'                 => $assetPath,
            'alt'                 => $this->imageAltText($node, $paint),
            'scale_mode'          => $scaleMode,
            'background_size'     => isset($backgroundStyles['size']) ? (string) $backgroundStyles['size'] : null,
            'background_position' => isset($backgroundStyles['position']) ? (string) $backgroundStyles['position'] : null,
            'object_fit'          => $this->imageObjectFit($scaleMode),
            'object_position'     => $this->imageObjectPosition(isset($backgroundStyles['position']) ? (string) $backgroundStyles['position'] : null),
            'crop_rect'           => empty($paint) ? null : $this->context->emissionSession->paintStackResolver()->imagePaintCropRect($paint),
        );
    }

    /** @param array{src: string, alt: string, scale_mode: string, background_size: string|null, background_position: string|null, object_fit: string, object_position: string, crop_rect: array<string, mixed>|null} $metadata */
    public function imageElementAttributes(array $metadata): string
    {
        $attributes = ' src="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['src']) . '"';
        $attributes .= ' alt="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['alt']) . '"';
        $attributes .= ' loading="lazy" decoding="async"';
        $attributes .= ' style="object-fit:' . $this->context->valueFormatter()->sanitizeAttribute($metadata['object_fit']) . ';object-position:' . $this->context->valueFormatter()->sanitizeAttribute($metadata['object_position']) . ';background-image:none"';
        $attributes .= ' data-figma-image-fill="true" data-figma-image-rendering="semantic-img" data-figma-image-scale-mode="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['scale_mode']) . '"';
        $attributes .= ' data-figma-image-object-fit="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['object_fit']) . '" data-figma-image-object-position="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['object_position']) . '"';
        if ( null !== $metadata['background_size'] ) {
            $attributes .= ' data-figma-image-background-size="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['background_size']) . '"';
        }
        if ( null !== $metadata['background_position'] ) {
            $attributes .= ' data-figma-image-background-position="' . $this->context->valueFormatter()->sanitizeAttribute($metadata['background_position']) . '"';
        }
        if ( is_array($metadata['crop_rect']) ) {
            $attributes .= ' data-figma-image-crop-rect="' . $this->context->valueFormatter()->sanitizeAttribute((string) json_encode($metadata['crop_rect'])) . '"';
        }

        return $attributes;
    }

    /**
     * @param array{size?: string, repeat?: string, position?: string} $backgroundStyles
     */
    private function imagePaintCanRenderSemantically(string $scaleMode, array $backgroundStyles): bool
    {
        if ( empty($backgroundStyles) ) {
            return true;
        }

        $size = (string) ($backgroundStyles['size'] ?? '');
        return match ( strtoupper($scaleMode) ) {
            'FILL' => 'cover' === $size,
            'FIT' => 'contain' === $size,
            'STRETCH' => '100% 100%' === $size,
            default => false,
        };
    }

    private function imageObjectFit(string $scaleMode): string
    {
        return match ( strtoupper($scaleMode) ) {
            'FIT' => 'contain',
            'STRETCH' => 'fill',
            'TILE' => 'none',
            default => 'cover',
        };
    }

    private function imageObjectPosition(?string $backgroundPosition): string
    {
        if ( null === $backgroundPosition || '' === trim($backgroundPosition) ) {
            return 'center';
        }

        return $backgroundPosition;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $paint
     */
    private function imageAltText(array $node, array $paint): string
    {
        foreach ( array('altText', 'alt', 'description', 'name', 'imageName') as $key ) {
            if ( isset($paint[$key]) && is_scalar($paint[$key]) && '' !== trim((string) $paint[$key]) ) {
                return $this->humanImageLabel((string) $paint[$key]);
            }
        }

        return $this->humanImageLabel((string) ($node['name'] ?? ''));
    }

    private function humanImageLabel(string $value): string
    {
        $label = preg_replace('/\.(jpe?g|png|gif|webp|svg)$/i', '', $value) ?? $value;
        $label = preg_replace('/[-_]+/', ' ', $label) ?? $label;
        $label = preg_replace('/\s+/', ' ', $label) ?? $label;
        return trim($label);
    }

    /** @param array<string, mixed> $node */
    private function nodeHasCssMaskImage(array $node): bool
    {
        $path = $node['_figma_css_mask_image_path'] ?? null;
        return is_string($path) && $this->context->emissionSession->assetRegistry()->isUsedArtifactPath($path);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function hasStrokePaint(array $node): bool
    {
        foreach ( array('figma_paints', 'strokes', 'strokePaints') as $key ) {
            $paints = $node[$key] ?? null;
            if ( ! is_array($paints) ) {
                continue;
            }

            if ( 'figma_paints' === $key ) {
                $paints = $paints['strokes'] ?? array();
            }

            if ( ! empty($paints) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Figma can include structural vector layers whose own paints are explicitly
     * invisible because the visible output is supplied by a sibling mask/fill layer.
     * Treat those layers like source scaffolding, not failed vector output.
     *
     * @param array<string, mixed> $node
     */
    public function isNonRenderingVectorLayer(array $node): bool
    {
        $type = strtoupper((string) ($node['type'] ?? ''));
        if ( ! ChildLayerCompositionResolver::isUnsupportedVectorType($type) || $this->context->emissionSession->childLayerCompositionResolver()->isMaskOperatorNode($node) ) {
            return false;
        }

        return $this->hasExplicitInvisiblePaintCollections($node) && ! ChildLayerCompositionResolver::hasVisiblePaintCollection($node);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function hasExplicitInvisiblePaintCollections(array $node): bool
    {
        $foundPaint = false;
        foreach ( array('fillPaints', 'fills', 'strokePaints', 'strokes') as $key ) {
            if ( ! is_array($node[$key] ?? null) ) {
                continue;
            }

            foreach ( $node[$key] as $paint ) {
                if ( ! is_array($paint) ) {
                    continue;
                }
                $foundPaint = true;
                if ( false !== ($paint['visible'] ?? true) && ((isset($paint['opacity']) && is_numeric($paint['opacity'])) ? (float) $paint['opacity'] > 0.0 : true) ) {
                    return false;
                }
            }
        }

        return $foundPaint;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $parentNode
     */
    public function isComposedVectorChild(array $node, array $parentNode): bool
    {
        if ( ! ChildLayerCompositionResolver::isUnsupportedVectorType(strtoupper((string) ($node['type'] ?? ''))) ) {
            return false;
        }

        $parentType = strtoupper((string) ($parentNode['type'] ?? ''));
        return ChildLayerCompositionResolver::isUnsupportedVectorType($parentType) && null !== $this->context->emissionSession->vectorSvgRenderer()->supportedVectorSvg($parentNode, $parentType, null);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function hasImagePaintEvidence(array $node): bool
    {
        if ( is_array($node['image'] ?? null) ) {
            return true;
        }

        $paints = is_array($node['paints'] ?? null) ? $node['paints'] : array();
        foreach ( array('fills', 'background') as $paintKey ) {
            foreach ( is_array($paints[$paintKey] ?? null) ? $paints[$paintKey] : array() as $paint ) {
                if ( is_array($paint) && 'IMAGE' === strtoupper((string) ($paint['type'] ?? '')) ) {
                    return true;
                }
            }
        }

        foreach ( array('fills', 'background') as $paintKey ) {
            foreach ( is_array($node[$paintKey] ?? null) ? $node[$paintKey] : array() as $paint ) {
                if ( is_array($paint) && 'IMAGE' === strtoupper((string) ($paint['type'] ?? '')) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, string>
     */
    public function imagePaintReferences(array $node): array
    {
        $references = array();
        foreach ( $this->context->emissionSession->vectorEvidence()->nodeImagePaints($node) as $paint ) {
            $references = array_merge($references, VisualLayerEvidence::paintAssetReferences($paint));
        }

        return array_values(array_unique($references));
    }

    /**
     * @param array<int, string> $styles
     * @return array<int, string>
     */
    public function mergeBoxShadowDeclarations(array $styles): array
    {
        $merged = array();
        $boxShadows = array();
        $boxShadowIndex = null;

        foreach ( $styles as $style ) {
            if ( str_starts_with($style, 'box-shadow:') ) {
                $boxShadows[] = substr($style, strlen('box-shadow:'));
                if ( null === $boxShadowIndex ) {
                    $boxShadowIndex = count($merged);
                    $merged[] = $style;
                }
                continue;
            }

            $merged[] = $style;
        }

        if ( null !== $boxShadowIndex && count($boxShadows) > 1 ) {
            $merged[$boxShadowIndex] = 'box-shadow:' . implode(',', $boxShadows);
        }

        return $merged;
    }

    /**
     * @param mixed $assets
     * @param array<int, array<string, mixed>> $diagnostics
     * @return array<int, array<string, mixed>>
     */
    public function normalizeAssets(mixed $assets, array &$diagnostics, array $roots = array()): array
    {
        $assetRegistry = $this->context->emissionSession->assetRegistry();
        $assetRegistry->reset();
        $this->context->invalidateSemanticClassifier();
        if ( ! is_array($assets) ) {
            return array();
        }

        $needed = array();
        if ( null !== $this->archiveAssetContentResolver ) {
            $stack = $roots;
            while ( array() !== $stack ) {
                $node = array_pop($stack);
                if ( ! is_array($node) ) {
                    continue;
                }
                foreach ( $assetRegistry->nodeReferences($node) as $reference ) {
                    $needed[$reference] = true;
                }
                foreach ( $node['children'] ?? array() as $child ) {
                    $stack[] = $child;
                }
            }
        }
        $files = array();
        foreach ( $assets as $key => $asset ) {
            if ( ! is_array($asset) ) {
                continue;
            }

            $id = (string) ($asset['id'] ?? $key);
            $content = $asset['content'] ?? $asset['data'] ?? null;
            $source = (string) ($asset['url'] ?? $asset['src'] ?? '');
            $mimeType = (string) ($asset['mime_type'] ?? $asset['mimeType'] ?? 'application/octet-stream');
            $decodedAsset = $this->decodeInlineAssetContent($asset, $content, $mimeType);
            $content = $decodedAsset['content'];
            $mimeType = $decodedAsset['mime_type'];

            $aliases = $assetRegistry->aliases($asset, $id);
            $referenced = array_intersect_key(array_flip($aliases), $needed) !== array();
            if ( null === $content && null !== $this->archiveAssetContentResolver && $referenced ) {
                $hydratedAsset = ($this->archiveAssetContentResolver)($asset);
                if ( is_array($hydratedAsset) ) {
                    $asset = array_merge($asset, $hydratedAsset);
                    $aliases = $assetRegistry->aliases($asset, $id);
                    $content = $asset['content'] ?? $asset['data'] ?? null;
                    $mimeType = (string) ($asset['mime_type'] ?? $asset['mimeType'] ?? $mimeType);
                    $decodedAsset = $this->decodeInlineAssetContent($asset, $content, $mimeType);
                    $content = $decodedAsset['content'];
                    $mimeType = $decodedAsset['mime_type'];
                }
            }

            if ( null === $content ) {
                if ( preg_match('/^https?:\/\//', $source) ) {
                    $diagnostics[] = array(
                        'severity' => 'warning',
                        'code'     => 'external_asset_omitted',
                        'message'  => 'External asset URL omitted from static output.',
                        'asset_id' => $id,
                    );
                }

                if ( $referenced && true === ($asset['content_omitted'] ?? false) ) {
                    $diagnostics[] = array('severity' => 'warning', 'code' => 'archive_asset_content_omitted', 'message' => 'Referenced archive asset content was omitted.', 'asset_id' => $id);
                }
                $reason = true === ($asset['content_omitted'] ?? false) ? 'archive_asset_content_omitted' : 'asset_content_unavailable';
                $assetRegistry->markUnavailable($aliases, $reason);
                continue;
            }

            $path = 'assets/' . $this->context->valueFormatter()->slug((string) ($asset['name'] ?? $id)) . '.' . $this->extensionForMimeType($mimeType);
            $file = array(
                'path'      => $path,
                'role'      => 'asset',
                'mime_type' => $mimeType,
                'content'   => (string) $content,
                'source_id' => $id,
            );

            $files[] = $file;
            $assetRegistry->register($aliases, $file);
        }

        usort(
            $files,
            static fn (array $a, array $b): int => strcmp((string) $a['path'], (string) $b['path'])
        );

        return $files;
    }

    /**
     * @param array<string, mixed> $asset
     * @return array{content: mixed, mime_type: string}
     */
    private function decodeInlineAssetContent(array $asset, mixed $content, string $mimeType): array
    {
        if ( null !== $content ) {
            return array('content' => $content, 'mime_type' => $mimeType);
        }

        foreach ( array('dataUrl', 'dataURL', 'data_url') as $key ) {
            if ( ! isset($asset[$key]) || ! is_scalar($asset[$key]) ) {
                continue;
            }

            $dataUrl = (string) $asset[$key];
            if ( 1 !== preg_match('/^data:([^;,]+)?(;base64)?,(.*)$/s', $dataUrl, $matches) ) {
                continue;
            }

            $data = rawurldecode($matches[3]);
            if ( ';base64' === ($matches[2] ?? '') ) {
                $decoded = base64_decode($data, true);
                if ( false === $decoded ) {
                    continue;
                }
                $data = $decoded;
            }

            $dataUrlMimeType = (string) ($matches[1] ?? '');
            return array(
                'content'   => $data,
                'mime_type' => '' !== $dataUrlMimeType ? $dataUrlMimeType : $mimeType,
            );
        }

        foreach ( array('content_base64', 'contentBase64', 'base64') as $key ) {
            if ( ! isset($asset[$key]) || ! is_scalar($asset[$key]) ) {
                continue;
            }

            $decoded = base64_decode((string) $asset[$key], true);
            if ( false !== $decoded ) {
                return array('content' => $decoded, 'mime_type' => $mimeType);
            }
        }

        return array('content' => null, 'mime_type' => $mimeType);
    }

    /**
     * @param array<int, array<string, mixed>> $assetFiles
     * @return array<int, array<string, mixed>>
     */
    public function assetReport(array $assetFiles): array
    {
        $assets = array();
        foreach ( $assetFiles as $file ) {
            $content = (string) ($file['content'] ?? '');
            $asset = array(
                'id'        => (string) ($file['source_id'] ?? ''),
                'path'      => (string) $file['path'],
                'mime_type' => (string) $file['mime_type'],
                'bytes'     => strlen($content),
                'hash'      => hash('sha256', $content),
            );
            if ( 'image/svg+xml' === ($file['mime_type'] ?? null) && str_starts_with((string) ($file['source_id'] ?? ''), 'generated-vector-') ) {
                $asset += $this->svgAssetMetrics($content);
            }
            $assets[] = $asset;
        }

        return $assets;
    }

    /**
     * @return array<string, mixed>
     */
    public function svgAssetMetrics(string $content): array
    {
        $pathElementCount = preg_match_all('/<path\b[^>]*>/i', $content, $pathMatches);
        $pathDataValues = array();
        foreach ( $pathMatches[0] ?? array() as $pathElement ) {
            if ( preg_match('/\bd\s*=\s*(["\'])(.*?)\1/is', (string) $pathElement, $pathDataMatch) ) {
                $pathDataValues[] = html_entity_decode((string) $pathDataMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        $pathDataBytes = array_map(static fn (string $pathData): int => strlen($pathData), $pathDataValues);
        $pathDataHashes = array_map(static fn (string $pathData): string => hash('sha256', $pathData), $pathDataValues);
        $uniquePathDataHashes = array_values(array_unique($pathDataHashes));

        return array(
            'gzip_bytes' => function_exists('gzencode') ? strlen((string) gzencode($content, 9)) : null,
            'path_element_count' => false === $pathElementCount ? 0 : $pathElementCount,
            'path_data_count' => count($pathDataValues),
            'path_data_bytes' => array_sum($pathDataBytes),
            'largest_path_data_bytes' => empty($pathDataBytes) ? 0 : max($pathDataBytes),
            'unique_path_data_count' => count($uniquePathDataHashes),
            'duplicate_path_data_count' => max(0, count($pathDataValues) - count($uniquePathDataHashes)),
            'path_data_hashes' => $uniquePathDataHashes,
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $paint
     * @return array{size: string, repeat: string, position: string}
     */
    private function imagePaintLayerBackgroundStyles(array $node, array $paint, string $scaleMode): array
    {
        $layers = array(array('type' => 'image', 'css' => '', 'paint' => $paint));
        $styles = $this->context->emissionSession->paintStackResolver()->composedBackgroundLayerStyles($node, $layers);

        return array(
            'size'     => substr($styles[0] ?? 'background-size:cover', strlen('background-size:')),
            'repeat'   => substr($styles[1] ?? 'background-repeat:no-repeat', strlen('background-repeat:')),
            'position' => substr($styles[2] ?? 'background-position:center', strlen('background-position:')),
        );
    }

    /**
     * @param array<string, mixed> $node
     */
    private function nodeImageScaleMode(array $node): string
    {
        foreach ( $this->context->emissionSession->vectorEvidence()->nodeImagePaints($node) as $paint ) {
            return $this->context->emissionSession->paintStackResolver()->imagePaintScaleMode($paint);
        }

        return 'FILL';
    }

    public function vectorSvgComposesChildren(?string $vectorSvg): bool
    {
        return null !== $vectorSvg && (str_contains($vectorSvg, 'data-figma-vector-composition="group"') || str_contains($vectorSvg, 'data-figma-boolean-operation='));
    }

    /** @param array<string, mixed> $node */
    public function shouldSuppressNonRenderableUnsupportedVectorPlaceholder(array $node, string $type, ?string $vectorSvg, bool $hasVectorAssetFallback, bool $hasRenderableVectorFallback): bool
    {
        if ( ! ChildLayerCompositionResolver::isUnsupportedVectorType($type) || null !== $vectorSvg || $hasVectorAssetFallback || $hasRenderableVectorFallback ) {
            return false;
        }
        $diagnostic = $this->context->emissionSession->vectorSvgRenderer()->vectorPlaceholderDiagnostic($node, $type);
        if ( ! empty($diagnostic['source_fields'] ?? array()) ) {
            return false;
        }
        if ( 'missing_dimensions' === ($diagnostic['reason'] ?? null) ) {
            return true;
        }

        $box = is_array($node['box'] ?? null) ? $node['box'] : array();
        $width = isset($box['width']) && is_numeric($box['width']) ? (float) $box['width'] : 0.0;
        $height = isset($box['height']) && is_numeric($box['height']) ? (float) $box['height'] : 0.0;

        return $width <= 0.0 || $height <= 0.0;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function vectorSvgMarkup(string $svg, array $node, string $type, ?array $parentNode = null): string
    {
        $decorative = $this->vectorIsDecorativeForAccessibility($node, $type, $parentNode);
        if ( $decorative ) {
            $svg = $this->decorativeVectorSvgMarkup($svg);
        } else {
            $svg = $this->labeledVectorSvgMarkup($svg, $this->vectorAccessibleLabel($node, $type, $parentNode));
        }

        $hash = hash('sha256', $svg);
        $svgBytes = strlen($svg);
        if (
            $svgBytes <= self::EXTERNAL_VECTOR_SVG_BYTES
            && ! isset($this->generatedVectorSvgPathsByHash[$hash])
            && $this->context->pageState->inlineVectorSvgBytes + $svgBytes <= self::INLINE_VECTOR_SVG_BUDGET_BYTES
        ) {
            $this->context->pageState->inlineVectorSvgBytes += $svgBytes;
            return $svg;
        }

        $path = $this->generatedVectorSvgPathsByHash[$hash] ?? null;
        if ( null === $path ) {
            $path = 'assets/vector-' . substr($hash, 0, 16) . '.svg';
            $this->generatedVectorSvgPathsByHash[$hash] = $path;
            $this->generatedAssetFiles[$path] = array(
                'path'      => $path,
                'role'      => 'asset',
                'mime_type' => 'image/svg+xml',
                'content'   => $svg,
                'source_id' => 'generated-vector-' . substr($hash, 0, 16),
            );
        }

        $label = $decorative ? '' : $this->vectorAccessibleLabel($node, $type, $parentNode);
        $decorativeAttributes = $decorative ? ' aria-hidden="true"' : '';
        $width = $this->context->layout->nodeDimension($node, 'width');
        $height = $this->context->layout->nodeDimension($node, 'height');
        $dimensionAttributes = '';
        if ( null !== $width && null !== $height ) {
            $dimensionAttributes = ' width="' . $this->context->valueFormatter()->sanitizeAttribute($this->context->valueFormatter()->number($width)) . '" height="' . $this->context->valueFormatter()->sanitizeAttribute($this->context->valueFormatter()->number($height)) . '"';
        }

        return '<img class="figma-vector-asset" src="' . $this->context->valueFormatter()->sanitizeAttribute($path) . '" alt="' . $this->context->valueFormatter()->sanitizeAttribute($label) . '"' . $dimensionAttributes . ' decoding="async" data-figma-vector="true"' . $decorativeAttributes . '>';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function vectorIsDecorativeForAccessibility(array $node, string $type, ?array $parentNode = null): bool
    {
        $name = trim((string) ($node['name'] ?? ''));
        $parentName = null !== $parentNode ? trim((string) ($parentNode['name'] ?? '')) : '';
        if ( $this->isBrandLikeNodeName($name) || $this->isBrandLikeNodeName($parentName) ) {
            return false;
        }

        if ( ! $this->isGenericVectorName($name) ) {
            return false;
        }

        if ( $this->context->layout->subtreeIsDecorativeSeparator($node) ) {
            return true;
        }

        return in_array($type, array('VECTOR', 'BOOLEAN_OPERATION', 'LINE', 'ELLIPSE', 'RECTANGLE', 'ROUNDED_RECTANGLE', 'STAR', 'POLYGON', 'REGULAR_POLYGON'), true);
    }

    private function decorativeVectorSvgMarkup(string $svg): string
    {
        $svg = preg_replace('/\srole="img"\saria-label="[^"]*"/', ' aria-hidden="true" focusable="false"', $svg, 1);
        return is_string($svg) ? $svg : '';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function vectorAccessibleLabel(array $node, string $type, ?array $parentNode = null): string
    {
        $name = trim((string) ($node['name'] ?? ''));
        $parentName = null !== $parentNode ? trim((string) ($parentNode['name'] ?? '')) : '';
        if ( $this->isBrandLikeNodeName($parentName) && $this->isGenericVectorName($name) ) {
            return $parentName;
        }

        return '' !== $name ? $name : $type;
    }

    private function labeledVectorSvgMarkup(string $svg, string $label): string
    {
        $svg = preg_replace_callback('/\saria-label="[^"]*"/', fn (): string => ' aria-label="' . $this->context->valueFormatter()->sanitizeAttribute($label) . '"', $svg, 1);
        return is_string($svg) ? $svg : '';
    }

    private function isBrandLikeNodeName(string $name): bool
    {
        $lower = strtolower($name);
        return str_contains($lower, 'logo') || str_contains($lower, 'brand');
    }

    private function isGenericVectorName(string $name): bool
    {
        return '' === $name || 1 === preg_match('/^(vector|union|subtract|intersect|exclude|ellipse|rectangle|line|polygon|star|regular polygon|group|shape|icon)(\s+\d+)?$/i', $name);
    }

    private function extensionForMimeType(string $mimeType): string
    {
        return match ( $mimeType ) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/svg+xml' => 'svg',
            'image/webp' => 'webp',
            default => 'bin',
        };
    }
}
