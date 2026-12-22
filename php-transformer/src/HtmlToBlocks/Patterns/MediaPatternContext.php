<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ImageDimensionResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SiblingOverlay;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use DOMElement;

final class MediaPatternContext
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly ImageUrlResolver $imageUrls,
        private readonly ImageDimensionResolver $imageDimensions,
        private readonly HtmlTransformerSession $session
    ) {
    }

    public function coverStyle(DOMElement $element): string { return $this->styleResolver->coverPresentationStyle($element); }
    /** Pattern gates need class-owned facts too, not only declarations materialized inline. */
    public function fullSourceStyle(DOMElement $element): string
    {
        $style = '';
        foreach ($this->styleResolver->resolvedPresentationDeclarations($element) as $property => $value) {
            $style .= $property . ':' . $value . ';';
        }
        return $style;
    }
    public function resolveImageUrl(string $url): string { return $this->imageUrls->resolvedAssetUrl($url); }
    /** @param array<int, string> $excludedGeometryProperties
     * @return array<string, mixed>
     */
    public function mediaTextAttributes(DOMElement $element, array $excludedGeometryProperties = array()): array
    {
        return array_merge(
            $this->styleResolver->mediaTextPresentation()->mediaTextPresentationAttributes($element, $excludedGeometryProperties),
            array( 'mediaTextImageMarker' => '' === $this->session->authorStyleAnalysis()->combinedCss()
                ? ''
                : $this->session->authorSelectorProjectionState()->ensureMediaTextImageMarker($element->getNodePath() ?? '') )
        );
    }
    /** Media-text cannot retain authored grid gutters or conditional tracks. */
    public function hasSourceOwnedGridGeometry(DOMElement $element): bool
    {
        $values = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array('display', 'grid-template-columns', 'gap', 'column-gap', 'row-gap'));
        $isGrid = isset($values['grid-template-columns'])
            || array() !== array_intersect(array('grid', 'inline-grid'), $values['display'] ?? array());
        if (! $isGrid) {
            return false;
        }
        // Leave breakpoint ownership with the source stylesheet rather than
        // substituting core/media-text's fixed 600px stacking rule.
        if (array() === $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($element, array('grid-template-columns' => 'none'))) {
            return true;
        }
        foreach (array('gap', 'column-gap', 'row-gap') as $property) {
            foreach ($values[$property] ?? array() as $value) {
                if (! in_array(strtolower(trim($value)), array('0', '0px', 'normal'), true)) {
                    return true;
                }
            }
        }
        return false;
    }
    /** Whether the source lays one child over the other at some viewport (a caption on a picture). */
    public function overlaysSiblings(DOMElement $parent, DOMElement $first, DOMElement $second): bool
    {
        return (new SiblingOverlay($this->styleResolver))->existsAtAnyViewport($parent, $first, $second);
    }
    public function mediaTextStyle(DOMElement $element): string { return $this->styleResolver->mediaTextPresentation()->mediaTextPresentationStyle($element); }
    /**
     * Whether a media/container-conditional rule varies the element's
     * `$property`: min-height, or height for a cover sized by a fixed height.
     */
    public function hasConditionalMinHeight(DOMElement $element, string $property = 'min-height'): bool { return array() === $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($element, array( $property => '0' )); }
    /**
     * Whether the source sizes the box by `aspect-ratio`, an explicit
     * `height`, a percentage block padding (a ratio box) or opposite block
     * insets at some viewport while declaring no `min-height` at any.
     */
    public function isSizedWithoutMinHeight(DOMElement $element): bool
    {
        $values = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'aspect-ratio', 'height', 'min-height', 'padding', 'padding-top', 'padding-bottom', 'position', 'inset', 'top', 'bottom' ));
        if ( isset($values['min-height']) ) {
            return false;
        }
        $sizes = static fn (string $value): bool => ! in_array(CssValueInspector::comparable($value), array( '', 'auto', 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true);
        foreach ( array( 'aspect-ratio', 'height' ) as $property ) {
            if ( array() !== array_filter($values[$property] ?? array(), $sizes) ) {
                return true;
            }
        }
        $blockPadding = array_merge($values['padding-top'] ?? array(), $values['padding-bottom'] ?? array());
        foreach ( $values['padding'] ?? array() as $padding ) {
            $sides = CssValueInspector::expandBoxShorthand($padding);
            array_push($blockPadding, $sides[0], $sides[2]);
        }
        foreach ( $blockPadding as $padding ) {
            if ( 1 === preg_match('/^(?:\d*\.)?\d+%$/', CssValueInspector::comparable($padding)) && 0.0 < (float) $padding ) {
                return true;
            }
        }
        if ( array() === array_intersect(array( 'absolute', 'fixed' ), array_map(CssValueInspector::comparable(...), $values['position'] ?? array())) ) {
            return false;
        }
        $insets = array( $values['top'] ?? array(), $values['bottom'] ?? array() );
        foreach ( $values['inset'] ?? array() as $inset ) {
            $sides = CssValueInspector::expandBoxShorthand($inset);
            $insets[0][] = $sides[0];
            $insets[1][] = $sides[2];
        }

        return array() !== array_filter($insets[0], $sizes) && array() !== array_filter($insets[1], $sizes);
    }
    /** @return array<string, string> */
    public function presentationDeclarations(DOMElement $element): array { return $this->styleResolver->resolvedPresentationDeclarations($element); }
    public function documentRootFontSize(DOMElement $element): ?float { return $this->styleResolver->typography()->documentRootFontSize($element); }
    /** @return array{width: ?float, height: ?float} */
    public function imageFixedPixelSize(DOMElement $image): array { return $this->imageDimensions->fixedPixelSize($image); }
}
