<?php
declare(strict_types=1);

/**
 * A text box folds into its heading although one of its rules counts levels.
 *
 * `.rich > * > :first-child` reaches the words at the start of the heading.
 * On the heading itself, `.rich` would reach a level deeper. The rule keeps
 * what it reached and stays out of the heading otherwise.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwi_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-spared-inside: {$message}\n");
        exit(1);
    }
}

/** @return array{0: string, 1: string} The blocks and the page's stylesheet. */
$compile = static function (string $box, string $rule = '.rich > * > :first-child{vertical-align:top}'): array {
    $html = '<!doctype html><html><head><style>h2,p{margin:0}.rich{letter-spacing:1px}' . $rule . '</style></head><body><main data-blocks-engine-node-id="m">'
        . '<div class="rich" data-blocks-engine-node-id="w">' . $box . '</div>'
        . '<div class="rich" data-blocks-engine-node-id="o"><p data-blocks-engine-node-id="p"><span>One</span> text</p><p data-blocks-engine-node-id="q">Two</p></div></main></body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1000, 100)),
        'w' => array('box' => array(0, 0, 1000, 40)),
        'c' => array('box' => array(0, 0, 1000, 40)),
        'o' => array('box' => array(0, 40, 1000, 48)),
        'p' => array('box' => array(0, 40, 1000, 24)),
        'q' => array('box' => array(0, 64, 1000, 24)),
    );
    $result = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray();
    $css = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write) {
        if (str_ends_with((string) $write['target_path'], '.css') && ! str_contains((string) $write['target_path'], 'editor')) $css .= (string) ($write['payload']['data'] ?? '');
    }
    return array((string) $result['serialized_blocks'], $css);
};

[$blocks, $css] = $compile('<h2 class="title" data-blocks-engine-node-id="c"><span class="tone"><span class="face">Title</span></span></h2>');
rwi_assert(1 === preg_match('~<h2[^>]* class="(?=[^"]*\brich\b)(?=[^"]*\btitle\b)[^"]*\b(blocks-engine-attribute-[\w-]+)~', $blocks, $marker), 'the box should fold into its heading: ' . $blocks);
preg_match_all('/([^{}]*)\{[^{}]*vertical-align:\s*top[^{}]*\}/', $css, $rules);
$selectors = implode(',', $rules[1]);
rwi_assert(1 === preg_match('/\.rich:where\(:not\(\.' . preg_quote($marker[1], '/') . '\)\)\s*>\s*\*\s*>\s*:first-child/', $selectors), 'the rule should stay out of the heading: ' . $selectors);
rwi_assert(0 === preg_match('/\.rich\s*>\s*\*/', $selectors), 'no form of the rule should reach deeper into the heading: ' . $selectors);
rwi_assert(1 === preg_match('/\.rich:where\(h2\):where\(\.blocks-engine-attribute-[\w-]+\)\s*>\s*:first-child/', $selectors), 'the rule should still reach what it reached in the heading: ' . $selectors);

// Only a line of text is spared: other rules and later folds read a container's content.
[$kept] = $compile('<div class="card" data-blocks-engine-node-id="c"><h2><span><i>Title</i></span></h2><div class="rich"><p><b>Lead</b> text</p><p>More</p></div></div>');
rwi_assert(0 === preg_match('~class="(?=[^"]*\brich\b)(?=[^"]*\bcard\b)~', $kept), 'a rule at work inside the child should keep the box: ' . $kept);
// A generated box has no place for the guard.
[$pseudo] = $compile('<h2 class="title" data-blocks-engine-node-id="c"><span class="tone"><span class="face">Title</span></span></h2>', '.rich > * > :first-child::after{content:"."}');
rwi_assert(0 === preg_match('~<h2[^>]* class="[^"]*\brich\b~', $pseudo), 'a generated box should keep the box: ' . $pseudo);

// A line the rule stays out of is no reason to keep the boxes around others.
$html = '<!doctype html><html><head><style>h2,p{margin:0}.pane .rich > * > :first-child{vertical-align:top}</style></head><body><main data-blocks-engine-node-id="m">'
    . '<div class="pane" data-blocks-engine-node-id="a"><div class="rich" data-blocks-engine-node-id="b"><h2 class="first" data-blocks-engine-node-id="c"><span class="tone"><span class="face">Title</span></span></h2></div><p data-blocks-engine-node-id="d">Beside</p></div>'
    . '<div class="pane" data-blocks-engine-node-id="e"><div class="slot" data-blocks-engine-node-id="f"><div class="rich second" data-blocks-engine-node-id="g"><div class="cell" data-blocks-engine-node-id="j"><p data-blocks-engine-node-id="h">One</p><p data-blocks-engine-node-id="i">Two</p></div><p data-blocks-engine-node-id="k">Three</p></div></div></div></main></body></html>';
$nodes = array('m' => array('box' => array(0, 0, 1000, 200)), 'a' => array('box' => array(0, 0, 1000, 64)), 'd' => array('box' => array(0, 40, 1000, 24)), 'h' => array('box' => array(0, 64, 1000, 20)), 'i' => array('box' => array(0, 84, 1000, 20)), 'j' => array('box' => array(0, 64, 1000, 40)), 'k' => array('box' => array(0, 104, 1000, 20)));
foreach (array('b', 'c') as $id) $nodes[$id] = array('box' => array(0, 0, 1000, 40));
foreach (array('e', 'f', 'g') as $id) $nodes[$id] = array('box' => array(0, 64, 1000, 60));
$beside = (string) (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray()['serialized_blocks'];
rwi_assert(1 === preg_match('~<h2[^>]* class="(?=[^"]*\brich\b)[^"]*\bfirst\b~', $beside), 'the first line should take its box, or nothing is tested: ' . $beside);
rwi_assert(1 === preg_match('~<div[^>]* class="(?=[^"]*\bpane\b)(?=[^"]*\brich\b)[^"]*\bsecond\b~', $beside), 'the boxes around the other lines should be one: ' . $beside);

echo "restated-wrapper-fold-spared-inside: ok\n";
