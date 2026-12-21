<?php
declare(strict_types=1);

/**
 * A host's client-script policy strips executable markup from a captured
 * document before it reaches the compiler. Box-tree evidence stays bound to
 * that document through its scriptless hash
 * ({@see BoxTree::scriptlessHash()}): the SHA-256 of the document without
 * comments, script elements and script preload links. Those carry no box,
 * so removing them leaves every observation true.
 *
 * - Evidence binds a document whose bytes still hash to `source_hash`.
 * - A document whose scripts, script preloads or comments a host removed
 *   still binds through `scriptless_source_hash`.
 * - A sidecar without `scriptless_source_hash` still needs the exact bytes.
 * - Any other change (text, attributes, a stylesheet link) leaves the
 *   evidence stale: the route converts as it does without evidence.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

function btsb_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "box-tree-scriptless-binding: {$message}\n");
        exit(1);
    }
}

$captured = '<!doctype html><html><head><link rel="stylesheet" href="s.css">'
    . '<link rel="modulepreload" href="/app.js"><link rel="preload" as="script" href="/chunk.js">'
    . '<script src="/vendor.js"></script><script type="application/json" id="model">{"a":"</p>"}</script>'
    . '</head><body><!-- builder: <link rel="modulepreload" href="/x.js"> -->'
    . '<header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><script>window.tracked = "<div>";</script><p data-blocks-engine-node-id="p2">Two</p>'
    . '</div></div><p>Outro</p></main>'
    . '<script data-blocks-engine-capture-native-control-runtime>(function(){})()</script></body></html>';

/** What an inert client-script policy hands the compiler: every script and script preload removed. */
$policy = static function (string $html): string {
    foreach (array_reverse(HtmlTagScanner::scan($html, 'script')) as $script) {
        $html = substr_replace($html, '', $script['offset'], $script['end_offset'] - $script['offset']);
    }
    return (string) preg_replace('#<link\b[^>]*\brel="(?:modulepreload|preload)"[^>]*>#i', '', $html);
};
$served = $policy($captured);
btsb_assert($served !== $captured && ! str_contains($served, '<script') && ! str_contains($served, 'as="script"'), 'the policy fixture should strip scripts and script preloads');

// The scriptless form is what the producer and the compiler both hash.
btsb_assert(BoxTree::scriptlessHash($captured) === BoxTree::scriptlessHash($served), 'removing scripts, script preloads and comments should not change the scriptless hash');
btsb_assert(1 === preg_match('/^[a-f0-9]{64}$/D', BoxTree::scriptlessHash($captured)), 'the scriptless hash should be a lowercase SHA-256');
btsb_assert(BoxTree::scriptlessHash($captured) !== BoxTree::scriptlessHash(str_replace('href="s.css"', 'href="t.css"', $captured)), 'a stylesheet link is bound');
btsb_assert(BoxTree::scriptlessHash($captured) !== BoxTree::scriptlessHash(str_replace('>One<', '>Uno<', $captured)), 'document text is bound');
btsb_assert(BoxTree::scriptlessHash('<p>a</p><script>if (a < b) {}</script><p>b</p>') === hash('sha256', '<p>a</p><p>b</p>'), 'a script body is raw text up to its end tag');
btsb_assert(BoxTree::scriptlessHash('<p>a</p><!-- <script>x</script> --><p>b</p>') === hash('sha256', '<p>a</p><p>b</p>'), 'a comment is removed whole');
btsb_assert(BoxTree::scriptlessHash('<style>a::after{content:"<script>"}</style>') === hash('sha256', '<style>a::after{content:"<script>"}</style>'), 'markup inside raw text is not a script');

$box = array(8, 120, 1424, 200);
$neutral = array('w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$css = '.col{font-family:serif}.col .inner{padding:1px}';

/** The capture's sidecar: bound to the captured bytes, as the producer wrote it. */
$sidecar = static function (bool $scriptless) use ($captured, $neutral): array {
    $sidecar = box_tree_fixture_sidecar('index.html', $captured, $neutral);
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    if ($scriptless) $tree[BoxTree::SCRIPTLESS_HASH_KEY] = BoxTree::scriptlessHash($captured);
    $sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    return $sidecar;
};
$compile = static function (string $html, ?array $sidecar) use ($css): string {
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    if (null !== $sidecar) $files[] = $sidecar;
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bcol\b(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);

// Without evidence the consumed wrapper stays; with exact bytes it folds.
$without = $compile($served, null);
btsb_assert($wrapperKept($without), 'without evidence the wrapper should be kept: ' . $without);
btsb_assert($folded($compile($captured, $sidecar(true))), 'evidence should bind the captured bytes');
btsb_assert($folded($compile($captured, $sidecar(false))), 'a sidecar without a scriptless hash should still bind the captured bytes');

// The host stripped scripts: the scriptless hash still binds the evidence.
$served_folded = $compile($served, $sidecar(true));
btsb_assert($folded($served_folded), 'evidence should stay bound after a host strips scripts: ' . $served_folded);
btsb_assert(! str_contains($served_folded, BoxTree::NODE_ATTRIBUTE), 'the node-id carrier should not reach saved markup');

// An older sidecar names only the captured bytes.
btsb_assert($compile($served, $sidecar(false)) === $without, 'a sidecar without a scriptless hash should not bind rewritten bytes');

// Any other rewrite leaves the evidence stale.
foreach (array(
    'text' => str_replace('>One<', '>Uno<', $served),
    'attribute' => str_replace('class="inner"', 'class="inner wide"', $served),
    'stylesheet link' => str_replace('href="s.css"', 'href="s.css?v=2"', $served),
) as $change => $html) {
    btsb_assert($compile($html, $sidecar(true)) === $compile($html, null), "a {$change} change should leave the evidence stale");
}

echo "box-tree-scriptless-binding: passed\n";
