<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$html = '<stylesheet>ignored</stylesheet><STYLE media="screen > print">first{color:red}</sTyLe ><style data-id="two">second{color:blue}</style><style>incomplete';
$styles = StyleTagScanner::scan($html);
$assert(2 === count($styles), 'scanner returns only complete style elements with valid tag boundaries');
$assert(' media="screen > print"' === ($styles[0]['attributes'] ?? null), 'scanner preserves attributes containing a greater-than sign');
$assert(array('first{color:red}', 'second{color:blue}') === array_column($styles, 'content'), 'scanner preserves payloads and source order');
$assert(($styles[0]['offset'] ?? -1) < ($styles[1]['offset'] ?? -1), 'scanner exposes stable source offsets');

$largeCss = '/*' . str_repeat('large-style-payload-', 70000) . '*/.large{color:#000}';
$largeHtml = '<html><head><style media="all">' . $largeCss . '</style></head><body><main class="large">Large</main></body></html>';
$assert(strlen($largeCss) > (int) ini_get('pcre.backtrack_limit'), 'regression payload exceeds the default PCRE backtracking budget');
$assert(false === preg_match_all('@<style\b([^>]*)>(.*?)</style>@is', $largeHtml, $unused), 'regression payload reproduces the former PCRE backtracking failure');
$largeStyles = StyleTagScanner::scan($largeHtml);
$assert(1 === count($largeStyles) && $largeCss === ($largeStyles[0]['content'] ?? ''), 'scanner preserves the complete multi-megabyte payload in one record');
$styleBytes = strlen('<style media="all">') + strlen($largeCss) + strlen('</style>');
$assert($styleBytes === $largeStyles[0]['end_offset'] - $largeStyles[0]['offset'], 'the scan reports one source span bounded by the style element');

$compiled = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $largeHtml),
    ),
))->toArray();
$authorAssets = array_values(array_filter(
    $compiled['assets'] ?? array(),
    static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && !in_array($asset['source'] ?? '', array('engine-support', 'editor-static-state'), true)
));
$assert(1 === count($authorAssets), 'canonical compiler emits the large inline author stylesheet as an asset');
$assert(str_contains((string) ($authorAssets[0]['content'] ?? ''), '.large{color:#000}'), 'emitted author asset retains the large source CSS');
$planAssets = $compiled['source_reports']['wordpress_site_plan']['assets'] ?? array();
$assert((bool) array_filter($planAssets, static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'inline-style' === ($asset['source'] ?? '')), 'WordPress site plan retains inline author stylesheet coverage');

// `<link>` scanning and the stylesheet predicates live here so that callers
// asking "which stylesheets does this document link" reach for one scanner.
// ArtifactCompiler scanned `<link>` five separate times, read `rel` with three
// separate copies of the same expression, and carried a byte-for-byte duplicate
// of the media-type test.
$links = StyleTagScanner::scanLinks('<link rel="stylesheet" href="a.css"><p>x</p><link rel="preload stylesheet" href="b.css">');
$assert(2 === count($links), 'every link tag is scanned');
$assert(0 === $links[0]['offset'], 'the first link reports its own offset');
$assert('<link rel="stylesheet" href="a.css">' === $links[0]['tag'], 'the whole tag is returned');
$assert($links[1]['offset'] > $links[0]['offset'], 'a later link reports a later offset');
$assert(array() === StyleTagScanner::scanLinks('<p>no links here</p>'), 'a document with no links scans to nothing');

// `rel` is a space-separated token list, so the token has to match on its own
// boundaries.
$assert(StyleTagScanner::isStylesheetRel('stylesheet'), 'a bare stylesheet rel matches');
$assert(StyleTagScanner::isStylesheetRel('preload stylesheet'), 'a stylesheet token among others matches');
$assert(StyleTagScanner::isStylesheetRel('STYLESHEET'), 'the rel token is case-insensitive');
$assert(! StyleTagScanner::isStylesheetRel('stylesheets'), 'a longer token is not a stylesheet rel');
$assert(! StyleTagScanner::isStylesheetRel('preconnect'), 'an unrelated rel does not match');
$assert(! StyleTagScanner::isStylesheetRel(''), 'an absent rel does not match');

$examples = '<!-- <style>comment{}</style><link href="comment.css"> -->'
    . '<div data-example="<link href=attribute.css><style>attribute{}</style>"></div>';
foreach (array('script', 'style', 'title', 'textarea', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript') as $rawTag) {
    $examples .= '<' . $rawTag . '><link href="raw.css"><style>raw{}</style></' . $rawTag . '>';
}
$realLink = '<LINK href=real.css data-example="<!-- > <link href=attribute.css> -->">';
$examples .= $realLink . '<style data-example="<!-- >">real{content:"<!--"}</style>';
$exampleLinks = StyleTagScanner::scanLinks($examples);
$assert(array(array('tag' => $realLink, 'offset' => (int) strpos($examples, $realLink))) === $exampleLinks, 'link scan ignores comments, quoted examples and every raw-text/RCDATA context');
$exampleStyles = StyleTagScanner::scan($examples);
$assert(2 === count($exampleStyles) && 'real{content:"<!--"}' === ($exampleStyles[1]['content'] ?? null), 'style scan sees the actual raw-text style and later author style only');
$assert(strlen($examples) === ($exampleStyles[1]['end_offset'] ?? null), 'source range includes original closing style tag');
$assert('real.css' === StyleTagScanner::attribute($realLink, 'href'), 'unquoted link attribute uses shared parser');
$assert('print > screen' === StyleTagScanner::attribute(" media='print > screen'", 'media'), 'single-quoted attributes retain their values');
$assert('' === StyleTagScanner::attribute(' data-example="href=fake.css"', 'href'), 'attribute parser does not fabricate attributes inside quoted values');
$assert(array() === StyleTagScanner::scanLinks('<plaintext><link href=example.css>'), 'plaintext consumes the rest of the document');
$assert(array() === StyleTagScanner::scanLinks('<!-- unclosed <link href=example.css>'), 'an unclosed comment consumes the rest of the document');
$scriptBody = 'window.example="<!-- </head><meta name=fake>"; </scripture>';
$scannedScripts = HtmlTagScanner::scan('<head><script data-example=" > ">' . $scriptBody . '</ScRiPt ><script>window.next=true;</script></head><body><script>window.body=true;</script></body>', 'script');
$assert($scriptBody === ($scannedScripts[0]['content'] ?? null), 'script raw bytes and closing-tag name boundary are preserved');
$assert(array('head', 'head', 'body') === array_column($scannedScripts, 'placement'), 'head examples in raw text do not shift placement');

$unfinished = '<style>.complete{display:block}</style>' . str_repeat('<style>', 4096);
$assert(array('.complete{display:block}') === array_column(StyleTagScanner::scan($unfinished), 'content'), 'An unfinished raw-text element does not prevent earlier complete styles from being returned.');

if ($failures > 0) {
    exit(1);
}

fwrite(STDOUT, "style-tag-scanner: passed\n");
