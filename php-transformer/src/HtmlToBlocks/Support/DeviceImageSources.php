<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use DOMElement;

/**
 * The files each device showed an image from.
 *
 * The capture offers them through a `<picture>` it puts around the image
 * ({@see CaptureEvidence::DEVICE_SOURCES}). The source had a plain image, and
 * its styles, its link and its box are those of a plain image. So the picture
 * folds back into the image before anything reads the page, and its sources
 * travel with the image to the block's metadata.
 */
final class DeviceImageSources
{
    /** Internal note on the image; never leaves the compiler. */
    private const ATTRIBUTE = 'data-blocks-engine-device-image-sources';

    public static function fold(DOMElement $root): void
    {
        foreach ( iterator_to_array($root->getElementsByTagName('picture'), false) as $picture ) {
            $image = $picture->hasAttribute(CaptureEvidence::DEVICE_SOURCES) ? SourceDom::firstChildElement($picture, 'img') : null;
            // A family described by widths lowers by its picture.
            if ( ! $image instanceof DOMElement || null === $picture->parentNode || 1 === preg_match('/\s\d+w\s*(?:,|$)/', $image->getAttribute('srcset')) ) {
                continue;
            }
            $sources = array();
            foreach ( $picture->getElementsByTagName('source') as $source ) {
                $sources[] = array_filter(array(
                    'media'  => $source->getAttribute('media'),
                    'srcset' => $source->getAttribute('srcset'),
                    'sizes'  => $source->getAttribute('sizes'),
                ), static fn (string $value): bool => '' !== $value);
            }
            $image->setAttribute(self::ATTRIBUTE, (string) json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $picture->parentNode->replaceChild($image, $picture);
        }
    }

    /**
     * Put the picture back around the images of markup that ships as it is,
     * and return the element that now stands for the given one.
     */
    public static function unfold(DOMElement $root): DOMElement
    {
        foreach ( array( $root, ...iterator_to_array($root->getElementsByTagName('img'), false) ) as $image ) {
            $sources = json_decode($image->getAttribute(self::ATTRIBUTE), true);
            $image->removeAttribute(self::ATTRIBUTE);
            if ( ! is_array($sources) || null === $image->ownerDocument ) {
                continue;
            }
            $picture = $image->ownerDocument->createElement('picture');
            $picture->setAttribute('style', 'display:contents');
            foreach ( $sources as $attributes ) {
                $source = $image->ownerDocument->createElement('source');
                foreach ( $attributes as $name => $value ) {
                    $source->setAttribute($name, $value);
                }
                $picture->appendChild($source);
            }
            $image->parentNode?->replaceChild($picture, $image);
            $picture->appendChild($image);
            if ( $image === $root ) {
                $root = $picture;
            }
        }

        return $root;
    }

    /**
     * What the theme needs to put the picture back around the rendered image.
     *
     * @param callable(string): string $resolve The published URL of a file.
     * @return array{picture: array<string, string>, sources: list<array<string, string>>}|array{}
     */
    public static function selection(DOMElement $image, callable $resolve): array
    {
        $sources = json_decode($image->getAttribute(self::ATTRIBUTE), true);
        if ( ! is_array($sources) || array() === $sources ) {
            return array();
        }

        return array(
            'picture' => array( 'style' => 'display:contents' ),
            'sources' => array_values(array_map(
                static fn (array $source): array => array_replace($source, array( 'srcset' => SrcsetParser::rewrite((string) ($source['srcset'] ?? ''), $resolve) )),
                array_filter($sources, 'is_array')
            )),
        );
    }
}
