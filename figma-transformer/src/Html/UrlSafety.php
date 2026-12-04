<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/** @internal Standalone Figma package implementation of the link URL policy. */
final class UrlSafety
{
    public static function sanitize(string $url): string
    {
        if ( 1 !== preg_match('//u', $url) ) {
            return '';
        }
        $url = self::stripControls($url);
        // Inspect decoded spellings without rewriting literal URL components.
        return self::allowsScheme($url) && self::allowsScheme(self::canonicalize($url)) ? $url : '';
    }

    private static function allowsScheme(string $url): bool
    {
        if ( 1 !== preg_match('/^([a-z][a-z0-9+.-]*):/i', str_replace(' ', '', $url), $match) ) {
            return true;
        }
        return 0 === strncasecmp($url, $match[0], strlen($match[0])) && in_array(strtolower($match[1]), array( 'http', 'https', 'mailto', 'tel' ), true);
    }

    private static function stripControls(string $url): string
    {
        return trim(preg_replace('/[\x00-\x1f\x7f]/', '', $url) ?? '', ' ');
    }

    private static function canonicalize(string $url): string
    {
        do {
            $previous = $url;
            // PHP's entity decoder leaves some numeric control references intact.
            $url = preg_replace_callback('/&#(?:([0-9]+)|x([a-f0-9]+));/i', static function (array $match): string {
                $code = isset($match[2]) ? hexdec($match[2]) : (int) $match[1];
                return $code < 32 || 127 == $code ? '' : $match[0];
            }, $url) ?? '';
            $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = self::stripControls($url);
        } while ( $url !== $previous );

        return 1 === preg_match('//u', $url) ? $url : '';
    }
}
