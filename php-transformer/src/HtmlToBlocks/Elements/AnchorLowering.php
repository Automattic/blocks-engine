<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LinkedResponsiveContentBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ResponsivePropertyFamily;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Lowers anchors: image-only and linked-image anchors, responsive linked
 * content, and link wrappers around block content, including the mixed-media
 * link groups a paragraph unwraps into.
 */
final class AnchorLowering implements ButtonLinkLeftovers
{
    /** Properties with which a link draws a frame of its own around its content. */
    private const LINK_FRAME_PROPERTIES = array(
        'background', 'background-color', 'background-image',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'box-shadow', 'outline', 'transform', 'rotate', 'scale', 'translate', 'filter',
    );

    /** Declarations an image mat may make without drawing anything around its image. */
    private const IMAGE_MAT_FIT_PROPERTIES = array(
        'display', 'width', 'aspect-ratio', 'position', 'box-sizing',
        'overflow', 'overflow-x', 'overflow-y',
        'place-items', 'align-items', 'justify-items', 'place-content', 'align-content', 'justify-content',
    );

    /** Image declarations that paint outside the image's own box. */
    private const IMAGE_OUTSIDE_PAINT_PROPERTIES = array(
        'transform', 'rotate', 'scale', 'translate', 'filter', 'box-shadow', 'outline',
        'top', 'right', 'bottom', 'left', 'inset',
    );

    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly ImageLowering $imageLowering,
        private readonly ImageUrlResolver $imageUrls,
        private readonly LayoutShellLowering $layoutShells,
        private readonly LinkWrapperPropagator $linkWrapperPropagator,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly CustomImageHostLowering $customImageHosts
    ) {
    }

    public function imageBlockFromAnchor(DOMElement $anchor): ?array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( ! $this->imageLowering->isImageOnlyAnchor($anchor) ) {
            return null;
        }
        if ( '' === $href ) {
            $picture = SourceDom::firstChildElement($anchor, 'picture');
            if ( $picture instanceof DOMElement ) {
                $image = SourceDom::firstChildElement($picture, 'img');
                return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, $picture, $anchor) : null;
            }
            $image = SourceDom::firstChildElement($anchor, 'img');
            return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
        }
        if ( $this->runtimeIslands->isRuntimeDomTarget($anchor)
            || array() !== SourceDom::eventMetadata($anchor)
            || ( array() !== $this->sourceElementDescription->interactiveAttributes($anchor) && ! $this->isUnfocusableImageLink($anchor) )
            || SourceDom::hasRouteBearingDataAttributes($anchor)
        ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        $picture = SourceDom::firstChildElement($anchor, 'picture');
        $image = $picture instanceof DOMElement
            ? SourceDom::firstChildElement($picture, 'img')
            : SourceDom::firstChildElement($anchor, 'img');
        if ( $image instanceof DOMElement && SourceDom::hasRouteBearingDataAttributes($image) ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        if ( $picture instanceof DOMElement ) {
            return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, $picture, $anchor) : null;
        }
        if ( ! $image instanceof DOMElement && 0 < $anchor->getElementsByTagName('img')->length ) {
            $host = SourceDom::elementElementChildren($anchor);
            if (1 === count($host) && ($customImage = SourceDom::imageOnlyCustomElement($host[0])) instanceof DOMElement) {
                // A single retained host does not need a separate link
                // editing surface. Let core/image own the destination while
                // the host continues to own its captured presentation box.
                $media = $this->customImageHosts->nativeImageIn($host[0], $customImage, $anchor);
                if (null !== $media) {
                    return $media;
                }
            }
            // Flatten a single image nested in inert presentation boxes just as
            // a directly linked image, while retaining the outer box's styling
            // on the replacement core/image figure.
            if ( 1 === $anchor->getElementsByTagName('img')->length ) {
                $carrier = null;
                foreach ( $anchor->childNodes as $child ) {
                    if ( $child instanceof DOMElement && SourceDom::imageOnlyCarrierElement($child) instanceof DOMElement ) {
                        $carrier = $child;
                        break;
                    }
                }
                if ( $carrier instanceof DOMElement ) {
                    $image = SourceDom::imageOnlyCarrierElement($carrier);
                    $safe = true;
                    for ( $node = $image?->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
                        if ( 'picture' === strtolower($node->tagName) ) {
                            if ( $this->sourceElementClassifier->hasPictureSourceSelection($node) ) {
                                $safe = false;
                                break;
                            }
                        }
                        $customHost = ! in_array(strtolower($node->tagName), array('div', 'span', 'picture'), true);
                        if ( $customHost && ( null === SourceDom::imageOnlyCustomElement($node)
                            || null === $this->customImageHosts->nativeImageIn($node, $image) ) ) {
                            $safe = false;
                            break;
                        }
                        if ( $this->runtimeIslands->isRuntimeDomTarget($node)
                            || array() !== SourceDom::eventMetadata($node)
                            || array() !== $this->sourceElementDescription->interactiveAttributes($node)
                            || SourceDom::hasRouteBearingDataAttributes($node) ) {
                            $safe = false;
                            break;
                        }
                    }
                    if ( $safe && $image instanceof DOMElement ) {
                        $host = $image->parentNode;
                        if ( $host instanceof DOMElement && 'picture' === strtolower($host->tagName) ) {
                            $host = $host->parentNode;
                        }
                        if ( $host instanceof DOMElement && null !== SourceDom::imageOnlyCustomElement($host) ) {
                            // A link without identity of its own scopes no
                            // author rule, so core/image owns its destination
                            // as it does for a link straight around the host.
                            if ( '' !== $href && '' === trim(SourceDom::attr($anchor, 'class') . SourceDom::attr($anchor, 'id')) ) {
                                $boxes = array();
                                for ( $node = $host->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
                                    array_unshift($boxes, $node);
                                }
                                $media = $this->customImageHosts->linkedNativeImageThroughBoxes($boxes, $host, $image, $anchor);
                                if ( null !== $media ) {
                                    return $media;
                                }
                            }
                            $media = $this->customImageHosts->nativeImageIn($host, $image);
                            if ( null !== $media ) {
                                // The custom-host block already retains the host and
                                // picture. Keep every outer presentation box as well,
                                // in source order, rather than flattening the chain.
                                $wrappers = array();
                                for ( $node = $host->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                                    array_unshift($wrappers, $node);
                                    if ( $node->isSameNode($anchor) ) {
                                        break;
                                    }
                                }
                                return $this->layoutShells->blockForElements($wrappers, array($media), $anchor);
                            }
                        }
                        if ( '' !== $href && $this->linkIdentityScopesImageBox($anchor, $carrier) ) {
                            return $this->linkedSizedImageBoxBlock($anchor, $image, $carrier, $href);
                        }
                        if ( '' !== $href && $this->linkFramesImageBox($anchor) ) {
                            return $this->framedLinkedImageBoxBlock($anchor, $image, $carrier)
                                ?? $this->linkedSizedImageBoxBlock($anchor, $image, $carrier, $href);
                        }
                        return $this->imageLowering->convertImage($image, $carrier, null, $anchor);
                    }
                }
            }
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
    }

    /** @return array<string, mixed>|null */
    public function linkedResponsiveContentBlockFromAnchor(DOMElement $anchor): ?array
    {
        $attrs = (new LinkedResponsiveContentProjector(
            $this->styleResolver,
            $this->imageUrls->sourceUrl(...),
            $this->imageUrls->resolvedAssetUrl(...),
            fn (string $url): int => (int) ($this->imageLowering->assetMetadataImageAttributes($url)['id'] ?? 0),
            $this->runtimeIslands,
            fn (DOMElement $element): bool => array() !== SourceDom::eventMetadata($element),
            fn (DOMElement $element): bool => array() !== $this->sourceElementDescription->interactiveAttributes($element),
        ))->project($anchor);
        if ( null === $attrs ) {
            return null;
        }

        $generator = new LinkedResponsiveContentBlockGenerator();
        $this->session->requireGeneratedBlockRegistry()->register(LinkedResponsiveContentBlockGenerator::class, $generator->definition($this->session->requireGeneratedBlockRegistry()->namespace()));
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($this->session->requireGeneratedBlockRegistry()->blockName(LinkedResponsiveContentBlockGenerator::LOCAL_NAME), $generator->commentAttributes($attrs), $markup);
    }

    /**
     * A paragraph that only wraps one anchor mixing an image with text is not
     * RichText — RichText rejects images — but it is not an unsupported
     * fragment either. The container conversion path turns the same anchor
     * shape into a link-wrapper group: an image block plus text blocks with
     * the anchor propagated onto them. Offer the paragraph that same lowering
     * before its RichText gate rejects the image as a core/html island.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function mixedMediaLinkGroupFromParagraph(DOMElement $paragraph, array &$fallbacks): ?array
    {
        $anchor = null;
        foreach ( $paragraph->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( $anchor instanceof DOMElement || 'a' !== strtolower($child->tagName) ) {
                    return null;
                }
                $anchor = $child;
                continue;
            }
            if ( '' !== trim($child->textContent ?? '') ) {
                return null;
            }
        }

        if ( ! $anchor instanceof DOMElement
            || $this->imageLowering->isImageOnlyAnchor($anchor)
            || '' === trim($anchor->textContent ?? '')
            || 0 === $anchor->getElementsByTagName('img')->length
        ) {
            return null;
        }

        $linkedContent = $this->linkedResponsiveContentBlockFromAnchor($anchor);
        if ( null !== $linkedContent ) {
            if ( '' === trim(SourceDom::attr($paragraph, 'class')) && '' === trim(SourceDom::attr($paragraph, 'id')) && '' === trim(SourceDom::attr($paragraph, 'style')) ) {
                return $linkedContent;
            }

            return $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($paragraph), array( $linkedContent ), $paragraph);
        }

        $group = $this->convertLinkWrapperGroup($anchor, $fallbacks);
        if ( null === $group ) {
            return null;
        }

        // The paragraph is the box this group replaces. Its presentation leads
        // so source selectors addressing the paragraph keep a styled host; the
        // unwrapped anchor's own presentation fills the attributes it alone set.
        $attrs         = (array) ($group['attrs'] ?? array());
        $paragraphAttrs = $this->styleResolver->presentationAttributes($paragraph);
        if ( isset($attrs['style'], $paragraphAttrs['style']) && is_array($attrs['style']) && is_array($paragraphAttrs['style']) ) {
            $attrs['style'] = array_merge($attrs['style'], $paragraphAttrs['style']);
            unset($paragraphAttrs['style']);
        }
        $group['attrs'] = array_merge($attrs, $paragraphAttrs);

        return $group;
    }

    /**
     * Card thumbnails mark their link tabindex="-1" so keyboard users meet only
     * the title link to the same URL. core/image cannot store a link tabindex,
     * so an image-only link that opts out of focus lowers natively and drops it.
     * A link also hidden from assistive technology stays retained: lowering it
     * would expose a hidden duplicate link, not just add a tab stop.
     */
    private function isUnfocusableImageLink(DOMElement $anchor): bool
    {
        return 'a' === strtolower($anchor->tagName)
            && '-1' === trim(SourceDom::attr($anchor, 'tabindex'))
            && ! SourceDom::isAriaHidden($anchor)
            && 1 === $anchor->getElementsByTagName('img')->length;
    }

    /**
     * Whether a link with its own identity (class or id) wraps an image-only
     * box that an authored rule sizes through its ancestry (`.card .art{height}`).
     * The box must then keep sitting inside the link rather than becoming the
     * figure around it, where that rule no longer matches. A rule that reads
     * only the box (`.mat{width:100%}`) still matches the figure.
     */
    private function linkIdentityScopesImageBox(DOMElement $anchor, DOMElement $box): bool
    {
        if ( '' === trim(SourceDom::attr($anchor, 'class') . SourceDom::attr($anchor, 'id')) ) {
            return false;
        }
        $rules = $this->session->sourceStyleResolutionState();
        foreach ( $rules->matchingRules($box, 'static-conditional') as $rule ) {
            if ( CssSelectorMatcher::dependsOnlyOnSubject($rules->parsedSelector((string) ($rule['selector'] ?? ''))) ) {
                continue;
            }
            foreach ( array( 'width', 'height', 'max-width', 'max-height', 'min-width', 'min-height', 'aspect-ratio' ) as $property ) {
                $value = CssValueInspector::comparable((string) ($rule['declarations'][$property] ?? ''));
                if ( '' !== $value && ! in_array($value, array( 'auto', 'none', 'initial', 'unset', 'inherit' ), true) ) {
                    return true;
                }
            }
        }

        return $this->linkSizesRatioBox($anchor, $box);
    }

    /**
     * Whether the link draws a frame of its own around the image box: paint,
     * a border, padding or a transform. Folding the link into core/image as
     * `figure.box > a > img` would draw that frame inside the box it frames
     * (and clip it there). The image-link swap only neutralizes the moved
     * link's display, position and size.
     */
    private function linkFramesImageBox(DOMElement $anchor): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, self::LINK_FRAME_PROPERTIES);
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                $frames = match ( true ) {
                    str_starts_with($property, 'background') => CssValueInspector::backgroundPaints($value),
                    str_starts_with($property, 'border') => $this->sourceElementClassifier->isVisibleEmptyVisualBorder($value),
                    str_starts_with($property, 'padding') => CssValueInspector::isNonZero($value),
                    default => $this->sourceElementClassifier->isNonNeutralVisualTopologyDeclaration($property, $value),
                };
                if ( $frames ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Percentage padding (the `padding-bottom:75%` ratio box) resolves against
     * the containing block's width. A block-level link is that containing
     * block in the source; once the box becomes the figure around the link,
     * the link's parent is, and the ratio follows the wrong width. An inline
     * link never was the containing block, so folding it changes nothing.
     * Display is read at any viewport: a device copy may only state it in
     * its own media rule.
     */
    private function linkSizesRatioBox(DOMElement $anchor, DOMElement $box): bool
    {
        $displays = fn (DOMElement $element): array => array_map(
            CssValueInspector::comparable(...),
            $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array()
        );
        $parent = $anchor->parentNode;
        $blockLevel = array() !== array_diff($displays($anchor), array( 'inline', 'contents', 'none' ))
            || ( $parent instanceof DOMElement && array() !== preg_grep('/(?:^|-)(?:flex|grid)$/', $displays($parent)) );
        if ( ! $blockLevel ) {
            return false;
        }
        foreach ( $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations($box) as $property => $value ) {
            if ( str_starts_with($property, 'padding') && str_contains($value, '%') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lower `a > sized box > img` in source order: the anchor stays the outer
     * link (a layout-shell wrapper, as for flow-content anchors) around the
     * core/image whose figure is the sized box. Folding the link into the
     * image instead yields `figure.box > a > img`, inverting the ancestry
     * that descendant selectors written against the source rely on.
     *
     * @return array<string, mixed>|null
     */
    private function linkedSizedImageBoxBlock(DOMElement $anchor, DOMElement $image, DOMElement $box, string $href): ?array
    {
        // A ratio box keeps its own box, lowered as it would be without the
        // link, so its padding and the image it fills both stay authored.
        $fallbacks = array();
        $imageBlock = $this->linkSizesRatioBox($anchor, $box)
            ? $this->tree->element($box, $fallbacks, true)
            : $this->imageLowering->convertImage($image, $box);
        if ( null === $imageBlock ) {
            return null;
        }
        $anchor->setAttribute('href', $href);

        return $this->layoutShells->blockForElements(array( $anchor ), array( $imageBlock ), $anchor);
    }

    /**
     * Lower `a.frame > box > img` with the link's frame kept outside the box.
     * A box that only mats the image adds nothing around it, so the frame is
     * the core/image figure itself (`figure.frame > a.box > img`). Otherwise
     * the link's box becomes a core/group around the core/image whose figure
     * is the image box. Either way the link moves onto the image, which is
     * then the link's whole content, so an unnamed image takes its name.
     *
     * @return array<string, mixed>|null
     */
    private function framedLinkedImageBoxBlock(DOMElement $anchor, DOMElement $image, DOMElement $box): ?array
    {
        $linkAttrs = $this->linkWrapperPropagator->linkPropagationAttributes($anchor);
        $linkAttrs['imageAlt'] = $this->imageLowering->imageLinkAccessibleName($anchor, $image);
        $mat = $this->imageMatPaint($image, $box);
        if ( null !== $mat ) {
            // The figure is the link's frame. The mat's classes ride the
            // box-less link inside it, so rules keyed on the mat
            // (`.frame .mat img`) still select the image.
            $children = array( $this->imageLowering->convertImage($image, $anchor, null, null, false, array_merge($this->linkBoxCarrierClasses($anchor), array( $mat ))) );
            $matLink = $linkAttrs + array( 'linkClass' => SourceDom::mergeClassNames(
                SourceDom::attr($box, 'class'),
                ...$this->session->authorSelectorProjectionState()->sourceProjectionMarkersForPath($box->getNodePath() ?? '')
            ) );
            if ( null !== $children[0] && $this->linkWrapperPropagator->propagateLinkWrapper($children, $matLink) ) {
                return $children[0];
            }
        }
        $children = array( $this->imageLowering->convertImage($image, $box) );
        if ( null === $children[0] || ! $this->linkWrapperPropagator->propagateLinkWrapper($children, $linkAttrs) ) {
            return null;
        }

        $attrs = $this->styleResolver->presentationAttributes($anchor);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$this->linkBoxCarrierClasses($anchor));

        return $this->blocks->createBlock('core/group', $attrs, $children, $anchor);
    }

    /**
     * When the box only mats the image, the figure carrier that keeps the
     * mat-classed link box-less and paints the mat's background behind the
     * image; null when the box draws anything else.
     *
     * A mat is a block-level box whose only content is an image filling it
     * exactly: the image is 100% of its width, and the box's height is the
     * image's (no ratio of its own, or the same ratio the image keeps). Its
     * declarations are limited to that fit, its alignment and overflow (with
     * nothing outside the image to align or clip) and paint behind the
     * image, plus transition timing (nothing ever changes on the mat for it to
     * animate). The image's box is then the mat's box, so core/image can be the
     * link's frame around the image alone, with the mat's paint on the image.
     */
    private function imageMatPaint(DOMElement $image, DOMElement $box): ?string
    {
        if ( ! $image->parentNode?->isSameNode($box) || ! $box->parentNode instanceof DOMElement ) {
            return null;
        }
        foreach ( array( $box, $box->parentNode ) as $parent ) {
            foreach ( $parent->childNodes as $child ) {
                if ( ( $child instanceof DOMElement && ! $child->isSameNode($image) && ! $child->isSameNode($box) )
                    || ( $child instanceof \DOMText && '' !== trim($child->textContent) ) ) {
                    return null;
                }
            }
        }
        $conditional = $this->styleResolver->conditionalStyle();
        $values = static fn (array $declared, string $property): array => array_values(array_unique(array_map(
            static fn (string $value): string => str_replace(' ', '', CssValueInspector::comparable($value)),
            $declared[ $property ] ?? array()
        )));
        $within = static fn (array $declared, string $property, array $allowed): bool => array() === array_diff($values($declared, $property), $allowed);

        $boxDeclared = $conditional->authorDeclaredValuesAtAnyViewport($box, null);
        $imageDeclared = $conditional->authorDeclaredValuesAtAnyViewport($image, null);
        $ratio = array_values(array_diff($values($boxDeclared, 'aspect-ratio'), array( 'auto' )));
        $display = $values($boxDeclared, 'display');
        $blockified = array() !== $display && array() === array_diff($display, array( 'grid', 'flex' ));
        if ( ( array() === $display && 'div' !== strtolower($box->tagName) )
            || ! $within($boxDeclared, 'display', array( 'block', 'flow-root', 'grid', 'flex' ))
            || ( ! $blockified && array( 'block' ) !== $values($imageDeclared, 'display') )
            || ! $within($boxDeclared, 'width', array( 'auto', '100%' ))
            || ! $within($boxDeclared, 'position', array( 'static', 'relative' ))
            || count($ratio) > 1
            || array( '100%' ) !== $values($imageDeclared, 'width')
            || $ratio !== array_values(array_diff($values($imageDeclared, 'aspect-ratio'), array( 'auto' )))
            || ! $within($imageDeclared, 'height', array( 'auto' ))
            || ! $within($imageDeclared, 'position', array( 'static', 'relative' )) ) {
            return null;
        }
        // The box's overflow now clips at the frame's padding edge, so the
        // image must not paint outside its own box, in any state; the box's
        // own state rules would paint a box that no longer exists.
        foreach ( $imageDeclared as $property => $declared ) {
            if ( str_starts_with($property, 'margin') ? ! $within($imageDeclared, $property, array( '0', '0px', '0auto', 'auto' ))
                : in_array($property, self::IMAGE_OUTSIDE_PAINT_PROPERTIES, true) && ! $within($imageDeclared, $property, array( 'none' )) ) {
                return null;
            }
        }
        $rules = $this->session->sourceStyleResolutionState();
        if ( array() !== $rules->matchingRules($box, 'state-families') ) {
            return null;
        }
        $outside = array_map(ResponsivePropertyFamily::of(...), array_merge(self::IMAGE_OUTSIDE_PAINT_PROPERTIES, array( 'margin', 'width', 'height', 'aspect-ratio' )));
        foreach ( $rules->matchingRules($image, 'state-families') as $rule ) {
            if ( array() !== array_intersect($outside, array_keys((array) ($rule['families'] ?? array()))) ) {
                return null;
            }
        }
        $paint = array();
        foreach ( $boxDeclared as $property => $declared ) {
            // Transition timing paints nothing by itself, and the mat has no
            // state rule (checked above) whose change it could animate.
            if ( str_starts_with($property, '--') || str_starts_with($property, 'transition')
                || in_array($property, self::IMAGE_MAT_FIT_PROPERTIES, true) ) {
                continue;
            }
            if ( ! str_starts_with($property, 'background') ) {
                return null;
            }
            $value = $values($boxDeclared, $property);
            if ( 1 !== count($value) ) {
                return null;
            }
            $paint[ $property ] = $this->styleResolver->customProperties->resolve(trim(end($declared)), $box);
        }
        // The link carrying the mat's classes must not draw the mat again.
        $geometry = $this->session->layoutGeometryState();
        $carrier = $geometry->allocateCarrier('image-mat:' . serialize($paint));
        $rule = ':root figure.' . $carrier . '>a{display:contents!important}';
        if ( array() !== $paint ) {
            $rule .= ':root figure.' . $carrier . '>a>img{' . implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($paint), $paint)) . '}';
        }
        $geometry->registerRule($carrier, $rule);

        return $carrier;
    }

    /**
     * The link now lives on the group's children, so the group is the
     * anchor's box. An author rule that selects the anchor (a card link laid
     * out as a flex column) must follow it onto the group via a semantic marker.
     *
     * @return list<string>
     */
    private function linkBoxCarrierClasses(DOMElement $anchor): array
    {
        $path = $anchor->getNodePath() ?? '';
        $projections = $this->session->authorSelectorProjectionState();
        if ( '' === $path || ! $projections->isControlPath($path) ) {
            return array();
        }

        return $projections->semanticCarrierClasses($projections->ensureSemanticMarker($path), $path);
    }

    /**
     * @return array<string, string>
     */
    private function cardLinkAttributes(DOMElement $anchor): array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( '' === $href ) {
            return array();
        }

        return array_filter(array(
            'href'      => $href,
            'target'    => SourceDom::attr($anchor, 'target'),
            'rel'       => SourceDom::attr($anchor, 'rel'),
            'ariaLabel' => SourceDom::attr($anchor, 'aria-label'),
        ), static fn (string $value): bool => '' !== trim($value));
    }

    /**
     * Record a content-wrapping anchor whose link could not be preserved on any
     * native link-bearing inner block, because the resulting core/group exposes
     * no native link attribute of its own (#260). The link details (selector +
     * href) are captured for diagnostics so the navigation loss is detectable
     * and a downstream repair loop can act on it, rather than the link being
     * silently dropped.
     */
    private function recordDroppedLinkWrapper(DOMElement $anchor): void
    {
        $link = $this->cardLinkAttributes($anchor);
        if ( array() === $link ) {
            return;
        }

        $this->session->transformationEvidenceState()->recordDroppedLinkWrapper(array_merge(
            array(
                'kind'     => 'source link wrapper dropped / content no longer navigable',
                'tag'      => strtolower($anchor->tagName),
                'selector' => SourceDom::elementSelector($anchor),
            ),
            $link
        ));
    }

    /**
     * Heading-only links, editorial cards and headingless media cards can
     * expose their destination on native RichText. Media-led heading cards
     * need a separate visual region; direct-image listings keep their
     * specialized lowering paths.
     */
    private function isStretchedLinkCard(DOMElement $anchor): bool
    {
        if ( '' === LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'))
            || ! $this->sourceElementClassifier->isFlowContentAnchor($anchor)
            || $this->declaresInlineTextDecoration($anchor)
            // Per-post media painted on the link box itself is projected by
            // listing recognition from the retained wrapper.
            || '' !== CssValueInspector::declared(SourceDeclarations::inline($anchor), 'background-image') ) {
            return false;
        }
        // Microdata cards keep their source anchor for commerce and listing
        // recognition, but a heading-only link is just the item's title link
        // (a Blogger post title), which a native heading link preserves.
        $headingOnly = null !== SourceDom::onlyChildHeading($anchor);
        for ( $parent = $anchor; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array('header', 'nav', 'footer'), true)
                || ( ! $headingOnly && ( $parent->hasAttribute('itemscope') || $parent->hasAttribute('itemtype') ) ) ) {
                return false;
            }
        }
        $hasHeading = false;
        foreach ( array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag ) {
            $hasHeading = $hasHeading || 0 < $anchor->getElementsByTagName($tag)->length;
        }
        $hasImage = 0 < $anchor->getElementsByTagName('img')->length;
        foreach ( array('video', 'audio', 'time') as $tag ) {
            if ( 0 < $anchor->getElementsByTagName($tag)->length ) {
                return false;
            }
        }
        if ( $hasImage && $hasHeading ) {
            // Media must sit in its own visual region, apart from the text
            // that carries the destination. A direct-child image is its own
            // region; a wrapper that also holds text is not.
            foreach ( $anchor->getElementsByTagName('img') as $image ) {
                if ( $image->parentNode === $anchor ) {
                    continue;
                }
                $visual = $image->parentNode;
                if ( $visual instanceof DOMElement && 'picture' === strtolower($visual->tagName) ) {
                    $visual = $visual->parentNode;
                }
                // Image-only frames and gallery figures belong to the visual
                // region. Captioned figures still carry content of their own.
                if ( $visual instanceof DOMElement && in_array(strtolower($visual->tagName), array('span', 'figure'), true)
                    && $this->wrapsOnlyMedia($visual) ) {
                    $visual = $visual->parentNode;
                }
                if ( ! $visual instanceof DOMElement || $visual === $anchor
                    || 'div' !== strtolower($visual->tagName) ) {
                    return false;
                }
                foreach ( array('h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p') as $tag ) {
                    if ( 0 < $visual->getElementsByTagName($tag)->length ) {
                        return false;
                    }
                }
            }
        }
        // Icon labels and headings drawn as SVG retain their source wrapper.
        foreach ( $anchor->getElementsByTagName('svg') as $svg ) {
            for ( $parent = $svg->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
                if ( $parent === $anchor || 1 === preg_match('/^h[1-6]$/', strtolower($parent->tagName)) ) {
                    return false;
                }
                if ( $parent->parentNode === $anchor ) {
                    break;
                }
            }
        }
        $hasSummary = false;
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            // A control role names a separate hitbox only on an element the
            // keyboard can reach. Without tabindex it is a label inside the
            // card link (a "Continue Reading" span), which the link owns.
            if ( ( $descendant->hasAttribute('tabindex') || $descendant->hasAttribute('contenteditable') )
                && in_array(strtolower($descendant->getAttribute('role')), array('button', 'link', 'checkbox', 'textbox', 'combobox'), true) ) {
                return false;
            }
            // A layer stacked above the card would cover the stretched hitbox.
            if ( $this->stacksAboveCard($descendant) ) {
                return false;
            }
            if ( 'p' === strtolower($descendant->tagName)
                && ! str_contains(SourceDom::attr($descendant, 'class'), 'blocks-engine-synthetic-paragraph') ) {
                $hasSummary = true;
            }
            // Beside a heading, a text-only div is the card's summary line.
            if ( $hasHeading && 'div' === strtolower($descendant->tagName)
                && 0 === $descendant->childElementCount && '' !== trim($descendant->textContent) ) {
                $hasSummary = true;
            }
        }
        if ( ! $hasSummary ) {
            // A single heading is already a complete link label. Leave other
            // summary-less shapes to their existing lowering paths.
            return $hasHeading && null !== SourceDom::onlyChildHeading($anchor);
        }
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! in_array(strtolower($child->tagName), array('div', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'img', 'picture'), true)
                && ! ($hasHeading && $this->isTextCueSpan($child)) ) {
                return false;
            }
        }
        return $hasHeading || $hasImage
            || (null !== SourceDom::firstChildElement($anchor, 'div')
                && null !== SourceDom::firstChildElement($anchor, 'p'))
            || $this->wrapsSingleLabel($anchor);
    }

    /**
     * Whether a card descendant declares a positive z-index. It paints over
     * the carrier link's stretched hitbox, which stacks at z-index auto.
     */
    private function stacksAboveCard(DOMElement $descendant): bool
    {
        $values = $this->styleResolver->authorDeclaredPropertyValues($descendant, array('z-index'))['z-index'] ?? array();
        $values[] = (string) CssValueInspector::declared(SourceDeclarations::inline($descendant), 'z-index');
        foreach ( $values as $value ) {
            if ( 1 === preg_match('/^\+?\d+$/', trim($value)) && 0 < (int) $value ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the anchor's inline style decorates its text. `none` is carried
     * onto the stretched carrier link (see linkPropagationAttributes()), so
     * only a visible inline decoration keeps the source wrapper.
     */
    private function declaresInlineTextDecoration(DOMElement $anchor): bool
    {
        foreach ( explode(';', strtolower(SourceDom::attr($anchor, 'style'))) as $declaration ) {
            [$property, $value] = array_map('trim', explode(':', $declaration, 2) + array('', ''));
            if ( str_starts_with($property, 'text-decoration')
                && 'none' !== trim(str_replace('!important', '', $value)) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an identity-less anchor holds one label paragraph inside a chain
     * of plain div wrappers (a text link laid out by block boxes). The
     * paragraph is the whole link label, so it can carry the destination.
     * An anchor with a class or id keeps its source wrapper: author rules and
     * route-state neutralization key on that identity (a current-item class
     * in shared chrome, paint inherited from the wrapper's class). Without
     * one, only its inline style and type rules apply, which the stretched
     * group carries. A carrier link would not keep aria-current.
     */
    private function wrapsSingleLabel(DOMElement $anchor): bool
    {
        if ( $anchor->hasAttribute('class') || $anchor->hasAttribute('id') || $anchor->hasAttribute('aria-current') ) {
            return false;
        }
        for ( $node = $anchor; ; ) {
            $only = null;
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    if ( null !== $only ) {
                        return false;
                    }
                    $only = $child;
                } elseif ( '' !== trim($child->textContent) ) {
                    return false;
                }
            }
            if ( ! $only instanceof DOMElement ) {
                return false;
            }
            $tag = strtolower($only->tagName);
            if ( 'p' === $tag ) {
                return '' !== trim($only->textContent);
            }
            if ( 'div' !== $tag ) {
                return false;
            }
            $node = $only;
        }
    }

    /**
     * Whether a card child is a text-only phrasing cue (a trailing "→" or
     * "View" label). It lowers to a non-interactive paragraph beside the
     * card's heading, which still owns the single destination.
     */
    private function isTextCueSpan(DOMElement $child): bool
    {
        return 'span' === strtolower($child->tagName)
            && 0 === $child->childElementCount
            && ! $child->hasAttribute('role')
            && '' !== trim($child->textContent);
    }

    /**
     * Whether a visual frame contains nothing but one image or picture.
     */
    private function wrapsOnlyMedia(DOMElement $frame): bool
    {
        $media = null;
        foreach ( $frame->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $media || ! in_array(strtolower($child->tagName), array('img', 'picture'), true) ) {
                    return false;
                }
                $media = $child;
            } elseif ( '' !== trim($child->textContent) ) {
                return false;
            }
        }

        return null !== $media;
    }

    /**
     * Preserve a flow-content link as a stretched native card, or a layout shell around editable
     * inner blocks. Bare divs keep their line-box boundaries rather than being
     * coalesced across media. Phrasing-only buttons are handled upstream.
     * Media-only wrappers retain native image-link/lightbox handling; if no
     * inner block can carry that link, emit the existing structured finding.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function convertLinkWrapperGroup(DOMElement $anchor, array &$fallbacks): ?array
    {
        $eligible = WrapperDecision::linkWrapper($anchor, fn (): bool => $this->isStretchedLinkCard($anchor))->isFold();
        $preserveContainers = ! $eligible;
        $children = $this->tree->children($anchor, $fallbacks, true, $preserveContainers && $this->sourceElementClassifier->isFlowContentAnchor($anchor));
        if ( array() === $children && $this->sourceElementClassifier->isFlowContentAnchor($anchor) ) {
            $children = $this->tree->children($anchor, $fallbacks, true, true);
        }
        if ( array() === $children ) {
            return null;
        }

        $linkAttrs = $this->linkWrapperPropagator->linkPropagationAttributes($anchor);
        // A gallery thumbnail wraps its image, and often a caption overlay, in
        // a lightbox trigger. That link is the viewer, not a destination, so
        // core's native lightbox replaces it rather than propagating an href
        // that would navigate away from the page.
        if ( $this->imageLowering->imageLinkOpensNativeLightbox($anchor) && $this->imageLowering->enableNativeLightboxOnImages($children) ) {
            return $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($anchor), $children, $anchor);
        }
        // Native cards use one RichText destination and a stretched hitbox.
        // Retain the exact wrapper when another control needs its own hitbox,
        // or when there is no editable text that can own the destination.
        $stretched = false;
        if ( $this->sourceElementClassifier->isFlowContentAnchor($anchor) ) {
            $stretched = $eligible && array() !== $linkAttrs
                && $this->linkWrapperPropagator->propagateStretchedLink($children, $linkAttrs);
        }
        if ( $this->sourceElementClassifier->isFlowContentAnchor($anchor) && ! $stretched ) {
            if ( ! $preserveContainers ) {
                $children = $this->tree->children($anchor, $fallbacks, true, true);
            }
            $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
            if ( '' === $href ) {
                $anchor->removeAttribute('href');
            } else {
                $anchor->setAttribute('href', $href);
            }
            return $this->layoutShells->blockForElements(array($anchor), $children, $anchor);
        }
        $propagation = WrapperDecision::linkWrapperPropagation(
            $stretched,
            array() !== $linkAttrs,
            function () use (&$children, $linkAttrs): bool {
                return $this->linkWrapperPropagator->propagateLinkWrapper($children, $linkAttrs);
            }
        );
        if ( 'link_wrapper_dropped' === $propagation?->reason ) {
            $this->recordDroppedLinkWrapper($anchor);
        }
        $attrs = $this->styleResolver->presentationAttributes($anchor);
        if ( $stretched ) {
            $id = SourceDom::safeAnchor(SourceDom::attr($anchor, 'id'));
            if ( '' !== $id ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::editorAnchorClass($id));
            }
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), LinkWrapperPropagator::STRETCHED_LINK_GROUP_CLASS);
        }
        $carriers = $this->linkBoxCarrierClasses($anchor);
        if ( array() !== $carriers ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$carriers);
        }

        return $this->blocks->createBlock('core/group', $attrs, $children, $anchor);
    }
}
