<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use DOMNode;

/**
 * A browser gives the last `<br>` of a text no line of its own. RichText pads
 * a value that ends in a break, so the editor shows an empty line there that
 * the page does not have.
 */
final class LastLineBreak
{
    /** Inline elements that `defaultTagDisplay()` does not list. */
    private const INLINE_TAGS = array( 'acronym', 'big', 'del', 'font', 'ins', 'strike', 'tt' );

    /** Elements that put a box of their own on the line. */
    private const ATOMIC_TAGS = array( 'audio', 'button', 'canvas', 'embed', 'iframe', 'img', 'input', 'object', 'picture', 'select', 'svg', 'textarea', 'video' );

    /** Where an element's box goes, when it is the same on every viewport and device. */
    private const INLINE = 'inline';
    private const ATOMIC = 'atomic';
    private const BLOCK = 'block';
    private const OUT_OF_FLOW = 'out-of-flow';
    private const MIXED = 'mixed';

    /**
     * @param \Closure(DOMElement): bool $collapsesSpaces Whether the element's own text collapses its white space.
     * @param \Closure(DOMElement): bool $breaksLineEverywhere
     */
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly AuthorViewportDeclarations $viewports,
        private readonly \Closure $collapsesSpaces,
        private readonly \Closure $breaksLineEverywhere
    ) {
    }

    /**
     * Drop the break that ends a text and shows nothing from its clone. Of two
     * or more, the last one is an empty line on the page. A break cannot hold
     * that line without the editor's padding adding another, so a zero-width
     * space does, as in a text of breaks only.
     */
    public function dropFrom(DOMElement $element, DOMElement $clone): void
    {
        $breaks = $element->getElementsByTagName('br');
        $break = $breaks->item($breaks->length - 1);
        $target = $clone->getElementsByTagName('br')->item($breaks->length - 1);
        if ( ! $break instanceof DOMElement || ! $target instanceof DOMElement || ! $this->endsText($break, $element) ) {
            return;
        }
        $run = $this->breaksAfterText($break, $element);
        if ( array() === $run ) {
            return;
        }
        if ( 1 < count($run) ) {
            foreach ( $run as $one ) {
                if ( ! ($this->breaksLineEverywhere)($one) ) return;
            }
        }
        $parent = $target->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return;
        }
        // An inline that held only the break still sets the height of its line,
        // and RichText would drop it once empty.
        $emptied = ! $parent->isSameNode($clone) && self::isCollapsible($parent->textContent) && 0 === $parent->getElementsByTagName('img')->length;
        if ( 1 < count($run) || $emptied ) {
            $parent->replaceChild($target->ownerDocument->createTextNode("\u{200B}"), $target);
        } else {
            $parent->removeChild($target);
        }
    }

    /**
     * The same for the content of a paragraph that was joined from the text
     * between the blocks of a container, and has lines of its own.
     */
    public static function withoutIn(string $content): string
    {
        if ( ! str_ends_with($content, '<br>') ) {
            return $content;
        }
        $text = substr($content, 0, -4);
        if ( '' === trim(strip_tags($text, '<img>')) ) {
            return $content;
        }

        return 1 === preg_match('/<br\b[^>]*>(?:\s|<\/[^>]*>)*$/i', $text) ? $text . "\u{200B}" : $text;
    }

    /** Whether only collapsible white space follows the break up to the end of the block it is in. */
    private function endsText(DOMElement $break, DOMElement $element): bool
    {
        $parent = $break->parentNode;
        if ( ! $parent instanceof DOMElement || ! ($this->collapsesSpaces)($parent) || SourceDom::hasAncestorTag($break, array( 'pre' ))
            || $break->hasAttribute('clear') || ! in_array($this->declared($break, 'clear'), array( '', 'none' ), true) ) {
            return false;
        }
        $inside = true;
        for ( $node = $break; $node->parentNode instanceof DOMElement; $node = $parent ) {
            $parent = $node->parentNode;
            for ( $next = $node->nextSibling; null !== $next; $next = $next->nextSibling ) {
                if ( $this->showsNothing($next) ) continue;
                // A block after the element ends its last line.
                return ! $inside && $next instanceof DOMElement && self::BLOCK === $this->placement($next);
            }
            if ( $this->generatesBoxAfter($parent) ) {
                return false;
            }
            $inside = $inside && ! $parent->isSameNode($element);
            // An inline element may share its last line with what follows it.
            if ( ! $inside && ! in_array($this->placement($parent), array( self::INLINE, self::MIXED ), true) ) {
                return true;
            }
        }

        return true;
    }

    /**
     * The breaks that end the text, last one first: none when the last one
     * makes the only line of its box, as in a text of breaks only.
     *
     * @return list<DOMElement>
     */
    private function breaksAfterText(DOMElement $break, DOMElement $element): array
    {
        $run = array( $break );
        for ( $node = $break; ! $node->isSameNode($element); $node = $parent ) {
            $parent = $node->parentNode;
            if ( ! $parent instanceof DOMElement ) return array();
            $itemText = $this->laysOutItems($parent);
            for ( $previous = $node->previousSibling; null !== $previous; $previous = $previous->previousSibling ) {
                // A flex or grid item beside the break is not on its line.
                if ( $itemText && $previous instanceof DOMElement && 'br' !== strtolower($previous->tagName) ) return array();
                $found = $this->holdsLine($previous, $run);
                if ( null !== $found ) return $found ? $run : array();
            }
            if ( ! $parent->isSameNode($element) && self::INLINE !== $this->placement($parent) ) return array();
        }

        return array();
    }

    /**
     * Whether a node before the breaks is on a line with them: null when it
     * puts nothing there, false when it may be on another line.
     *
     * @param list<DOMElement> $run
     */
    private function holdsLine(DOMNode $node, array &$run): ?bool
    {
        if ( $node instanceof \DOMText ) {
            return self::isCollapsible($node->data) ? null : true;
        }
        if ( ! $node instanceof DOMElement || 'wbr' === strtolower($node->tagName) ) {
            return null;
        }
        if ( 'br' === strtolower($node->tagName) ) {
            $run[] = $node;
            return null;
        }
        $placement = $this->placement($node);
        if ( self::INLINE !== $placement ) {
            return match ( $placement ) {
                self::ATOMIC => true,
                self::OUT_OF_FLOW => null,
                default => false,
            };
        }
        for ( $child = $node->lastChild; null !== $child; $child = $child->previousSibling ) {
            $found = $this->holdsLine($child, $run);
            if ( null !== $found ) return $found;
        }

        return null;
    }

    /** Collapsible white space, a comment, or an inline without a box that holds no more than these. */
    private function showsNothing(DOMNode $node): bool
    {
        if ( $node instanceof \DOMText ) {
            return self::isCollapsible($node->data) && $node->parentNode instanceof DOMElement && ($this->collapsesSpaces)($node->parentNode);
        }
        if ( ! $node instanceof DOMElement ) {
            return XML_COMMENT_NODE === $node->nodeType;
        }
        if ( ! in_array(strtolower($node->tagName), array( 'span', 'font', 'em', 'i', 'strong', 'b', 'u', 'mark', 'small', 'sub', 'sup' ), true)
            || self::INLINE !== $this->placement($node) || $this->styleResolver->mayGeneratePseudoElementBox($node) ) {
            return false;
        }
        $sides = array( 'left', 'right', 'inline', 'inline-start', 'inline-end' );
        $properties = array( 'padding', 'margin', 'border', 'border-width' );
        foreach ( $sides as $side ) {
            array_push($properties, 'padding-' . $side, 'margin-' . $side, 'border-' . $side, 'border-' . $side . '-width');
        }
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($node, $properties) as $values ) {
            foreach ( $values as $value ) {
                if ( 1 !== preg_match('/^(?:none|0[a-z%]*(?: (?:0[a-z%]*|solid|none|[#(][^ ]*))*)$/', CssValueInspector::comparable($value)) ) return false;
            }
        }
        foreach ( $node->childNodes as $child ) {
            if ( ! $this->showsNothing($child) ) return false;
        }

        return true;
    }

    /** Whether an `::after` box may stand on the line the break opens. */
    private function generatesBoxAfter(DOMElement $element): bool
    {
        if ( ! $this->styleResolver->mayGeneratePseudoElementBox($element, array( 'after' )) ) {
            return false;
        }
        foreach ( $this->widths() as $width ) {
            $box = $this->viewports->atViewport($element, array( 'display', 'position', 'float' ), $width, pseudoElement: 'after');
            if ( ! self::leavesFlow($box) && ! CssValueInspector::isBlockLevelFlow(CssValueInspector::comparable($box['display'] ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    private function placement(DOMElement $element): string
    {
        $tag = strtolower($element->tagName);
        $default = in_array($tag, self::INLINE_TAGS, true) || RichTextInlineTags::isUnknownHtmlElement($element) ? 'inline' : $this->styleResolver->defaultTagDisplay($element);
        $blockified = $element->parentNode instanceof DOMElement && $this->laysOutItems($element->parentNode);
        $placements = array();
        foreach ( $this->widths() as $width ) {
            $box = $this->viewports->atViewport($element, array( 'display', 'position', 'float' ), $width);
            $display = CssValueInspector::comparable($box['display'] ?? '');
            if ( '' === $display ) $display = $default;
            $placements[match ( true ) {
                self::leavesFlow($box), 'none' === $display,
                'img' === $tag && in_array(strtolower($element->getAttribute('align')), array( 'left', 'right' ), true) => self::OUT_OF_FLOW,
                $blockified => self::BLOCK,
                'inline' === $display => in_array($tag, self::ATOMIC_TAGS, true) ? self::ATOMIC : self::INLINE,
                str_starts_with($display, 'inline-') => self::ATOMIC,
                // No box of its own: its content is laid out around it.
                str_contains($display, 'contents'), str_contains($display, 'var(') => self::MIXED,
                default => self::BLOCK,
            }] = true;
        }

        return 1 < count($placements) || array() !== $this->viewports->propertiesDifferingByCaptureDevice($element, array( 'display', 'position', 'float' ))
            ? self::MIXED
            : (string) array_key_first($placements);
    }

    /** Whether the element lays its children out as flex or grid items at some viewport. */
    private function laysOutItems(DOMElement $element): bool
    {
        foreach ( $this->widths() as $width ) {
            if ( 1 === preg_match('/(?<![\w-])(?:inline-)?(?:flex|grid)(?![\w-])/', CssValueInspector::comparable($this->viewports->atViewport($element, array( 'display' ), $width)['display'] ?? '')) ) return true;
        }

        return false;
    }

    private function declared(DOMElement $element, string $property): string
    {
        return CssValueInspector::comparable($this->viewports->reference($element, array( $property ))[$property] ?? '');
    }

    /** @return list<float> */
    private function widths(): array
    {
        return $this->viewports->distinctWidths($this->viewports->sampleWidths());
    }

    /** @param array<string, string> $box */
    private static function leavesFlow(array $box): bool
    {
        return in_array(CssValueInspector::comparable($box['position'] ?? ''), array( 'absolute', 'fixed' ), true)
            || ! in_array(CssValueInspector::comparable($box['float'] ?? ''), array( '', 'none', 'initial', 'unset' ), true);
    }

    private static function isCollapsible(string $text): bool
    {
        return '' === trim($text, " \t\r\n\f");
    }
}
