<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** @internal */
final class UrlSafety
{
    public static function sanitize(string $url, bool $formAction = false): string
    {
        $url = self::canonicalize($url);
        // Reject ambiguous scheme spellings without changing spaces in paths or queries.
        if ( 1 === preg_match('/^([a-z][a-z0-9+.-]*):/i', str_replace(' ', '', $url), $match) ) {
            $allowed = $formAction ? array( 'http', 'https' ) : array( 'http', 'https', 'mailto', 'tel' );
            if ( ! str_starts_with(strtolower($url), strtolower($match[0])) || ! in_array(strtolower($match[1]), $allowed, true) ) {
                return '';
            }
        }
        return $url;
    }

    public static function canonicalize(string $url): string
    {
        do {
            $previous = $url;
            // PHP's entity decoder leaves some numeric control references intact.
            $url = preg_replace_callback('/&#(?:([0-9]+)|x([a-f0-9]+));/i', static function (array $match): string {
                $code = isset($match[2]) ? hexdec($match[2]) : (int) $match[1];
                return $code < 32 || 127 == $code ? '' : $match[0];
            }, $url) ?? '';
            $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $url) ?? '', ' ');
        } while ( $url !== $previous );

        return 1 === preg_match('//u', $url) ? $url : '';
    }
}
