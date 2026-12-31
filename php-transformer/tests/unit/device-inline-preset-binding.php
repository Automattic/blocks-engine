<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

// A device document's inline value replaces the element's style at runtime.
// A core preset class is !important and would mask it, so a property another
// device overrides names its preset in the inline slot the runtime replaces;
// the same value without device evidence binds the preset class.
$heading = static fn (string $text, string $evidence): string => '<h2 style="line-height:0.9em;font-size:80px"' . $evidence . '>' . $text . '</h2>';
$device = ' data-blocks-engine-capture-device-inline="' . htmlspecialchars('{"mobile":"line-height:0.9em;font-size:55px"}', ENT_QUOTES) . '"';
$body = '';
foreach (range(1, 4) as $index) $body .= $heading('Plain ' . $index, '') . '<p style="font-size:80px">Copy ' . $index . '</p>';
$body .= $heading('Scoped', $device);
// On mobile this heading drops its own size and inherits the replayed ancestor's.
$ancestor = ' ' . CaptureEvidence::DEVICE_INLINE . '="' . htmlspecialchars('{"mobile":"font-size:55px"}', ENT_QUOTES) . '"';
$dropSize = ' ' . CaptureEvidence::DEVICE_INLINE . '="' . htmlspecialchars('{"mobile":"line-height:0.9em"}', ENT_QUOTES) . '"';
$body .= '<section style="font-size:80px"' . $ancestor . '>' . $heading('Inheriting', $dropSize) . '</section>';
$html = '<!doctype html><html><head><title>Sizes</title><style>section > h2{font-size:inherit}</style></head><body><main>' . $body . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = '';
foreach ($plan['pages'] as $page) $markup .= (string) ($page['canonical_block_markup'] ?? '');
$tag = static function (string $text) use ($markup): string {
    if (1 !== preg_match('/<h2\b([^>]*)>' . preg_quote($text, '/') . '<\/h2>/', $markup, $match)) throw new RuntimeException("Heading $text is missing.");
    return $match[1];
};
if (1 !== preg_match('/has-[a-z0-9-]+-font-size/', $tag('Plain 1'))) throw new RuntimeException('Control: a repeated size binds its font-size preset. ' . $tag('Plain 1'));
foreach (array('Inheriting', 'Scoped') as $text) {
    $scoped = $tag($text);
    if (1 === preg_match('/has-[a-z0-9-]+-font-size/', $scoped) || 1 !== preg_match('/font-size:var\(--wp--preset--font-size--[a-z0-9-]+\)/', $scoped)) throw new RuntimeException('A device-overridden size names its preset inline, never as a class (' . $text . '): ' . $scoped);
}
if (!str_contains($markup, 'font-size:55px')) throw new RuntimeException('The device keeps its own size.');

// The device runtime replaces the whole inline style, so a value the device
// overrides, one the block's class supplies and one the device drops all bind
// in that slot, never as an !important class.
$evidence = ' data-blocks-engine-capture-device-inline="' . htmlspecialchars('{"mobile":"font-size:14px"}', ENT_QUOTES) . '"';
$body = '';
foreach (range(1, 4) as $index) $body .= '<p class="copy" style="font-size:16px">Plain ' . $index . '</p>';
$body .= '<div id="box"><p class="copy" style="font-size:16px"' . $evidence . '>Classed</p><p class="copy" style="color:#123456;font-size:16px"' . $evidence . '>Declared</p></div>';
$css = 'body{color:#000;font-family:Arial,sans-serif}.copy{color:#000;font-family:Arial,sans-serif}#box .copy{color:#123456;font-family:Georgia,serif}';
$html = '<!doctype html><html><head><title>Copy</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
$tag = static function (string $text) use ($markup): string {
    if (1 !== preg_match('/<p\b([^>]*)>' . $text . '<\/p>/', $markup, $match)) throw new RuntimeException("Paragraph $text is missing.");
    return $match[1];
};
$classed = $tag('Classed');
foreach (array('color:var(--wp--preset--color--', 'font-family:var(--wp--preset--font-family--', 'font-size:var(--wp--preset--font-size--') as $expected) {
    if (!str_contains($classed, $expected)) throw new RuntimeException("A value the device style omits or overrides binds in place: $expected missing in $classed");
}
if (1 === preg_match('/has-[a-z0-9-]+-(?:color|font-family|font-size)\b/', str_replace('has-text-color', '', $classed))) throw new RuntimeException('No preset class outlives the device style: ' . $classed);
if (1 !== preg_match('/[" ;]color:var\(--wp--preset--color--/', $tag('Declared')) || 1 === preg_match('/has-(?!text-color)[a-z0-9-]+-color\b/', $tag('Declared'))) throw new RuntimeException('A declared colour the device drops binds in place: ' . $tag('Declared'));
echo "Device-inline preset binding passed.\n";
