<?php
declare(strict_types=1);

/**
 * #6107: a paint-free text wrapper that only animates in on viewport entrance
 * folds into its paragraph. The entrance plays on the box the runtime
 * observes, which the box tree shows the paragraph shares, so the captured
 * entrance, the state attribute it sets, and the wrapper's compiled
 * animation rule all move to the paragraph.
 *
 * - Child runs no animation of its own: the wrapper folds, and the paragraph
 *   carries the wrapper's class, entrance and state attribute.
 * - The capture saw the child run an animation of its own (one no rule the
 *   fold reads declares, such as a script's): the wrapper's would replace
 *   it, so the wrapper is kept.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function rwfve_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-viewport-entrance: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $childAnimation): string {
    $box = array(0, 0, 1440, 40);
    $idle = array('animation-name' => 'none');
    $nodes = array(
        'h' => array('styles' => $idle), 'hd' => array('styles' => $idle), 's' => array('styles' => $idle),
        'b' => array('box' => $box, 'styles' => $idle), 'w' => array('box' => $box, 'styles' => $idle),
        'p' => array('box' => $box, 'styles' => array('animation-name' => $childAnimation)),
        'q' => array('box' => array(0, 40, 1440, 40), 'styles' => $idle),
    );
    $entrance = (string) json_encode(array(
        'attributes' => array('data-interact-enter' => array('before' => null, 'after' => 'done')),
        'rootMargin' => '0px', 'threshold' => array(0.15), 'repeat' => false,
        'cssAnimations' => array(array('name' => 'fade', 'timing' => array('duration' => 1200, 'fill' => 'backwards'), 'frames' => array(array('offset' => 0, 'opacity' => '0'), array('offset' => 1, 'opacity' => '1')))),
    ));
    $css = '@keyframes fade{from{opacity:0}to{opacity:1}}@keyframes spin{to{rotate:1turn}}'
        . '.rich-text{animation:fade 1.2s backwards;view-timeline:--rich-text}.lede{color:red}p{margin:0}';
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><style data-blocks-engine-node-id="s">' . $css . '</style></head>'
        . '<body data-blocks-engine-node-id="b">'
        . '<div class="rich-text" data-interact-enter="done" ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="' . htmlspecialchars($entrance, ENT_QUOTES) . '" data-blocks-engine-node-id="w">'
        . '<p class="lede" data-blocks-engine-node-id="p">Animated in</p></div>'
        . '<p data-blocks-engine-node-id="q">After</p></body></html>';
    $sidecar = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $matched = array(array('.rich-text', array('w')), array('.lede', array('p')), array('p', array('p', 'q')));
    $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 's', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
    foreach ($matched as $index => [$selector, $ids]) {
        $table['rules'][] = array('sheet' => 0, 'path' => array($index + 2), 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
        foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($ids);
    }
    $tree['rule_matches'] = $table;
    $sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        $sidecar,
    )))->toArray();
    return (string) $result['serialized_blocks'];
};

// 1. The child runs no animation: the entrance wrapper folds into its paragraph.
$folded = $compile('none');
rwfve_assert(str_contains($folded, 'be-m-'), 'the capture table should compile the rules: ' . $folded);
rwfve_assert(! str_contains($folded, '<!-- wp:group'), 'the entrance wrapper should fold into its paragraph: ' . $folded);
rwfve_assert(1 === preg_match('/<!-- wp:paragraph (\{.*?\}) -->\s*<p[^>]*class="[^"]*\brich-text\b[^"]*\blede\b/s', $folded, $match), 'the paragraph should take the wrapper class: ' . $folded);
$attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$runtime = $attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array();
rwfve_assert(isset($runtime[CaptureEvidence::VIEWPORT_ENTRANCE]) && str_contains((string) $runtime[CaptureEvidence::VIEWPORT_ENTRANCE], '"fade"'), 'the paragraph should carry the wrapper entrance: ' . $match[1]);
rwfve_assert('done' === ($runtime['data-interact-enter'] ?? null), 'the paragraph should carry the entrance state attribute: ' . $match[1]);

// 2. The capture saw the child run its own animation: the wrapper's would replace it, so the wrapper is kept.
$kept = $compile('spin');
rwfve_assert(1 === preg_match('/<!-- wp:group (\{.*?\}) -->\s*<div[^>]*\brich-text\b/s', $kept), 'a wrapper whose animation would replace the child\'s should be kept: ' . $kept);

echo "restated-wrapper-fold-viewport-entrance: ok\n";
