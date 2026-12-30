<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use SplObjectStorage;

/**
 * The icon a disclosure control was observed to show in the state the page does
 * not show, held on the control's own icon.
 *
 * Like {@see CapturedGlyphColor} this is evidence, not content: it is read once
 * and removed from the source DOM before anything serializes the source.
 */
final class CapturedDisclosureIcon
{
    /** Followed by the observed state, `open` or `closed`. The value is that state's `<svg>`, base64-encoded. */
    private const ATTRIBUTE_PREFIX = 'data-blocks-engine-disclosure-icon-';

    private const STATES = array( 'open', 'closed' );

    public static function attach(DOMElement $svg, string $state, string $markup): void
    {
        $svg->setAttribute(self::ATTRIBUTE_PREFIX . $state, base64_encode($markup));
    }

    /** @return bool Whether the element held an icon. */
    public static function remove(DOMElement $element): bool
    {
        $held = false;
        foreach ( self::STATES as $state ) {
            $held = $element->removeAttribute(self::ATTRIBUTE_PREFIX . $state) || $held;
        }

        return $held;
    }

    /**
     * Remove every held icon under the root and return them by the icon the page shows.
     *
     * @return SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}>
     */
    public static function detach(DOMElement $root): SplObjectStorage
    {
        /** @var SplObjectStorage<DOMElement, array{open: bool, svg: DOMElement}> $icons */
        $icons = new SplObjectStorage();
        foreach ( $root->getElementsByTagName('svg') as $element ) {
            foreach ( self::STATES as $state ) {
                $markup = base64_decode($element->getAttribute(self::ATTRIBUTE_PREFIX . $state), true);
                $svg = is_string($markup) && '' !== $markup ? HtmlSerialization::parseFragment($markup)->getElementsByTagName('svg')->item(0) : null;
                if ( null !== $svg ) {
                    $icons[ $element ] = array( 'open' => 'open' === $state, 'svg' => $svg );
                }
            }
            self::remove($element);
        }

        return $icons;
    }
}
