<?php
declare(strict_types=1);

// Issue #8789: `<bdi>` and `<bdo>` are phrasing content. A list item holding
// one took the structural group path and lost the element's text (a
// `<bdi>`-only item vanished), and a paragraph dropped the tag. Both stay
// inline RichText, with the isolation or override element kept.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$cases = array(
    'bdi list item' => array(
        '<ul><li>All <bdi>Adobe</bdi></li><li><bdi>Blender</bdi></li></ul>',
        'core/list',
        array( '<li>All <bdi>Adobe</bdi></li>', '<li><bdi>Blender</bdi></li>' ),
    ),
    'bdo list item' => array(
        '<ul><li>All <bdo dir="rtl">Adobe</bdo></li></ul>',
        'core/list',
        array( '<li>All <bdo dir="rtl">Adobe</bdo></li>' ),
    ),
    'bdi paragraph' => array(
        '<p>All <bdi>Adobe</bdi></p>',
        'core/paragraph',
        array( '<p>All <bdi>Adobe</bdi></p>' ),
    ),
    'bdo paragraph' => array(
        '<p>All <bdo dir="rtl">Adobe</bdo></p>',
        'core/paragraph',
        array( '<p>All <bdo dir="rtl">Adobe</bdo></p>' ),
    ),
);

foreach ( $cases as $label => list( $html, $blockName, $expected ) ) {
    $result = ( new HtmlTransformer() )->transform('<!doctype html><html><head></head><body><main>' . $html . '</main></body></html>')->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $missing = array_filter($expected, static fn (string $fragment): bool => ! str_contains($markup, $fragment));
    if ( $blockName !== ($result['blocks'][0]['blockName'] ?? null) || array() !== $missing
        || str_contains($markup, 'blocks-engine-synthetic-paragraph')
        || 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? null)
        || 0 !== ($result['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) ) {
        $failures[] = "FAIL [{$label}]\n{$markup}";
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
fwrite(STDOUT, 'bidi inline rich text tests: passed (' . count($cases) . " cases)\n");
