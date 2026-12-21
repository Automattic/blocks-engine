<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Reads the geometry a `background` shorthand sets.
 *
 * Each layer is `<bg-image> || <bg-position> [ / <bg-size> ]? || …`, and a
 * layer that omits the position or size resets it to its initial value. So
 * `background: url(a.jpg) center / cover no-repeat` sizes the image exactly
 * like `background-size: cover`.
 */
final class CssBackgroundShorthand
{
    private const POSITION = '/^(?:left|right|top|bottom|center|0|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)|calc\(.*\))$/is';
    private const SIZE = '/^(?:auto|cover|contain|0|[+-]?(?:\d+|\d*\.\d+)(?:[a-z]+|%)|calc\(.*\))$/is';

    /**
     * The `background-position` and `background-size` lists the shorthand
     * sets, one entry per layer. Empty when a layer cannot be read without
     * substitution or does not follow the grammar.
     *
     * @return array{background-position?:string, background-size?:string}
     */
    public static function geometry(string $value): array
    {
        $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
        if ( '' === $value || preg_match('/\bvar\s*\(/i', $value) ) {
            return array();
        }

        $positions = array();
        $sizes = array();
        foreach ( CssValueSplitter::splitTopLevel($value, array( ',' )) as $layer ) {
            $segments = CssValueSplitter::splitTopLevel($layer, array( '/' ));
            if ( 2 < count($segments) ) {
                return array();
            }
            $position = self::positionTokens(CssValueSplitter::splitTopLevelWhitespace($segments[0]), isset($segments[1]));
            $size = array();
            if ( isset($segments[1]) ) {
                foreach ( CssValueSplitter::splitTopLevelWhitespace($segments[1]) as $token ) {
                    if ( 2 > count($size) && preg_match(self::SIZE, $token) ) {
                        $size[] = $token;
                        continue;
                    }
                    break;
                }
                // A slash separates a position from a size; neither may be absent.
                if ( null === $position || array() === $position || array() === $size ) {
                    return array();
                }
            }
            if ( null === $position || 4 < count($position) ) {
                return array();
            }
            $positions[] = array() !== $position ? implode(' ', $position) : '0% 0%';
            $sizes[] = array() !== $size ? implode(' ', $size) : 'auto';
        }

        return array(
            'background-position' => implode(', ', $positions),
            'background-size' => implode(', ', $sizes),
        );
    }

    /**
     * The layer's position tokens. They form one run; when a size follows,
     * the run ends the segment before the slash.
     *
     * @param list<string> $tokens
     * @return list<string>|null
     */
    private static function positionTokens(array $tokens, bool $sized): ?array
    {
        $run = array();
        $ended = false;
        foreach ( $tokens as $token ) {
            if ( preg_match(self::POSITION, $token) ) {
                if ( $ended ) {
                    return null;
                }
                $run[] = $token;
                continue;
            }
            if ( array() !== $run ) {
                $ended = true;
            }
        }

        return $sized && $ended ? null : $run;
    }
}
