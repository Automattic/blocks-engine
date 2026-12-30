<?php
declare(strict_types=1);

/**
 * A capture of a page with one document per device renames ids that occur in
 * both and records the original on each element, so a hash link can scroll to
 * the copy that shows. That record is no reason to keep a wrapper whose fold
 * is otherwise proven (#5648).
 *
 * - The child's record stays on the child, which keeps its box.
 * - The wrapper's record moves onto a child without one.
 * - Two different records fold only when no link names the wrapper's.
 * - An unlike box and missing box-tree evidence still keep the wrapper.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function rwff_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-responsive-fragment: {$message}\n");
        exit(1);
    }
}

$box = array(8, 120, 1424, 200);
$fragment = static fn (string $id): string => ' ' . CaptureEvidence::RESPONSIVE_FRAGMENT . '="' . $id . '"';
$group = '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>';
$page = static fn (string $wrapper, string $child, string $link = '', string $tag = 'div', string $content = ''): string => '<html><head><link rel="stylesheet" href="s.css"></head><body>'
    . '<header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro ' . $link . '</p>'
    . '<div class="col"' . $wrapper . ' data-blocks-engine-node-id="w"><' . $tag . ' class="inner"' . $child . ' data-blocks-engine-node-id="c">'
    . ('' === $content ? $group : $content) . '</' . $tag . '></div><p>Outro</p></main></body></html>';
$compile = static function (string $html, array $nodes): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.col{margin:0}.col .inner{color:blue}'),
    );
    if (array() !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<(?:div|p)[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);
$record = static function (string $markup): ?string {
    preg_match_all('/<!-- wp:(?:group|paragraph) (\{.*?\}) -->/', $markup, $blocks);
    foreach ($blocks[1] as $json) {
        $attrs = json_decode($json, true);
        if (str_contains((string) ($attrs['className'] ?? ''), 'inner')) return $attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::RESPONSIVE_FRAGMENT] ?? null;
    }
    return null;
};
$neutral = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$text = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box));
$link = '<a href="#outer">Jump</a>';

// 1. The child's record does not keep the wrapper and stays on the child.
$markup = $compile($page('', $fragment('inner')), $neutral);
rwff_assert($folded($markup) && 'inner' === $record($markup), 'a child with a record should take the wrapper and keep it: ' . $markup);

// 2. The wrapper's record moves onto a child without one, linked or not.
foreach (array('', $link) as $source) {
    $markup = $compile($page($fragment('outer'), '', $source), $neutral);
    rwff_assert($folded($markup) && 'outer' === $record($markup), 'the wrapper\'s record should move onto a group: ' . $markup);
    $markup = $compile($page($fragment('outer'), '', $source, 'p', 'Text'), $text);
    rwff_assert($folded($markup) && 'outer' === $record($markup), 'the wrapper\'s record should move onto a paragraph: ' . $markup);
}

// 3. One element carries one record: the wrapper's goes only when unlinked.
$markup = $compile($page($fragment('outer'), $fragment('inner')), $neutral);
rwff_assert($folded($markup) && 'inner' === $record($markup), 'an unlinked wrapper record should be dropped: ' . $markup);
rwff_assert($wrapperKept($compile($page($fragment('outer'), $fragment('inner'), $link), $neutral)), 'a linked wrapper record the child cannot take must keep the wrapper');

// 4. Every other guard still decides.
$smaller = $neutral;
$smaller['c']['box'] = array(8, 140, 1424, 160);
rwff_assert($wrapperKept($compile($page($fragment('outer'), $fragment('inner')), $smaller)), 'a child box unlike the wrapper\'s must keep it');
rwff_assert($wrapperKept($compile($page($fragment('outer'), $fragment('inner')), array())), 'without box-tree evidence the wrapper must stay');

echo "restated-wrapper-fold-responsive-fragment: ok\n";
