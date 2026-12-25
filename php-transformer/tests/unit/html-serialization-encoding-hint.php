<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

// A full page parsed with the UTF-8 hint, then serialized and parsed again the
// way a page passes through more than one projector.
$html = "<!DOCTYPE html>\n<html><body><p title='{\"a\":1}'>caf\u{e9}</p></body></html>";
for ($pass = 1; $pass <= 3; ++$pass) {
    $document = HtmlSerialization::parseDocument($html);
    $html = HtmlSerialization::documentHtml($document);
    $assert(is_string($html), "pass {$pass} serializes");
    $assert(! str_contains($html, 'xml encoding'), "pass {$pass} leaves no encoding hint in the page (libxml " . LIBXML_DOTTED_VERSION . "): {$html}");
    $assert(str_contains($html, "caf\u{e9}") || str_contains($html, 'caf&eacute;'), "pass {$pass} keeps UTF-8 text");
}

// The text is UTF-8 already, so a legacy charset label must not decode it again.
foreach (array('<meta charset="iso-8859-1">', '<meta charset=windows-1252>', '<meta http-equiv="Content-Type" content="text/html; charset=ISO-8859-1">') as $label) {
    $document = HtmlSerialization::parseDocument("<html><head>{$label}</head><body><p>caf\u{e9}</p></body></html>");
    $assert("caf\u{e9}" === trim($document->textContent), "{$label} keeps UTF-8 text (libxml " . LIBXML_DOTTED_VERSION . '): ' . trim($document->textContent));
}

// Author comments that merely mention xml stay in the page.
$document = HtmlSerialization::parseDocument('<html><body><!-- xml encoding notes --><p>x</p></body></html>');
$assert(str_contains((string) HtmlSerialization::documentHtml($document), '<!-- xml encoding notes -->'), 'author comments survive');

// XML: a recoverable error is refused only in strict mode; broken markup always is.
$assert(null !== HtmlSerialization::parseXml('<svg><use xlink:href="#a"/></svg>'), 'lenient XML keeps an undeclared prefix');
$assert(null === HtmlSerialization::parseXml('<svg><use xlink:href="#a"/></svg>', true), 'strict XML refuses an undeclared prefix');
$assert(null === HtmlSerialization::parseXml('<svg><g></svg>'), 'malformed XML is refused');

// Every other class parses through this one, so encoding and error handling cannot drift apart.
$strays = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ('php' === $file->getExtension() && 'HtmlSerialization.php' !== $file->getFilename()
        && preg_match('/->load(?:HTML|XML)\s*\(/i', (string) file_get_contents($file->getPathname()))) {
        $strays[] = $file->getFilename();
    }
}
$assert(array() === $strays, 'markup is parsed outside HtmlSerialization: ' . implode(', ', $strays));

echo "HTML serialization encoding-hint tests passed.\n";
