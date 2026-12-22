<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;
use DOMNode;

/**
 * An empty link stretched over an image is that image's link.
 *
 * `<div><img><a href style="position:absolute;inset:0"></a></div>` makes the
 * image clickable without wrapping it. Lowered on its own, the link becomes a
 * paragraph whose box covers the image block, so a click in the editor never
 * reaches the image (#8983). The image block takes the link instead, and the
 * stretched-link carrier keeps the link's whole area clickable on the front
 * end only.
 *
 * A link that shows anything, acts as more than a link, or covers its box only
 * in some states or viewports keeps its own block, as does an image whose
 * layout a link around it would change.
 */
final class OverlaidImageLinkLowering
{
    private const COVER_PROPERTIES = array('position', 'display', 'visibility', 'pointer-events', 'inset', 'top', 'right', 'bottom', 'left', 'width', 'height', 'z-index');

    private const ITEM_PROPERTIES = array(
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-inline', 'margin-block',
        'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'order', 'align-self', 'justify-self', 'place-self',
        'grid-area', 'grid-column', 'grid-row', 'min-width', 'min-height',
    );

    private const UNSTRETCHED = array('center', 'start', 'flex-start', 'end', 'flex-end');

    public function __construct(
        private readonly BlockFactory $blockFactory,
        private readonly LinkWrapperPropagator $links,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly EmptyElementFootprint $footprint,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementDescription $description
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $blocks The blocks `$parent`'s children became.
     * @return array<int, array<string, mixed>>
     */
    public function fold(DOMNode $parent, array $blocks): array
    {
        if ( 2 !== count($blocks) || ! $parent instanceof DOMElement ) {
            return $blocks;
        }
        $names = array_column($blocks, 'blockName');
        $position = array_search('core/image', $names, true);
        if ( ! is_int($position) || ! in_array('core/paragraph', $names, true) ) {
            return $blocks;
        }
        $pair = $this->imageAndLink($parent);
        if ( null === $pair ) {
            return $blocks;
        }
        [$image, $link] = $pair;
        $attrs = ArrayField::array($blocks[$position], 'attrs');
        $linkAttrs = $this->links->linkPropagationAttributes($link);
        if ( '' !== (string) ($attrs['href'] ?? '') || isset($attrs['lightbox']) || ! isset($linkAttrs['href']) || ! $this->isPlainCover($link) ) {
            return $blocks;
        }
        $className = (string) ($attrs['className'] ?? '');
        $box = $this->linkBox($image, $className);
        if ( null === $box ) {
            return $blocks;
        }

        $attrs['className'] = SourceDom::mergeClassNames($className, LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS, $this->carrier($box, $link));
        $attrs['href'] = $linkAttrs['href'];
        $attrs['linkDestination'] = 'custom';
        foreach ( array('linkTarget' => 'target', 'rel' => 'rel') as $name => $source ) {
            if ( isset($linkAttrs[$source]) ) {
                $attrs[$name] = $linkAttrs[$source];
            }
        }
        if ( '' === trim((string) ($attrs['alt'] ?? '')) ) {
            $name = trim(SourceDom::attr($link, 'aria-label')) ?: trim(SourceDom::attr($link, 'title'));
            if ( '' !== $name ) {
                $attrs['alt'] = $name;
            }
        }
        $block = $this->blockFactory->rebuild($blocks[$position], $attrs);

        // Author rules that name the image now reach it through a link.
        $projections = $this->session->authorSelectorProjectionState();
        $path = $image->getNodePath() ?? '';
        $figure = $projections->imageFigure($path);
        if ( null !== $figure ) {
            $projections->recordImageFigure($path, (string) ($block['attrs']['className'] ?? ''), $figure['anchor'], true, $figure['leafMarker']);
        }

        return array( $block );
    }

    /** @return array{0: DOMElement, 1: DOMElement}|null The parent's only content: one image and one empty link. */
    private function imageAndLink(DOMElement $parent): ?array
    {
        $image = null;
        $link = null;
        foreach ( $parent->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent) ) {
                return null;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ( 'img' === $tag && null === $image ) {
                $image = $child;
            } elseif ( 'a' === $tag && null === $link && 0 === SourceDom::childElementCount($child) && '' === trim((string) $child->textContent) ) {
                $link = $child;
            } else {
                return null;
            }
        }
        return null === $image || null === $link ? null : array( $image, $link );
    }

