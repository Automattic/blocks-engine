<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/**
 * Lowers the members of a source list into core/list-item blocks, with
 * nested lists as inner blocks.
 */
final class ListItemLowering
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly Runtime $runtime,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly ListStructure $listStructure,
        private readonly RichTextMaterializer $richTextMaterializer,
        private readonly WrapperCoalescer $wrapperCoalescer,
        private readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly RenderNeutralElements $renderNeutralElements,
        private readonly EmptyVisualRetentionPolicy $emptyVisualRetention
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed> */
    public function decomposeStructuralList(DOMElement $list, array &$fallbacks): array
    {
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( ! $this->listStructure->isListItemWrapper($child) ) {
                array_push($items, ...$this->structuralMemberBlocks($child, $fallbacks));
                continue;
            }
            $wrapped = array();
            foreach ( $child->childNodes as $item ) {
                if ( $item instanceof DOMElement ) {
                    array_push($wrapped, ...$this->structuralMemberBlocks($item, $fallbacks));
                }
            }
            // A wrapper the author sizes, spaces or lays out is the box the
            // list places, and its items fit inside it. Any other adds nothing.
            if ( array() !== $wrapped && ! $this->renderNeutralElements->isInitialBlockBoxWrapper($child) ) {
                $wrapped = array( $this->blocks->createBlock('core/group', $this->authorLayoutOwnership->cssOwnedGroupAttributes($child), $wrapped, $child) );
            }
            array_push($items, ...$wrapped);
        }

        return $this->blocks->createBlock(
            'core/group',
            // This list is already materializing as a Group, so carrying its own
            // alignment cannot introduce the extra topology avoided by the
            // generic presentation resolver's text-align gate.
            array_merge($this->authorLayoutOwnership->cssOwnedGroupAttributes($list, true), array( 'tagName' => strtolower($list->tagName) )),
            $items,
            $list
        );
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return list<array<string, mixed>>
     */
    private function structuralMemberBlocks(DOMElement $child, array &$fallbacks): array
    {
        if ( 'li' !== strtolower($child->tagName) ) {
            $block = $this->listStructure->listNonItemChildCarriesContent($child) ? $this->tree->element($child, $fallbacks, true) : null;
            return null === $block ? array() : array( $block );
        }

        $children = $this->tree->children($child, $fallbacks, true);
        if ( array() === $children ) {
            // An item holding only line breaks still takes its line.
            $content = $this->listItemContentWithoutNestedLists($child);
            if ( 0 === $child->getElementsByTagName('br')->length || ! $this->runtime->hasVisibleText($content) ) {
                return array();
            }
            $children = array( $this->blocks->createBlock('core/paragraph', array(
                'content' => $content,
                'className' => 'blocks-engine-synthetic-paragraph',
            )) );
        }
        if ( null === WrapperDecision::singleChildCandidate($children) ) {
            $coalesced = $this->wrapperCoalescer->coalescedSingleGroupWrapper($child, $children[0]);
            if ( null !== $coalesced ) {
                return array( $coalesced );
            }
        }

        return array( $this->blocks->createBlock(
            'core/group',
            array_merge($this->authorLayoutOwnership->cssOwnedGroupAttributes($child), array( 'tagName' => 'li' )),
            $children,
            $child
        ) );
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    public function listItems(DOMElement $list, array &$fallbacks): array
    {
        $items = array();
        foreach ( $this->listStructure->listMemberElements($list) as $child ) {
            if ( 'li' !== strtolower($child->tagName) ) {
                if ( ! $this->listStructure->listNonItemChildCarriesContent($child) ) {
                    continue;
                }

                // Keep the source element itself (not just its text) inside
                // the synthetic item, so bare anchors retain their links and
                // styling. Do not mutate the source DOM used by CSS matching.
                $wrapper = $child->ownerDocument->createElement('li');
                $wrapper->appendChild($child->cloneNode(true));
                $items[] = $this->blocks->createBlock('core/list-item', array(
                    'content' => $this->listItemContentWithoutNestedLists($wrapper),
                ));
                continue;
            }

            $nested = array();
            foreach ( $this->listStructure->nestedListRoots($child) as $nestedList ) {
                $nestedBlock = $this->tree->element($nestedList, $fallbacks, true);
                if ( null !== $nestedBlock ) {
                    $nested[] = $nestedBlock;
                }
            }

            $content = $this->listItemContentWithoutNestedLists($child);
            if ( ! $this->runtime->hasVisibleText($content) && array() === $nested && ! $this->emptyVisualRetention->hasMeaningfulTextlessInline($child) ) {
                if ( $this->emptyVisualRetention->shouldPreserveEmptyVisualElement($child) ) {
                    $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                        'code'     => 'html_empty_list_item_dropped',
                        'severity' => 'warning',
                        'selector' => SourceDom::elementSelector($child),
                        'message'  => 'Dropped a list item without content whose own box the source styles draw or size.',
                    ));
                }
                continue;
            }

            $items[] = $this->blocks->createBlock('core/list-item', array_merge($this->styleResolver->presentationAttributes($child), array( 'content' => $content )), $nested, $child);
        }

        return $items;
    }

    private function listItemContentWithoutNestedLists(DOMElement $item): string
    {
        $content = $item->cloneNode(true);
        if ( ! $content instanceof DOMElement ) {
            return SourceDom::innerHtmlWithoutTags($item, array( 'ul', 'ol', 'menu' ));
        }

        // The elements the source authored: the colour carriers added next are
        // generated, and a source-tag marker would give them the author's
        // rules for a tag the source never used.
        $authored = new \SplObjectStorage();
        foreach ( $content->getElementsByTagName('*') as $descendant ) {
            $authored[$descendant] = true;
        }
        $this->richTextMaterializer->carryFormatRunColors($item, $content);
        $directLists = array();
        foreach ( $content->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol', 'menu' ), true) ) {
                $directLists[] = $child;
            }
        }
        // A menu item kept as rich text is saved at rest; the served route
        // restores its current link.
        $this->session->reusableComponentState()->withRestingNavigationEvidence($item, $content);
        foreach ( $directLists as $directList ) {
            $content->removeChild($directList);
        }
        RouteStateProjector::withRestingNavigation($content);
        // A render-neutral sole paragraph is the item's own text.
        if ( null !== $this->listStructure->neutralItemParagraph($item) ) {
            foreach ( $content->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    SourceDom::unwrapElement($child);
                    break;
                }
            }
        }
        // Wrapped rich HTML remains inside core/list-item content so its authored
        // topology survives. Materialize every source-tag marker that author CSS
        // rewrites, not just nested list leaves.
        foreach ( $content->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || ! isset($authored[$descendant]) ) {
                continue;
            }
            $marker = $this->session->authorSelectorProjectionState()->tagMarker($descendant->tagName);
            if ( '' !== $marker ) {
                $descendant->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($descendant, 'class'), $marker));
            }
        }

        return $this->richTextMaterializer->content($content);
    }
}
