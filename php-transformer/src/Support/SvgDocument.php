<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMDocument;
use DOMElement;

/** Parse SVG without loading external DTDs or preserving document type nodes. */
final class SvgDocument
{
    public static function parse(string $bytes): ?DOMDocument
    {
        if ( '' === trim($bytes) ) {
            return null;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $loaded = $document->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT);
            foreach ( libxml_get_errors() as $error ) {
                if ( LIBXML_ERR_ERROR <= $error->level ) {
                    return null;
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ( ! $loaded || ! $document->documentElement instanceof DOMElement || 'svg' !== strtolower($document->documentElement->localName) ) {
            return null;
        }
        $doctype = $document->doctype;
        if ( null !== $doctype ) {
            if ( 'svg' !== $doctype->name || '' !== (string) $doctype->internalSubset
                || 0 !== $doctype->entities->length || 0 !== $doctype->notations->length
                || ! self::hasSubsetFreeDeclaration($bytes, $document->encoding)
            ) {
                return null;
            }
            $document->removeChild($doctype);
        }
        return $document;
    }

    private static function hasSubsetFreeDeclaration(string $bytes, ?string $encoding): bool
    {
        // libxml discards empty subsets. Check the original prolog as well,
        // skipping comments and processing instructions, and respecting quotes.
        $encoding ??= match (true) {
            str_starts_with($bytes, "\xFF\xFE"), str_starts_with($bytes, "<\0?\0") => 'UTF-16LE',
            str_starts_with($bytes, "\xFE\xFF"), str_starts_with($bytes, "\0<\0?") => 'UTF-16BE',
            default => 'UTF-8',
        };
        if ( 0 !== strcasecmp($encoding, 'UTF-8') ) {
            try {
                $bytes = mb_convert_encoding($bytes, 'UTF-8', $encoding);
            } catch ( \ValueError ) {
                return false;
            }
        }
        $space = '[ \t\r\n]';
        $quoted = '(?:"[^"]*"|\'[^\']*\')';
        $prolog = '\A(?:\xEF\xBB\xBF)?(?:' . $space . '++|<!--.*?-->|<\?.*?\?>)*+';
        $externalId = '(?:SYSTEM' . $space . '+' . $quoted . '|PUBLIC' . $space . '+' . $quoted . $space . '+' . $quoted . ')';
        return 1 === preg_match('~' . $prolog . '<!DOCTYPE' . $space . '+svg(?:' . $space . '+' . $externalId . ')?' . $space . '*>~s', $bytes);
    }
}
