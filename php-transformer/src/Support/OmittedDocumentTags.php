<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * Writes the `<html>`, `<head>` and `<body>` tags a document leaves out.
 *
 * HTML lets an author omit them and a browser builds the elements anyway, but
 * readers here look for the tags, and libxml keeps `<header>` or `<main>`
 * inside a head that no tag closes. Tags go where a browser opens and closes
 * the elements; every authored byte stays as it is.
 */
final class OmittedDocumentTags
{
    /** Elements that stay in the head; any other element opens the body. */
    private const HEAD_ELEMENTS = array('base', 'basefont', 'bgsound', 'link', 'meta', 'noframes', 'noscript', 'script', 'style', 'template', 'title');

    /** End tags a browser acts on before the body; it ignores the others. */
    private const END_TAGS = array('/head', '/body', '/html', '/br');

    private const BODY_TAG = '/<body[\s\/>]/i';

    /** A fragment, a frameset and a document with a `<body>` tag are returned as they are. */
    public static function written(string $html): string
    {
        $isDocument = $hasHtml = $headClosed = false;
        $headOffset = $headTags = $bodyOffset = null;
        foreach ( self::tokens($html) as $offset => $token ) {
            if ( 'body' === $token ) return $html;
            if ( null !== $bodyOffset ) continue;
            $isDocument = $isDocument || in_array($token, array('!doctype', 'html', 'head'), true);
            $hasHtml = $hasHtml || 'html' === $token;
            if ( '!doctype' === $token || 'html' === $token ) continue;

            $headOffset ??= $offset;
            $headTags ??= ( $hasHtml ? '' : '<html>' ) . ( 'head' === $token ? '' : '<head>' );
            $headClosed = $headClosed || '/head' === $token;
            // A scripting browser keeps a noscript only in a head still open.
            if ( 'head' === $token || '/head' === $token || ( in_array($token, self::HEAD_ELEMENTS, true) && ! ( $headClosed && 'noscript' === $token ) ) ) continue;
            if ( ! $isDocument || 'frameset' === $token ) return $html;
            $bodyOffset = $offset;
        }
        if ( null === $bodyOffset ) return $html;

        return substr($html, 0, $headOffset) . $headTags
            . substr($html, $headOffset, $bodyOffset - $headOffset) . ( $headClosed ? '' : '</head>' ) . '<body>'
            . substr($html, $bodyOffset);
    }

    /**
     * Tag names by offset, with a slash before an end tag's. Text, and the end
     * of the document, are ''. Comments, whitespace and template contents are
     * skipped. Markup that never ends or reads two ways stops the walk, and a
     * body tag spelled after that counts as one, so no page gets a second.
     *
     * @return \Generator<int,string>
     */
    private static function tokens(string $html): \Generator
    {
        $length = strlen($html);
        $offset = str_starts_with($html, "\xEF\xBB\xBF") ? 3 : 0;
        $templates = $openTemplate = 0;
        $svg = false;
        while ( true ) {
            $offset += strspn($html, " \t\n\r\f", $offset);
            if ( 1 === preg_match('/\G<(!--|[!?]|\/(?![a-z]))/i', $html, $match, 0, $offset) ) {
                // `<!-->`, `<!--->` and `--!>` end a comment in a browser too.
                $terminator = '!--' === $match[1] ? '/\G-?>|--!?>/' : '/>/';
                if ( 1 !== preg_match($terminator, $html, $end, PREG_OFFSET_CAPTURE, $offset + strlen($match[0])) ) break;
                if ( 0 === $templates && 0 === substr_compare($html, '<!doctype', $offset, 9, true) ) yield $offset => '!doctype';
                $offset = $end[0][1] + strlen($end[0][0]);
            } elseif ( 1 === preg_match('/\G<(\/?[a-z][^\s\/><]*+)(?=[\s\/>])/i', $html, $match, 0, $offset) ) {
                $token = strtolower($match[1]);
                $tagEnd = HtmlTagScanner::tagEnd($html, $offset + strlen($match[0]));
                $end = null === $tagEnd ? null : HtmlTagScanner::elementEnd($html, $tagEnd, $token);
                if ( null === $end ) break;
                $svg = $svg || 'svg' === $token;
                // SVG closes `<title/>` and `<template/>` in place, HTML reads on, and a later body tag may be the page's own.
                if ( $svg && '/' === $html[$tagEnd - 1] && ( 'template' === $token || $end > $tagEnd + 1 ) ) break;
                if ( 0 === $templates && ( '/' !== $token[0] || in_array($token, self::END_TAGS, true) ) ) yield $offset => $token;
                if ( 'plaintext' === $token ) break;
                if ( 'template' === $token && 1 === ++$templates ) $openTemplate = $offset;
                if ( '/template' === $token && 0 < $templates ) --$templates;
                $offset = $end;
            } else {
                if ( 0 === $templates ) yield $offset => '';
                if ( $offset >= $length ) break;
                $offset += 1 + strcspn($html, '<', $offset + 1);
            }
        }
        if ( 1 === preg_match(self::BODY_TAG, $html, $match, PREG_OFFSET_CAPTURE, 0 < $templates ? $openTemplate : $offset) ) yield $match[0][1] => 'body';
    }
}
