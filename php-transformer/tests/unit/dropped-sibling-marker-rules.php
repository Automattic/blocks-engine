<?php
/**
 * A rule that reaches an element through an empty marker sibling
 * (`.at-start ~ div .slide`) still applies once conversion drops the marker.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<!doctype html><html><head><style>'
    . '#slide{transform:translateX(100px);width:80px}.at-start ~ div #slide{transform:none}'
    . '</style></head><body><main><div class="wrap"><div class="at-start" style="display:none"></div>'
    . '<div class="track"><div id="slide"><p>One</p></div></div></div><p>After</p></main></body></html>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array()));

if ( str_contains($markup, 'at-start') ) {
    fwrite(STDERR, "The empty marker is expected to be left out.\n");
    exit(1);
}
preg_match('/id="slide" class="([^"]*)"/', $markup, $slide);
$marker = current(preg_grep('/semantic-[0-9a-f]+-\d+$/', explode(' ', $slide[1] ?? '')) ?: array());
if ( false === $marker || 1 !== preg_match('/(?:^|[},])\s*:where\(\.' . preg_quote((string) $marker, '/') . '\)[^{},~]*(?:,[^{}]*)?\{transform:none\}/', $css) ) {
    fwrite(STDERR, "The rule behind the dropped marker does not reach the slide.\n" . $css . "\n");
    exit(1);
}

// A rule between two kept siblings needs no marker, wherever an empty element
// was left out above them: the line stays one line of text.
$line = (string) ((new HtmlTransformer())->transform('<!doctype html><html><head><style>.address + .phone{margin-left:14px}</style></head><body><main>'
    . '<div class="at-start"></div><div class="line"><span class="address">1 Main St</span><span class="phone">555-0123</span></div></main></body></html>')->toArray()['serialized_blocks'] ?? '');
if ( str_contains($line, 'semantic-') ) {
    fwrite(STDERR, "A rule that names no dropped element marks its subject.\n" . $line . "\n");
    exit(1);
}
fwrite(STDOUT, "dropped sibling marker rules passed\n");
