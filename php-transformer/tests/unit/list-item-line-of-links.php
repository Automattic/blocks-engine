<?php
declare(strict_types=1);

/**
 * A list item that is a line of rich text stays a core/list-item, with its
 * links, line breaks and spaces. It was split into a paragraph per fragment
 * when two of its links had a class, including one the engine adds from the
 * capture's rule matches. The split dropped the `<br>` and the spaces around
 * the text, so words ran together and the item wrapped onto another line.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tests/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    // name => item, whether the capture matched `.refs a`, whether it is a list item
    'captured links around text and a break' => array( '<a href="/a" data-blocks-engine-node-id="a">Title</a> by Someone<br><a href="/b" data-blocks-engine-node-id="z">example.com/b</a>', true, true ),
    'captured links alone'                   => array( '<a href="/a" data-blocks-engine-node-id="a">Title</a> <a href="/b" data-blocks-engine-node-id="z">example.com/b</a>', true, true ),
    'authored link classes and a break'      => array( '<a class="title" href="/a">Title</a><br><a class="url" href="/b">example.com/b</a>', false, true ),
    'authored link classes around text'      => array( '<a class="title" href="/a">Title</a> by <a class="url" href="/b">Someone</a>', false, true ),
    'authored fragments alone are a card'    => array( '<a class="title" href="/a">Title</a> <span class="dek">Summary</span>', false, false ),
);
foreach ( $cases as $name => list($item, $captured, $isListItem) ) {
    $html = '<html><head><style data-blocks-engine-node-id="s">.refs a{overflow-wrap:anywhere}</style></head><body data-blocks-engine-node-id="b">'
        . '<p data-blocks-engine-node-id="p">Intro</p><ul class="refs" data-blocks-engine-node-id="u"><li data-blocks-engine-node-id="i">' . $item . '</li></ul></body></html>';
    $options = array();
    if ( $captured ) {
        $sidecar = box_tree_fixture_sidecar('index.html', $html, array_fill_keys(array( 's', 'b', 'p', 'u', 'i', 'a', 'z' ), array()));
        $tree = json_decode($sidecar['content'], true, flags: JSON_THROW_ON_ERROR);
        $matches = array( array( array( 'a', 'z' ) ) );
        $tree['rule_matches'] = array(
            'schema'    => BoxTree::RULE_MATCHES_SCHEMA,
            'sheets'    => array( array( 'owner' => 's', 'inline' => 0 ) ),
            'rules'     => array( array( 'sheet' => 0, 'path' => array( 0 ), 'selector' => '.refs a', 'selectors' => array( array( 'text' => '.refs a' ) ) ) ),
            'viewports' => array( 'desktop' => $matches, 'mobile' => $matches ),
        );
        $options['box_tree'] = $tree;
    }
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    $markup = (string) $result['serialized_blocks'];
    if ( $captured !== str_contains($markup, BoxTree::RULE_MATCH_CLASS_PREFIX) ) {
        throw new RuntimeException("{$name}: rule-match classes are present only with captured evidence (fixture premise): {$markup}");
    }
    if ( $isListItem !== str_contains($markup, '<!-- wp:list-item') || $isListItem === str_contains($markup, '"tagName":"li"') ) {
        throw new RuntimeException("{$name}: expected " . ( $isListItem ? 'a native list item' : 'a card group' ) . ": {$markup}");
    }
    $line = static fn (string $html): string => trim((string) preg_replace('/<a [^>]*?(href="[^"]*")[^>]*>/', '<a $1>', $html));
    if ( $isListItem && ( 1 !== preg_match('#<li[^>]*>(.*?)</li>#s', $markup, $saved) || $line($saved[1]) !== $line($item) ) ) {
        throw new RuntimeException("{$name}: the links, breaks and spaces of the line are kept in order: {$markup}");
    }
    if ( 'pass' !== ( $result['source_reports']['wp_block_validity']['status'] ?? null ) ) {
        throw new RuntimeException("{$name}: the blocks are valid");
    }
}

echo "List item line of links contract passed.\n";
