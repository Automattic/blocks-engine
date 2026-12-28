<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Which captured devices show an element, and which of them show another
 * device's document in its place.
 */
final class DeviceDocumentCopies
{
    /** @var \WeakMap<\DOMDocument, list<string>> Devices with a captured document of their own. */
    private \WeakMap $deviceDocuments;

    public function __construct()
    {
        $this->deviceDocuments = new \WeakMap();
    }

    /**
     * The devices that show the element. The capture marks markup only some
     * devices have with the ones that show it or the ones that do not.
     *
     * @param list<string> $devices
     * @return list<string>
     */
    public static function devicesShowing(DOMElement $element, array $devices): array
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $only = SourceDom::attr($node, CaptureEvidence::DEVICE_ONLY);
            if ( '' !== $only ) {
                $devices = array_intersect($devices, SourceDom::tokens($only));
            }
            $devices = array_diff($devices, SourceDom::tokens(SourceDom::attr($node, CaptureEvidence::DEVICE_HIDE)));
        }

        return array_values($devices);
    }

    /**
     * The devices the element's static cascade is read on: the device whose
     * document holds it, the desktop for markup the devices share, or the
     * devices that show it when neither does. A sheet limited to none of them
     * does not style the element there. The answer walks every ancestor and
     * is the same for every rule, so ask once per element.
     *
     * @return list<string>
     */
    public static function devicesReading(DOMElement $element): array
    {
        $showing = self::devicesShowing($element, EngineMarker::CORE_VIEWPORTS);
        $reading = 'desktop';
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) ) {
                $reading = $node->getAttribute(CaptureEvidence::DEVICE_DOCUMENT);
                break;
            }
        }

        return in_array($reading, $showing, true) || array() === $showing ? array( $reading ) : $showing;
    }

    /**
     * The device whose document holds the element, and the devices that show
     * another document instead: their own, or the desktop's when they have
     * none. A sheet gated to another document never matches this copy, so its
     * silence here is not another value. Markup the devices share has no such
     * document and is read as the desktop's.
     *
     * @param list<string> $devices
     * @return array{0: string, 1: list<string>}
     */
    public function of(DOMElement $element, array $devices): array
    {
        $own = '';
        for ( $node = $element; $node instanceof DOMElement && '' === $own; $node = $node->parentNode ) {
            $own = SourceDom::attr($node, CaptureEvidence::DEVICE_DOCUMENT);
        }
        $document = $element->ownerDocument;
        if ( '' === $own || null === $document ) {
            return array( 'desktop', array() );
        }
        if ( ! isset($this->deviceDocuments[ $document ]) ) {
            $documents = array();
            foreach ( $document->getElementsByTagName('*') as $candidate ) {
                if ( $candidate->hasAttribute(CaptureEvidence::DEVICE_DOCUMENT) ) {
                    $documents[ $candidate->getAttribute(CaptureEvidence::DEVICE_DOCUMENT) ] = true;
                }
            }
            $this->deviceDocuments[ $document ] = array_keys($documents);
        }

        $documents = $this->deviceDocuments[ $document ];

        return array( $own, array_values(array_filter(
            $devices,
            static fn (string $device): bool => $own !== ( in_array($device, $documents, true) ? $device : 'desktop' )
        )) );
    }
}
