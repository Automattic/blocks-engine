<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMComment;
use DOMElement;
use DOMNode;
use DOMText;

/** Normalize the saved value, not the source DOM used for CSS matching. */
final class TrailingLineBreak
{
    public static function omit(string $html, DOMElement $source, StyleResolver $styles): string
    {
        if ( ! str_contains($html, '<br') ) return $html;

        $body = HtmlSerialization::parseFragment('<body>' . $html . '</body>')->documentElement;
        if ( ! $body instanceof DOMElement || '' === trim($body->textContent) ) return $html;
        $last = self::previousContent($body, $body->lastChild);
        if ( ! self::isPlainBreak($last) ) return $html;

        $previous = self::previousContent($body, $last->previousSibling, $last->parentNode);
        // A device-only break has already been wrapped in a format element.
        // Don't depend on it to draw a blank line in every viewport.
        if ( $previous instanceof DOMElement && 'br' === $previous->tagName && ! self::isPlainBreak($previous) ) return $html;
        $keepsBlankLine = self::isPlainBreak($previous);
        if ( ! $styles->canOmitTrailingLineBreak($source, $keepsBlankLine) ) return $html;

        if ( $keepsBlankLine ) {
            // The published browser needs a character on the last blank line;
            // otherwise the remaining <br> would just become its ignored tail.
            $last->parentNode?->replaceChild($body->ownerDocument->createTextNode("\u{200B}"), $last);
        } else {
            $last->parentNode?->removeChild($last);
        }
        return SourceDom::innerHtmlPreservingWhitespace($body);
    }

    /** The preceding content leaf, crossing the end of inline formatting. */
    private static function previousContent(DOMElement $root, ?DOMNode $node, ?DOMNode $parent = null): ?DOMNode
    {
        $parent ??= $root;
        while ( true ) {
            if ( null === $node ) {
                if ( $parent === $root || null === $parent->parentNode ) return null;
                $node = $parent->previousSibling;
                $parent = $parent->parentNode;
            } elseif ( $node instanceof DOMComment || ($node instanceof DOMText && '' === trim($node->data, " \t\r\n\f")) ) {
                $node = $node->previousSibling;
            } elseif ( $node instanceof DOMElement && null !== $node->lastChild && RichTextInlineTags::isAllowed($node->tagName) ) {
                $parent = $node;
                $node = $node->lastChild;
            } else {
                return $node;
            }
        }
    }

    /** @phpstan-assert-if-true DOMElement $node */
    private static function isPlainBreak(?DOMNode $node): bool
    {
        if ( ! $node instanceof DOMElement || 'br' !== $node->tagName || $node->hasAttributes() ) return false;
        for ( $parent = $node->parentNode; $parent instanceof DOMElement && 'body' !== $parent->tagName; $parent = $parent->parentNode ) {
            if ( SourceDom::isDeviceVisibilityCarrier($parent) || DeviceLineBreaks::hasDeviceClass($parent->getAttribute('class')) ) return false;
        }
        return true;
    }
}