    /** Whether the link does nothing but link the whole box, in every state and at every viewport. */
    private function isPlainCover(DOMElement $link): bool
    {
        if ( ! $this->styleResolver->positionedLayerCoversContainingBlock($link)
            || $link->hasAttribute('id') || $link->hasAttribute('download')
            || SourceDom::hasRouteBearingDataAttributes($link)
            || array() !== $this->description->interactiveAttributes($link)
            || $this->runtimeIslands->isRuntimeDomTarget($link)
        ) {
            return false;
        }
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($link, self::COVER_PROPERTIES);
        foreach ( $declared as $values ) {
            if ( 1 < count(array_unique(array_map(self::value(...), $values))) ) {
                return false;
            }
        }
        if ( 'absolute' !== self::value($declared['position'][0] ?? '')
            || 'none' === self::value($declared['display'][0] ?? '')
            || 'hidden' === self::value($declared['visibility'][0] ?? '')
            || 'none' === self::value($declared['pointer-events'][0] ?? '')
        ) {
            return false;
        }
        $styles = $this->session->sourceStyleResolutionState();
        return ! $this->footprint->hasVisibleEmptyVisualPaint($this->styleResolver->structuralPresentationDeclarations($link), $link)
            && ! $this->footprint->subtreeHasPaintedPseudo($link, $styles->pseudoElementRules())
            && array() === $styles->matchingRules($link, 'state-families');
    }

    /**
     * The box the image's link needs so the image lays out as it did without
     * one: '' when the figure's own rule sizes it, null when none does.
     */
    private function linkBox(DOMElement $image, string $className): ?string
    {
        if ( in_array(SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS, SourceDom::tokens($className), true) ) {
            return '';
        }
        // An inline link is no containing block and no box of its own.
        if ( ! $this->styleResolver->imageBox()->imageIsFlexOrGridItem($image) ) {
            return 'display:inline!important;';
        }
        // The link becomes the item in the image's place, so it must take the
        // same size and nothing may place or stretch the image as an item.
        $conditional = $this->styleResolver->conditionalStyle();
        $parent = $image->parentNode;
        $alignment = $parent instanceof DOMElement ? ($conditional->authorDeclaredValuesAtAnyViewport($parent, array( 'align-items' ))['align-items'] ?? array()) : array();
        if ( array() === $alignment || array() !== array_diff(array_map(self::value(...), $alignment), self::UNSTRETCHED)
            || array() !== $conditional->authorDeclaredValuesAtAnyViewport($image, self::ITEM_PROPERTIES)
        ) {
            return null;
        }
        $box = 'display:block!important;';
        foreach ( $conditional->authorDeclaredValuesAtAnyViewport($image, array( 'width', 'height' )) as $axis => $values ) {
            $values = array_unique(array_map(self::value(...), $values));
            if ( ! str_contains(implode(' ', $values), '%') ) {
                continue;
            }
            if ( array( '100%' ) !== array_values($values) ) {
                return null;
            }
            $box .= $axis . ':100%!important;';
        }
        return $box;
    }

    private function carrier(string $box, DOMElement $link): string
    {
        $layer = self::value($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($link, array( 'z-index' ))['z-index'][0] ?? '');
        $layer = 1 === preg_match('/^-?\d+$/', $layer) ? $layer : '';
        $geometry = $this->session->layoutGeometryState();
        $carrier = $geometry->allocateCarrier("overlaid-image-link\n" . $box . "\n" . $layer);
        // The stretched area is pinned to the box the source link covered.
        $geometry->registerRule($carrier, ':root figure.' . $carrier . '>a{' . $box . 'position:static!important;margin:0!important;padding:0!important;border:0!important}'
            . ('' === $layer ? '' : ':root figure.' . $carrier . '>a::after{z-index:' . $layer . '}'));
        return $carrier;
    }

    private static function value(string $value): string
    {
        return CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
    }
}
