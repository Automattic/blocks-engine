<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Resolves CSS declarations for clipping and mask-image composition.
 */
final class ClipMaskStyleResolver
{
    /**
     * @param callable(array<string, mixed>): bool $containsStickyPrimary
     */
    public function __construct(
        private readonly EffectOverflowPolicy $effectOverflowPolicy,
        private readonly mixed $containsStickyPrimary,
        private readonly StaticHtmlAssetRegistry $assetRegistry,
    ) {
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, string>
     */
    public function resolve(array $node): array
    {
        $styles = array();

        if ( $this->effectOverflowPolicy->shouldHideOverflow($node, ($this->containsStickyPrimary)($node)) ) {
            $styles[] = 'overflow:hidden';
        }

        $clipPath = $node['_figma_css_clip_path'] ?? null;
        $length = '-?[0-9]+(?:\.[0-9]+)?px';
        if ( is_string($clipPath) && 1 === preg_match("/\A(?:inset\($length $length $length $length(?: round $length)?\)|ellipse\($length $length at $length $length\))\z/", $clipPath) ) {
            $styles[] = 'clip-path:' . $clipPath;
        }

        $maskPath = $node['_figma_css_mask_image_path'] ?? null;
        if ( is_string($maskPath) && $this->assetRegistry->isUsedArtifactPath($maskPath) ) {
            $styles[] = '-webkit-mask-image:url("' . $maskPath . '")';
            $styles[] = 'mask-image:url("' . $maskPath . '")';
            $styles[] = '-webkit-mask-size:100% 100%';
            $styles[] = 'mask-size:100% 100%';
            $styles[] = '-webkit-mask-repeat:no-repeat';
            $styles[] = 'mask-repeat:no-repeat';
        }

        return $styles;
    }
}
