<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Compression;

/** Bounds frame headers before handing input to the native streaming decoder. */
final class ZstdFramePreflight
{
    /** Returns null for malformed input or false for a size limit. */
    public static function check(string $payload, int $limit): ?bool
    {
        $end = strlen($payload);
        $offset = 0;
        $remaining = $limit;
        $remainingMinimum = $limit;
        while ( $offset < $end ) {
            if ( $end - $offset < 5 ) {
                return null;
            }
            $magic = unpack('V', $payload, $offset)[1];
            if ( ($magic & 0xfffffff0) === 0x184d2a50 ) {
                if ( $end - $offset < 8 ) {
                    return null;
                }
                $offset += 8 + unpack('V', $payload, $offset + 4)[1];
                continue;
            }
            if ( 0xfd2fb528 !== $magic ) {
                return null;
            }
            $descriptor = ord($payload[$offset + 4]);
            $offset += 5;
            $single = 0 !== ($descriptor & 32);
            if ( ! $single ) {
                if ( $offset === $end ) {
                    return null;
                }
                $window = ord($payload[$offset++]);
                $base = 2 ** (10 + ($window >> 3));
                if ( $base + ($base / 8) * ($window & 7) > max(131072, $limit) ) {
                    return false;
                }
            }
            $offset += array(0, 1, 2, 4)[$descriptor & 3];
            $width = array($single ? 1 : 0, 2, 4, 8)[$descriptor >> 6];
            if ( $offset + $width > $end ) {
                return null;
            }
            $size = 0;
            for ( $i = $width - 1; $i >= 0; --$i ) {
                $byte = ord($payload[$offset + $i]);
                if ( $byte > $remaining || $size > intdiv($remaining - $byte, 256) ) {
                    return false;
                }
                $size = $size * 256 + $byte;
            }
            if ( 2 === $width ) {
                $size += 256;
            }
            if ( $size > $remaining ) {
                return false;
            }
            $remaining -= $size;
            $offset += $width;
            do {
                if ( $end - $offset < 3 ) {
                    return null;
                }
                $block = ord($payload[$offset]) | (ord($payload[$offset + 1]) << 8) | (ord($payload[$offset + 2]) << 16);
                $type = ($block >> 1) & 3;
                if ( 3 === $type ) {
                    return null;
                }
                $blockSize = $block >> 3;
                if ( 0 === $type || 1 === $type ) {
                    $remainingMinimum -= $blockSize;
                    if ( $remainingMinimum < 0 ) {
                        return false;
                    }
                }
                $offset += 3 + (1 === $type ? 1 : $blockSize);
            } while ( 0 === ($block & 1) );
            $offset += ($descriptor & 4) ? 4 : 0;
        }
        return $offset === $end ? true : null;
    }
}
