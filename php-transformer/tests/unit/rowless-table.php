<?php
declare(strict_types=1);

// Core saves nothing for a `core/table` without rows, not even its caption, so
// any markup stored for one is invalid in the editor. Tables with rows keep
// their block.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

const CSS = '.reset{margin:0}table{border-collapse:collapse}.list{border-bottom:1px solid #ccc;margin-top:20px}.apart{border-collapse:separate;border-spacing:0;border:2px solid red}';

/** @return array{markup:string,css:string} */
function compileTable(string $body): array
{
    $page = '<!doctype html><html><head><title>Stock</title><style>' . CSS . '</style></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page,
        'fill.js'    => 'document.querySelector(".stock").insertRow();',
    ) ))->toArray();

    return array( 'markup' => $result['serialized_blocks'], 'css' => implode("\n", array_column($result['assets'], 'content')) );
}

$box = 'blocks-engine-empty-table-box';
$cases = array(
    // label => array( source, expected in the markup, absent from the markup )
    'a margin keeps the box'                         => array( '<p class="reset">Item</p><table class="list"><tbody> </tbody></table>', array( 'class="wp-block-group list', $box ), array() ),
    'collapsed neighbour margins stay apart'         => array( '<p>Item</p><table></table><p>Next</p>', array( $box ), array() ),
    'separate borders paint'                         => array( '<p class="reset">Item</p><table class="apart"></table>', array( $box ), array() ),
    'a height takes space'                           => array( '<p class="reset">Item</p><table style="height:30px"></table>', array( $box ), array() ),
    'a flex item takes a gap'                        => array( '<div style="display:flex;gap:10px"><p>Item</p><table></table><p>Next</p></div>', array( $box ), array() ),
    'an inert table is dropped'                      => array( '<p class="reset">Item</p><table><tbody></tbody></table><p class="reset">Next</p>', array( 'Item', 'Next' ), array( $box, '<table' ) ),
    'a hidden table is dropped'                      => array( '<p>Item</p><table class="list" style="display:none"></table><p>Next</p>', array( 'Item' ), array( $box, '<table' ) ),
    'an id a script may use keeps the table'         => array( '<table id="rows" class="list"><tbody></tbody></table><script>document.querySelector("#rows tbody").innerHTML="<tr><td>1</td></tr>";</script>', array( '<!-- wp:html --><table id="rows" class="list"><tbody></tbody></table>' ), array( $box ) ),
    'a class a script uses keeps the table'          => array( '<table class="list stock"></table><script src="fill.js"></script>', array( '<table class="list stock"></table>' ), array( $box ) ),
    'an event handler keeps the table'               => array( '<table class="list" onclick="fill()"></table>', array( '<!-- wp:html -->', '<table class="list">' ), array( $box ) ),
    'a caption keeps its text'                       => array( '<table><caption>Sizes</caption></table>', array( 'Sizes' ), array( '<table' ) ),
);

foreach ( $cases as $label => list( $body, $expected, $absent ) ) {
    $markup = compileTable($body)['markup'];
    if ( str_contains($markup, '<!-- wp:table') ) {
        throw new RuntimeException("A table without rows must not become core/table ({$label}): {$markup}");
    }
    foreach ( $expected as $needle ) {
        if ( ! str_contains($markup, $needle) ) {
            throw new RuntimeException("Missing {$needle} ({$label}): {$markup}");
        }
    }
    foreach ( $absent as $needle ) {
        if ( str_contains($markup, $needle) ) {
            throw new RuntimeException("Unexpected {$needle} ({$label}): {$markup}");
        }
    }
}

// Author type selectors follow a lowered table, but still match a kept one.
$lowered = compileTable('<p>Item</p><table></table><p>Next</p>')['css'];
if ( ! preg_match('/subject-tag-table\)[^{,]*\{border-collapse:collapse\}/', $lowered) || ! str_contains($lowered, $box . '){display:table}') ) {
    throw new RuntimeException('The empty group must keep the table box model and its author rules: ' . $lowered);
}
if ( ! str_contains(compileTable('<table id="rows"></table>')['css'], 'table{border-collapse:collapse}') ) {
    throw new RuntimeException('A kept table must stay reachable for its author type selector.');
}

foreach ( array(
    '<tr><td>A</td><td>B</td></tr>' => '<table><tbody><tr><td>A</td><td>B</td></tr></tbody></table>',
    '<tr></tr>'                     => '<table><tbody><tr></tr></tbody></table>',
) as $rows => $saved ) {
    $markup = compileTable('<table class="list"><tbody>' . $rows . '</tbody></table>')['markup'];
    if ( ! str_contains($markup, '<!-- wp:table') || ! str_contains($markup, $saved) ) {
        throw new RuntimeException('A table with rows must stay core/table: ' . $markup);
    }
}

echo "Rowless table passed.\n";
