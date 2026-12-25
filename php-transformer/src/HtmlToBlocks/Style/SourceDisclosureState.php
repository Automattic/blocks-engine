<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/** Reads a source disclosure in a state other than the captured one. */
final class SourceDisclosureState
{
    /**
     * What `$read` resolves from the control's counterpart in a connected copy
     * of its disclosure, so author rules addressing its ancestors match. The
     * disclosure is the nearest `<details>`, or a control with `aria-expanded`.
     * Null when the control stands in neither.
     *
     * @template T
     * @param \Closure(DOMElement): T $read
     * @return T|null
     */
    public static function read(DOMElement $control, bool $open, \Closure $read): mixed
    {
        $root = self::details($control) ?? ( $control->hasAttribute('aria-expanded') ? $control : null );
        $parent = $root?->parentNode;
        if ( null === $root || null === $parent ) return null;
        $clone = $root->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) return null;
        $clonedControl = $control->isSameNode($root) ? $clone : self::counterpart($root, $clone, $control);
        if ( null === $clonedControl ) return null;
        if ( 'details' === strtolower($clone->tagName) ) {
            $open ? $clone->setAttribute('open', '') : $clone->removeAttribute('open');
        }
        if ( $clonedControl->hasAttribute('aria-expanded') ) {
            $clonedControl->setAttribute('aria-expanded', $open ? 'true' : 'false');
            // Collapse scripts mark the closed control with this class and
            // remove it together with the attribute's `false`.
            $classes = preg_split('/\s+/', $clonedControl->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            if ( $open && in_array('collapsed', $classes, true) ) $clonedControl->setAttribute('class', implode(' ', array_diff($classes, array('collapsed'))));
        }

        $parent->replaceChild($clone, $root);
        try {
            return $read($clonedControl);
        } finally {
            $parent->replaceChild($root, $clone);
        }
    }

    /** Whether CSS text tests the `open` attribute's presence. */
    public static function readsOpen(string $css): bool
    {
        return str_contains($css, '[') && 1 === preg_match('/\[\s*open\s*\]/i', $css);
    }

    /** Whether the element stands in a `<details>`, outside its summary. */
    public static function isPanelContent(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'summary' === strtolower($node->tagName) ) return false;
            if ( 'details' === strtolower($node->tagName) ) return ! $node->isSameNode($element);
        }

        return false;
    }

    /** The nearest `<details>` that holds the element, or is it. */
    public static function details(DOMElement $element): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'details' === strtolower($node->tagName) ) return $node;
        }

        return null;
    }

    /** The element at the same place in a copy of the tree. */
    public static function counterpart(DOMElement $from, DOMElement $to, DOMElement $element): ?DOMElement
    {
        foreach ( $from->getElementsByTagName('*') as $index => $candidate ) {
            if ( $candidate->isSameNode($element) ) return $to->getElementsByTagName('*')->item($index);
        }

        return null;
    }
}
