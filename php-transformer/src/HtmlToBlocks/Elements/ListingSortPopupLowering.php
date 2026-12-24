<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ListingControlsRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

/**
 * Turns the popup that orders a product listing into a native select.
 *
 * A source storefront often draws its sort control as a button that opens a
 * menu, listbox or radio panel, and a script applies the choice. The captured
 * popup can open but its options order nothing. As a select, the control is a
 * listing control a shop provider can wire to its catalog ordering, and the
 * browser places the options.
 *
 * The button's own box stays, so the control keeps its place and paint. The
 * select takes the place of the current choice where the button shows it;
 * otherwise it lies unseen over the button's fixed caption.
 */
final class ListingSortPopupLowering
{
    /** Internal note between `record()` and `lower()`; never leaves the compiler. */
    private const POPUP_ATTRIBUTE = 'data-blocks-engine-listing-sort-popup';

    private const TRIGGER_ONLY_ATTRIBUTES = array( 'type', 'role', 'tabindex', 'disabled', 'command', 'commandfor', 'popovertarget', 'popovertargetaction', 'onclick' );

    /** @param Closure(DOMElement, list<string>): bool $authorDeclares */
    public function __construct(
        private readonly CommerceStructureRecognizer $commerce,
        private readonly Closure $authorDeclares
    ) {
    }

    /**
     * Note on each button that opens a popup of orderings what it offers. The
     * capture projections run before a listing is known and may release or
     * rebuild the popup, so the relation is read ahead of them. Nothing else
     * changes: a button no listing claims keeps the popup it had.
     */
    public static function record(DOMElement $root): bool
    {
        $controls = new ListingControlsRecognizer();
        $recorded = false;
        foreach ( $root->getElementsByTagName('*') as $element ) {
            $popup = $element->hasAttribute(self::POPUP_ATTRIBUTE) ? null : $controls->sortPopup($element);
            if ( null !== $popup ) {
                $note = array('panel' => SourceDom::attr($popup['panel'], 'id'), 'options' => $popup['options'], 'selected' => $popup['selected']);
                $element->setAttribute(self::POPUP_ATTRIBUTE, (string) json_encode($note, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
                $recorded = true;
            }
        }

        return $recorded;
    }

    /** @param Closure(): bool $sells Whether the source sells anything; a listing is bound only then. */
    public function lower(DOMElement $body, Closure $sells): void
    {
        self::record($body);
        $triggers = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( $element->hasAttribute(self::POPUP_ATTRIBUTE) ) {
                $triggers[] = array($element, json_decode($element->getAttribute(self::POPUP_ATTRIBUTE), true));
            }
        }
        foreach ( $triggers as [$trigger] ) {
            $trigger->removeAttribute(self::POPUP_ATTRIBUTE);
        }
        if ( array() === $triggers || ! $sells() ) {
            return;
        }
        $controls = new ListingControlsRecognizer();
        $listings = $this->listings($body);
        $panels = array();
        foreach ( $triggers as [$trigger, $popup] ) {
            if ( ! is_array($popup) || ! is_array($popup['options'] ?? null) || ! isset($popup['options'][$popup['selected'] ?? -1]) ) {
                continue;
            }
            foreach ( $listings as $listing ) {
                if ( $controls->controlBelongsToListing($listing, $trigger) ) {
                    // A projection may have given the popup another id.
                    $panels[(string) $popup['panel']] = true;
                    $panels[ListingControlsRecognizer::controlledId($trigger)] = true;
                    $this->lowerTrigger($trigger, $popup['options'], $popup['selected']);
                    break;
                }
            }
        }
        unset($panels['']);
        foreach ( array_keys($panels) as $id ) {
            $this->removePanel($body, (string) $id);
        }
    }

    /** @return list<DOMElement> */
    private function listings(DOMElement $body): array
    {
        $listings = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( SourceDom::hasNonAuthoredAncestor($element) || ! $this->commerce->isProductGridContainer($element) ) {
                continue;
            }
            foreach ( $element->childNodes as $card ) {
                if ( $card instanceof DOMElement && null !== $this->commerce->productCardData($card) ) {
                    $listings[] = $element;
                    break;
                }
            }
        }

        return $listings;
    }

