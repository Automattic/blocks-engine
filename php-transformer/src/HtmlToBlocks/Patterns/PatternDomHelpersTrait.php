<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

trait PatternDomHelpersTrait
{
    private function trimmedAttribute(DOMElement $element, string $name): string
    {
        return $element->hasAttribute($name) ? trim($element->getAttribute($name)) : '';
    }

    /**
     * Whether a toggle opens a dialog. A dialog lies over the page and has its
     * own focus and close contract, which no core disclosure block provides.
     */
    private function opensDialog(DOMElement $toggle, ?DOMElement $panel): bool
    {
        return 'dialog' === strtolower($this->trimmedAttribute($toggle, 'aria-haspopup'))
            || ( $panel instanceof DOMElement
                && ( 'dialog' === strtolower($panel->tagName)
                    || in_array(strtolower($this->trimmedAttribute($panel, 'role')), array( 'dialog', 'alertdialog' ), true)
                    || 'true' === strtolower($this->trimmedAttribute($panel, 'aria-modal')) ) );
    }

    /**
     * The phrasing label of a disclosure control, without its decorative icon.
     *
     * core/accordion-heading stores the label as RichText and draws its own
     * toggle icon, so the source icon — an svg,
     * an aria-hidden subtree, or a text-less flow wrapper such as
     * `div > div > div + div` — is removed from a clone of the DOM before
     * serializing. Removing whole nodes keeps the label balanced whatever the
     * icon's nesting.
     *
     * @param list<DOMElement> $carriedIcons Elements the toggle icon already paints.
     * @param list<array{element: DOMElement, markup: string}> $drawings Graphics the label keeps, with the
     *        markup that stands in for each; empty for one that stays as it is.
     */
    private function disclosureLabelHtml(DOMElement $element, callable $innerHtml, array $carriedIcons = array(), array $drawings = array()): string
    {
        $label = $element->cloneNode(true);
        if ( ! $label instanceof DOMElement ) {
            return '';
        }

        $decorative = array();
        $kept = array();
        $sources = $element->getElementsByTagName('*');
        foreach ( $label->getElementsByTagName('*') as $index => $descendant ) {
            foreach ( $drawings as $drawing ) {
                if ( $sources->item($index)?->isSameNode($drawing['element']) ) {
                    $kept[] = array( $descendant, $drawing['markup'] );
                }
                if ( $sources->item($index) instanceof DOMElement && SourceDom::elementContains($sources->item($index), $drawing['element']) ) {
                    continue 2;
                }
            }
            $carried = array_filter($carriedIcons, static fn (DOMElement $icon): bool => $icon->isSameNode($sources->item($index)));
            if ( $descendant instanceof DOMElement && ( array() !== $carried || $this->isDecorativeDisclosureIcon($descendant) ) ) {
                $decorative[] = $descendant;
            }
        }
        foreach ( $decorative as $node ) {
            $node->parentNode?->removeChild($node);
        }

        foreach ( $kept as [ $node, $markup ] ) {
            $this->replaceWithImage($node, $markup);
        }

        return trim($innerHtml($label));
    }

    /** @param list<array{element: DOMElement, markup: string}> $drawings Drawings of the element and the image that replaces each. */
    private function copyWithImages(DOMElement $element, array $drawings): DOMElement
    {
        $copy = $element->cloneNode(true);
        $copies = iterator_to_array($copy->getElementsByTagName('*'), false);
        foreach ( $element->getElementsByTagName('*') as $index => $source ) {
            foreach ( $drawings as $drawing ) {
                if ( $source->isSameNode($drawing['element']) ) $this->replaceWithImage($copies[ $index ], $drawing['markup']);
            }
        }

        return $copy;
    }

    private function replaceWithImage(DOMElement $node, string $markup): void
    {
        $image = '' === $markup ? null : HtmlSerialization::parseFragment($markup)->getElementsByTagName('img')->item(0);
        if ( null !== $image && null !== $node->ownerDocument ) {
            $node->parentNode?->replaceChild($node->ownerDocument->importNode($image, true), $node);
        }
    }

    private function isDecorativeDisclosureIcon(DOMElement $element): bool
    {
        if ( 'svg' === strtolower($element->tagName) || 'true' === strtolower($this->trimmedAttribute($element, 'aria-hidden')) ) {
            return true;
        }

        return 1 === preg_match('/^(?:div|figure|p|section)$/', strtolower($element->tagName))
            && '' === trim($element->textContent)
            && 0 === $element->getElementsByTagName('img')->length;
    }

    /** @param array<int, string> $allowedTags runtime-heavy tags the caller has already made inert */
    private function hasRuntimeHeavyDescendant(DOMElement $element, array $allowedTags = array()): bool
    {
        $heavy = array_diff(array( 'script', 'canvas', 'template', 'iframe', 'form' ), $allowedTags);
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && in_array(strtolower($candidate->tagName), $heavy, true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function directChildElements(DOMElement $element): array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return array();
            }

            if ( $child instanceof DOMElement ) {
                $children[] = $child;
            }
        }

        return $children;
    }
}
