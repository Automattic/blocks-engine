<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMDocument;
use DOMElement;

/** File types permitted in artifact-backed theme and companion assets. */
final class CarriedAsset
{
    private const TYPES = array(
        'css' => array('text/css'),
        'js' => array('application/javascript', 'text/javascript', 'application/ecmascript', 'text/ecmascript'),
        'mjs' => array('application/javascript', 'text/javascript', 'application/ecmascript', 'text/ecmascript'),
        'json' => array('application/json'),
        'png' => array('image/png'), 'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'),
        'gif' => array('image/gif'), 'webp' => array('image/webp'), 'avif' => array('image/avif'),
        'bmp' => array('image/bmp', 'image/x-ms-bmp'), 'ico' => array('image/x-icon', 'image/vnd.microsoft.icon'),
        'svg' => array('image/svg+xml'),
        'woff' => array('font/woff', 'application/font-woff'), 'woff2' => array('font/woff2', 'application/font-woff2'),
        'ttf' => array('font/ttf', 'application/x-font-ttf'), 'otf' => array('font/otf', 'application/x-font-opentype'),
        'eot' => array('application/vnd.ms-fontobject'),
        'mp3' => array('audio/mpeg'), 'm4a' => array('audio/mp4'), 'wav' => array('audio/wav', 'audio/x-wav'),
        'mp4' => array('video/mp4'), 'mov' => array('video/quicktime'), 'webm' => array('video/webm', 'audio/webm'),
        'pdf' => array('application/pdf'),
    );

    public static function allows(string $path, mixed $mime, bool $allowVariantDirectory = false): bool
    {
        $segments = explode('/', str_replace('\\', '/', $path));
        foreach ($segments as $index => $segment) {
            // Captured responsive documents store their assets under .variants/.
            $variantDirectory = $allowVariantDirectory && '.variants' === $segment && $index < count($segments) - 1;
            if ('' === $segment || (str_starts_with($segment, '.') && !$variantDirectory) || preg_match('/[\x00-\x1f:<>"|?*]|[. ]$/', $segment)) {
                return false;
            }
            if (preg_match('/^(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)/iu', $segment)) {
                return false;
            }
        }
        $name = basename(str_replace('\\', '/', $path));
        if (preg_match('/\.(?:php[a-z\d]*|phtml|pht|phar|cgi|pl|aspx?|jspx?|shtml)(?:\.|$)/i', $name)) {
            return false;
        }
        return in_array($mime, self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? array(), true);
    }

    /** Check standalone SVG in its own XML context, not as an HTML fragment. */
    public static function passiveSvg(string $content): bool
    {
        if ('' === trim($content) || str_contains($content, "\0") || preg_match('/<!\s*(?:doctype|entity)\b/i', $content)) {
            return false;
        }
        $document = new DOMDocument();
        if (!$document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || null !== $document->doctype) {
            return false;
        }
        $root = $document->documentElement;
        if (!$root instanceof DOMElement || 'svg' !== $root->localName) {
            return false;
        }
        $nodes = array($document);
        while (array() !== $nodes) {
            $node = array_pop($nodes);
            if (XML_PI_NODE === $node->nodeType) {
                return false;
            }
            if ($node instanceof DOMElement) {
                if (!in_array($node->namespaceURI, array(null, 'http://www.w3.org/2000/svg'), true)
                    || preg_match('/^(?:script|foreignObject|animate.*|set|discard|handler|listener)$/i', $node->localName)) {
                    return false;
                }
                foreach ($node->attributes as $attribute) {
                    $name = strtolower($attribute->localName);
                    if (str_starts_with($name, 'on') || ('href' === $name && !str_starts_with(trim($attribute->value), '#'))) {
                        return false;
                    }
                }
            }
            foreach ($node->childNodes as $child) {
                $nodes[] = $child;
            }
        }
        return true;
    }
}