    /** @param list<array{value: string, label: string}> $options */
    private function lowerTrigger(DOMElement $trigger, array $options, int $selected): void
    {
        $document = $trigger->ownerDocument;
        if ( null === $document || null === $trigger->parentNode ) {
            return;
        }
        $box = $document->createElement('div');
        foreach ( iterator_to_array($trigger->attributes) as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( ! in_array($name, self::TRIGGER_ONLY_ATTRIBUTES, true) && ! str_starts_with($name, 'aria-') && ! str_starts_with($name, CaptureEvidence::DIALOG_CLASS) && ! str_starts_with($name, CaptureEvidence::DISCLOSURE_CLASS) ) {
                $box->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
        }
        // A button shrinks to its caption whatever its display is; a box does not.
        $style = ($this->authorDeclares)($trigger, array( 'width' )) ? '' : 'width:fit-content;';
        $style .= ($this->authorDeclares)($trigger, array( 'display' )) ? '' : 'display:inline-block;';
        // A button counts its border and padding in a size the author gives it.
        $style .= ($this->authorDeclares)($trigger, array( 'width', 'height', 'min-width', 'min-height' )) && ! ($this->authorDeclares)($trigger, array( 'box-sizing' )) ? 'box-sizing:border-box;' : '';

        $caption = $this->text($trigger);
        $name = trim(SourceDom::attr($trigger, 'aria-label')) ?: $caption;
        $value = $this->choiceElement($trigger, $options[$selected]['label']);
        while ( null !== $trigger->firstChild ) {
            $box->appendChild($trigger->firstChild);
        }

        $select = $document->createElement('select');
        $select->setAttribute('name', 'sort');
        foreach ( $options as $index => $option ) {
            $item = $document->createElement('option');
            $item->setAttribute('value', $option['value']);
            $item->appendChild($document->createTextNode($option['label']));
            if ( $index === $selected ) {
                $item->setAttribute('selected', '');
            }
            $select->appendChild($item);
        }
        if ( null !== $value ) {
            $value->textContent = '';
            $prefix = trim($this->text($box), " \u{a0}:：");
            $select->setAttribute('aria-label', '' !== $prefix ? $prefix : $name);
            $icon = $this->iconWidth($box);
            $select->setAttribute('style', 'appearance:none;field-sizing:content;box-sizing:border-box;max-width:none;height:auto;margin:0 -' . $icon . 'px 0 0;padding:0 ' . $icon . 'px 0 0;border:0;background:transparent;color:inherit;font:inherit;letter-spacing:inherit;cursor:pointer');
            $value->appendChild($select);
            $this->boxInlineAncestors($select, $box);
        } else {
            $style .= ($this->authorDeclares)($trigger, array( 'position' )) ? '' : 'position:relative;';
            $select->setAttribute('aria-label', $name);
            $select->setAttribute('style', 'position:absolute;top:0;left:0;width:100%;height:100%;margin:0;opacity:0;font-size:16px;cursor:pointer');
            $box->appendChild($select);
        }
        $authored = trim($box->getAttribute('style'));
        $box->setAttribute('style', $style . $authored);
        $trigger->parentNode->replaceChild($box, $trigger);
    }

    /** The innermost element of the button that shows only the current choice. */
    private function choiceElement(DOMElement $trigger, string $label): ?DOMElement
    {
        $match = null;
        foreach ( $trigger->getElementsByTagName('*') as $element ) {
            if ( $label === $this->text($element) ) {
                $match = $element;
            }
        }
        return $match;
    }

    /** An inline element's content is text, which has no room for a control: a box takes its place. */
    private function boxInlineAncestors(DOMElement $select, DOMElement $box): void
    {
        for ( $node = $select->parentNode; $node instanceof DOMElement && $node !== $box; $node = $parent ) {
            $parent = $node->parentNode;
            if ( 'span' !== strtolower($node->tagName) || null === $parent || null === $node->ownerDocument ) {
                continue;
            }
            $div = $node->ownerDocument->createElement('div');
            foreach ( iterator_to_array($node->attributes) as $attribute ) {
                $div->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
            if ( ! ($this->authorDeclares)($node, array( 'display' )) ) {
                $div->setAttribute('style', 'display:inline-block;' . $node->getAttribute('style'));
            }
            while ( null !== $node->firstChild ) {
                $div->appendChild($node->firstChild);
            }
            $parent->replaceChild($div, $node);
        }
    }

    /** Width of the button's icon, which the select reaches under so it opens the options too. */
    private function iconWidth(DOMElement $box): int
    {
        $icons = $box->getElementsByTagName('svg');
        $icon = $icons->item($icons->length - 1);
        if ( ! $icon instanceof DOMElement ) {
            return 0;
        }
        $icon->setAttribute('style', trim('pointer-events:none;' . $icon->getAttribute('style')));
        $width = SourceDom::attr($icon, 'width');

        return is_numeric($width) ? max(0, min(64, (int) $width)) : 0;
    }

    /** Drop a panel no other control opens, with the close control the capture put beside it. */
    private function removePanel(DOMElement $body, string $id): void
    {
        $panels = array();
        $closers = array();
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( $id === $element->getAttribute('id') ) {
                $panels[] = $element;
            } elseif ( $id === SourceDom::attr($element, CaptureEvidence::DIALOG_CLOSE) ) {
                $closers[] = $element;
            } elseif ( ListingControlsRecognizer::controlledId($element) === $id ) {
                return;
            }
        }
        foreach ( array_merge($panels, $closers) as $element ) {
            $element->parentNode?->removeChild($element);
        }
    }

    private function text(DOMElement $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }
}
