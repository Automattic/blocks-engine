<?php
declare(strict_types=1);

/**
 * A tabs container keeps the siblings it does not consume: a heading before
 * the tablist stays as blocks around core/tabs instead of being dropped, and
 * a sibling between the tablist and its panels follows core/tabs, which the
 * editor resets when it holds a third block, and is shown between the two.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$tabs = static fn (string $between): string => '<section class="detail" id="detail"><div id="detail-heading"><h2>Project heading</h2></div>'
    . '<div class="tabs" role="tablist"><button role="tab" aria-selected="true" aria-controls="p0">Overview</button><button role="tab" aria-selected="false" aria-controls="p1">Notes</button></div>'
    . $between . '<div id="p0" role="tabpanel"><p>Overview text</p></div><div id="p1" role="tabpanel" hidden><p>Notes text</p></div><p>Trailing note</p></section>';
$markup = static fn (string $body): string => (string) ( ( new HtmlTransformer() )->transform('<!doctype html><html><body>' . $body . '</body></html>')->toArray()['serialized_blocks'] ?? '' );

$failures = array();
$wrapped = $markup($tabs(''));
foreach ( array( 'Project heading', 'Trailing note', '<!-- wp:tabs', 'Overview text', 'Notes text' ) as $needle ) {
    if ( ! str_contains($wrapped, $needle) ) {
        $failures[] = "missing {$needle}";
    }
}
if ( ! preg_match('/<!-- wp:group .*?"anchor":"detail".*?Project heading.*?<!-- wp:tabs .*?Notes text.*?Trailing note/s', $wrapped) ) {
    $failures[] = 'expected heading, tabs, trailing note in order inside the container group';
}
$result = ( new HtmlTransformer() )->transform('<!doctype html><html><body>' . $tabs('<p>Between</p>') . '</body></html>')->toArray();
$between = (string) $result['serialized_blocks'];
if ( ! preg_match('/Project heading.*?<!-- wp:group \{"className":"blocks-engine-tabs-content-between"\} -->.*?<!-- wp:tabs .*?Notes text.*?<!-- \/wp:tabs -->\s*<!-- wp:paragraph -->\s*<p>Between<\/p>.*?Trailing note/s', $between) ) {
    $failures[] = 'a sibling between the tablist and panels should follow core/tabs in one group: ' . $between;
}
if ( ! str_contains(implode("\n", array_column($result['assets'] ?? array(), 'content')), '.blocks-engine-tabs-content-between>.wp-block-tabs>.wp-block-tab-panels{order:1}') ) {
    $failures[] = 'the panels should be shown below the sibling';
}
foreach ( array(
    'another set of tabs between' => $tabs('<div role="tablist"><button role="tab">Other</button></div>'),
    'a container that lays out its children' => '<style>.detail{display:flex}</style>' . $tabs('<p>Between</p>'),
) as $case => $body ) {
    if ( str_contains($markup($body), '<!-- wp:tabs') ) {
        $failures[] = $case . ' should decline core/tabs';
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'tabs-container-siblings FAILED: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo "tabs-container-siblings: passed\n";
