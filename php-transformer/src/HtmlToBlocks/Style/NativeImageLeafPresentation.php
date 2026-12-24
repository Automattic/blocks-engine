<?php
declare(strict_types=1);
namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;

/** Native image leaves and the placement facts whose reference box stays there. */
final class NativeImageLeafPresentation
{
    public const LEAF_PATHS = array( ' > img', ' > a > img' );

    public static function selectors(string $wrapper, string $suffix = ''): string
    {
        return implode(',', array_map(static fn (string $path): string => $wrapper . $path . $suffix, self::LEAF_PATHS));
    }

    /**
     * Restate the image leaves of a selector list for a replayed `<picture>`.
     *
     * core/image saves `figure > img`. When it stands for an art-directed
     * picture, the theme puts the `<picture>` and its sources back around that
     * image at render, so the leaf is no longer the figure's (or its link's)
     * child. The saved path stays beside the replayed one for the editor, and
     * the picture adds no specificity, so the source cascade keeps its order.
     *
     * @param list<string> $arms
     * @return list<string>
     */
    public static function withReplayedPictureLeaves(array $arms): array
    {
        $exclusion = implode(',', array_map(static fn (string $path): string => '.wp-block-image' . $path, self::LEAF_PATHS));
        $restated = array();
        foreach ( $arms as $arm ) {
            $arm = str_replace($exclusion, $exclusion . ',' . str_replace('> img', '> :where(picture) > img', $exclusion), $arm);
            $restated[] = $arm;
            $leaf = self::leafOffset($arm);
            if ( null !== $leaf ) {
                $restated[] = substr($arm, 0, $leaf) . ':where(picture) > ' . substr($arm, $leaf);
            }
        }
        return $restated;
    }

    /** Whether the theme replays a `<picture>` around an image of this serialized markup. */
    public static function replaysPicture(string $serializedBlocks): bool
    {
        return str_contains($serializedBlocks, '"blocksEngineImageSelection"')
            && 1 === preg_match('/"picture":[\[{]/', $serializedBlocks);
    }

    /** Offset of an `img` subject that is the child of a core/image figure, or of its link. */
    private static function leafOffset(string $arm): ?int
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        $last = count($tokens['compounds']) - 1;
        if ( ! $tokens['supported'] || $last < 1 || '>' !== $tokens['combinators'][$last - 1]
            || 1 !== preg_match('/^img(?![\w-])/i', $tokens['compounds'][$last]) ) {
            return null;
        }
        $figure = $last - 1;
        if ( $figure > 0 && '>' === $tokens['combinators'][$figure - 1] && ! self::isFigure($tokens['compounds'][$figure]) ) {
            --$figure;
        }
        return self::isFigure($tokens['compounds'][$figure]) ? $tokens['compound_spans'][$last]['start'] : null;
    }

    private static function isFigure(string $compound): bool
    {
        return 1 === preg_match('/\.wp-block-image(?![\w-])/', $compound);
    }

    /** Properties ignored by a synthetic display:contents figure. */
    public static function isBoxProperty(string $property): bool
    {
        return in_array($property, array(
            'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height',
            'aspect-ratio', 'box-sizing', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis',
            'align-self', 'justify-self', 'place-self', 'order',
            'grid-area', 'grid-row', 'grid-row-start', 'grid-row-end',
            'grid-column', 'grid-column-start', 'grid-column-end',
            'margin', 'padding', 'border',
        ), true)
            || str_starts_with($property, 'margin-')
            || str_starts_with($property, 'padding-')
            || str_starts_with($property, 'border-');
    }

    /** Properties that position a box out of, or offset from, its flow. */
    public static function isPositioningProperty(string $property): bool
    {
        return in_array($property, array( 'position', 'inset', 'inset-inline', 'inset-block', 'inset-inline-start', 'inset-inline-end', 'inset-block-start', 'inset-block-end', 'top', 'right', 'bottom', 'left', 'z-index' ), true);
    }

    public static function isPlacementProperty(string $property): bool
    {
        // Margins position the sized image, not its full-width synthetic figure.
        return in_array($property, array('margin', 'translate', 'rotate', 'scale', 'transform', '-webkit-transform', 'transform-origin', 'offset'), true)
            || str_starts_with($property, 'margin-')
            || str_starts_with($property, 'offset-');
    }
}
