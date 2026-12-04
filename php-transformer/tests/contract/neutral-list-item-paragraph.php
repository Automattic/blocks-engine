<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (?array $paragraphEvidence, string $css = ''): string {
    $html = '<!doctype html><html><head><title>Checklist</title><link rel="stylesheet" href="s.css"></head><body><main>'
        . '<ul><li data-blocks-engine-node-id="item"><p data-blocks-engine-node-id="text">Check the labels &amp; links.</p></li>'
        . '<li class="note">Check the contrast.</li></ul></main></body></html>';
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'li, p { margin: 0; padding: 0; } ' . $css),
    );
    if (null !== $paragraphEvidence) {
        $files[] = box_tree_fixture_v3(box_tree_fixture_sidecar('index.html', $html, array(
            'item' => array('styles' => array('display' => 'list-item', 'list-style-position' => 'outside', 'isolation' => 'auto')),
            'text' => array_replace(array('styles' => array('list-style-position' => 'outside', 'isolation' => 'auto')), $paragraphEvidence),
        )));
    }
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};

// Unsupported state selectors on a sibling item cannot reach the paragraph.
$native = $compile(array(), '.note:not(:disabled) p, .note:not(:disabled)._active { color: red; }');
if (! str_contains($native, '<!-- wp:list') || 2 !== substr_count($native, '<!-- wp:list-item')
    || str_contains($native, '"tagName":"li"') || str_contains($native, '"tagName":"ul"')
    || 1 !== preg_match('/<li(?:\s[^>]*)?>Check the labels &amp; links\.<\/li>/', $native)) {
    throw new RuntimeException('A capture-proven neutral paragraph must become editable list-item text without Group wrappers.');
}

foreach (array(
    'missing capture' => $compile(null),
    'paragraph margin at one viewport' => $compile(array('viewports' => array('mobile' => array('styles' => array('margin-bottom' => '8px'))))),
    'interactive paint' => $compile(array(), 'li:hover > p { color: red; }'),
    'potentially matching unsupported state' => $compile(array(), 'li:not(:disabled) > p { color: red; }'),
    'relational selector' => $compile(array(), 'li:has(> p) { color: red; }'),
) as $case => $kept) {
    if (! str_contains($kept, '"tagName":"li"') || ! str_contains($kept, '<!-- wp:paragraph')) {
        throw new RuntimeException("The structural item must remain for {$case}.");
    }
}

echo "Neutral list item paragraph contract passed.\n";
