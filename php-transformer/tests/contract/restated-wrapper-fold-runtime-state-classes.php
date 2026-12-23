<?php
declare(strict_types=1);

/**
 * A capture records on an element the classes a script had added to it by
 * the time it was read. That record is chrome comparison evidence: nothing
 * restores it on the front end, so it is no reason to keep a wrapper whose
 * fold is otherwise proven.
 *
 * - A geometry- and paint-neutral wrapper folds into a child whose only
 *   runtime attribute is that record.
 * - The record stays on the survivor, without a class the wrapper authored:
 *   chrome comparison would otherwise strip an authored class.
 * - Nor is an authored `data-*` attribute only author CSS reads: the child
 *   keeps it, and the fold proves the selectors that name it.
 * - Every other guard still decides: an unlike box, wrapper paint, an
 *   attribute a script selects, a selector relating it to its place in the
 *   wrapper, and missing box-tree evidence each keep the wrapper. A child a
 *   script addresses fares as it does without the record.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function rwfr_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-runtime-state-classes: {$message}\n");
        exit(1);
    }
}

$box = array(8, 120, 1424, 200);
$page = static fn (string $childAttributes, string $wrapperClass = 'col', string $script = ''): string => '<html><head><link rel="stylesheet" href="s.css"></head><body>'
    . '<header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
    . '<div class="' . $wrapperClass . '" data-blocks-engine-node-id="w"><div ' . $childAttributes . ' data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>'
    . '</div></div><p>Outro</p></main>' . $script . '</body></html>';
$compile = static function (string $html, array $nodes, string $css = '.col{margin:0}.col .inner{color:blue}'): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    );
    if (array() !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);
$record = static function (string $markup): ?string {
    preg_match_all('/<!-- wp:group (\{.*?\}) -->/', $markup, $groups);
    foreach ($groups[1] as $json) {
        $attrs = json_decode($json, true);
        if (str_contains((string) ($attrs['className'] ?? ''), 'inner')) return $attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::RUNTIME_STATE_CLASSES] ?? null;
    }
    return null;
};
$neutral = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$observed = 'class="inner ready" ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="ready"';

rwfr_assert($folded($compile($page('class="inner ready"'), $neutral)), 'the wrapper should fold without the record');

// 1. The record alone does not keep the wrapper, and survives the fold.
$markup = $compile($page($observed), $neutral);
rwfr_assert($folded($markup), 'the record of script-added classes alone should not keep the wrapper: ' . $markup);
rwfr_assert('ready' === $record($markup), 'the survivor should keep the record: ' . $markup);

// 2. A class the wrapper authored (and author CSS reads, so it is kept) is
// not one a script added to the survivor.
$stateCss = '.col{margin:0}.col .inner{color:blue}.ready{line-height:2}';
$markup = $compile($page('class="inner ready open" ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="ready open"', 'col ready'), $neutral, $stateCss);
rwfr_assert($folded($markup) && 'open' === $record($markup), 'the record should drop the class the wrapper authored: ' . $markup);
$markup = $compile($page($observed, 'col ready'), $neutral, $stateCss);
rwfr_assert($folded($markup) && null === $record($markup) && ! str_contains($markup, 'blocksEngineRuntimeAttributes'), 'a record left empty should go: ' . $markup);

// 3. Every other guard still decides.
$smaller = $neutral;
$smaller['c']['box'] = array(8, 140, 1424, 160);
rwfr_assert($wrapperKept($compile($page($observed), $smaller)), 'a child box unlike the wrapper\'s must keep it');
$painted = $neutral;
$painted['w']['styles'] = array('box-shadow' => 'rgb(1, 2, 3) 0px 0px 4px 0px');
rwfr_assert($wrapperKept($compile($page($observed), $painted, '.col{box-shadow:0 0 4px rgb(1,2,3)}.col .inner{color:blue}')), 'a painting wrapper must stay');
// A script that addresses the child still finds it: the survivor is the
// child, with its class, exactly as without the record.
$script = '<script>document.querySelector(".inner").addEventListener("click", function () { this.hidden = true; });</script>';
$plain = $compile($page('class="inner ready"', 'col', $script), $neutral);
$markup = $compile($page($observed, 'col', $script), $neutral);
rwfr_assert($folded($plain) === $folded($markup) && 1 === preg_match('/<div[^>]*class="[^"]*\binner\b/', $markup), 'a script-addressed child must fare as it does without the record: ' . $markup);
// An attribute only author CSS reads stays on the child, so its rules still
// match; one a script selects, or a selector relating the child to its place in
// the wrapper, keeps the wrapper.
$slot = 'class="inner" data-slot="content"';
$slotCss = '.col{margin:0}[data-slot="content"]{color:blue}[data-slot="content"]>p{line-height:2}';
$markup = $compile($page($slot), $neutral, $slotCss);
rwfr_assert($folded($markup) && str_contains($markup, '"data-slot":"content"'), 'an attribute only author CSS reads should not keep the wrapper, and should stay on the child: ' . $markup);
foreach (array(
    'a script selects the attribute' => array($slotCss, '<script>document.querySelectorAll("[data-slot]").forEach(function (n) { n.hidden = true; });</script>'),
    'a structural selector finds the child by its place in the wrapper' => array($slotCss . '[data-slot="content"]:nth-child(1){color:red}', ''),
    'a sibling selector would gain the child' => array($slotCss . 'p+[data-slot="content"]{color:red}', ''),
) as $case => [$css, $script]) {
    rwfr_assert($wrapperKept($compile($page($slot, 'col', $script), $neutral, $css)), "the wrapper must stay when {$case}");
}
rwfr_assert($wrapperKept($compile($page($observed), array())), 'without box-tree evidence the wrapper must stay');

echo "restated-wrapper-fold-runtime-state-classes: ok\n";
