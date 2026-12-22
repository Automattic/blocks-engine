<?php
declare(strict_types=1);

/**
 * A sibling-combinator rule still reaches its subject when one of the siblings
 * is a loose inline link that became its own paragraph.
 *
 * `<p>A</p><a class="more">More</a><p>B</p>` lowers the link into a synthetic
 * paragraph, so `.more + p` and `p + .more` no longer describe adjacent
 * siblings. Each row lists the text of every element the authored rule selects
 * in the source; the emitted stylesheet must select exactly the same text.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$link = '<a class="more" href="/more/">More</a>';
$cases = array(
    'link before a paragraph' => array( '.copy .more + p', '<p>A</p>' . $link . '<p>B</p><p>C</p>', array( 'B' ) ),
    'link type before a paragraph' => array( '.copy a + p', '<p>A</p>' . $link . '<p>B</p><p>C</p>', array( 'B' ) ),
    'general sibling' => array( '.copy .more ~ p', '<p>A</p>' . $link . '<p>B</p><p>C</p>', array( 'B', 'C' ) ),
    'link before a heading' => array( '.copy .more + h3', '<p>A</p>' . $link . '<h3>B</h3>', array( 'B' ) ),
    'descendant of the next sibling' => array( '.copy .more + .box p', '<p>A</p>' . $link . '<div class="box"><p>B</p></div><p>C</p>', array( 'B' ) ),
    'link after a paragraph' => array( '.copy p + .more', '<p>A</p>' . $link . '<p>B</p>', array( 'More' ) ),
    'link after a link' => array( '.copy .more + .more', $link . '<a class="more" href="/last/">Last</a><p>B</p>', array( 'Last' ) ),
    'another link in between' => array( '.copy .more + p', '<p>A</p>' . $link . '<a class="last" href="/last/">Last</a><p>B</p>', array() ),
);

$failures = array();
foreach ( $cases as $name => [ $selector, $content, $expected ] ) {
    $css = '.copy p{margin:0}.more{display:inline-flex;margin:14px 0 8px}' . $selector . '{letter-spacing:.08em}';
    $html = '<!doctype html><html lang="en"><head><title>Copy</title><style>' . $css . '</style></head><body><main><div class="copy">' . $content . '</div></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    $elements = iterator_to_array(HtmlSerialization::parseDocument($markup)->getElementsByTagName('*'), false);
    $specificity = CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector));
    $selected = array();
    ( new CssStylesheetTransformer() )->visitStyleRules(
        implode("\n", array_column($result['assets'] ?? array(), 'content')),
        static function (string $prelude, string $body) use ($elements, $specificity, $name, &$selected, &$failures): void {
            if ( ! str_contains($body, 'letter-spacing:.08em') ) {
                return;
            }
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
                $parsed = CssSelectorMatcher::parse($arm);
                foreach ( $elements as $index => $element ) {
                    if ( CssSelectorMatcher::matches($element, $parsed)['matches'] ) {
                        $selected[$index] = trim($element->textContent);
                        if ( CssSelectorMatcher::specificityCounts($parsed)['ids'] !== $specificity['ids'] ) {
                            $failures[] = $name . ': the projected arm changes the id specificity: ' . $arm;
                        }
                    }
                }
            }
        }
    );
    ksort($selected);
    if ( $expected !== array_values($selected) ) {
        $failures[] = $name . ': expected ' . json_encode($expected) . ', selected ' . json_encode(array_values($selected)) . "\n" . $markup;
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "synthetic paragraph carrier sibling selector contract passed\n";
