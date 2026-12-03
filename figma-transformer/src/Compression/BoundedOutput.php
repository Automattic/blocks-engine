<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Compression;

/** @internal */
final class BoundedOutput
{
    /** @param resource $stream Reads at most limit + 1 bytes, including the overflow sentinel. */
    public static function read($stream, int $limit): string|false
    {
        $result = '';
        while ( ! feof($stream) && strlen($result) <= $limit ) {
            $chunk = fread($stream, min(32768, $limit - strlen($result) + 1));
            if ( false === $chunk || ('' === $chunk && ! feof($stream)) ) {
                return false;
            }
            $result .= $chunk;
        }
        return $result;
    }
}
