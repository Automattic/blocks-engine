<?php
declare(strict_types=1);

/**
 * A class the source gave an element leaves its block when nothing the theme
 * ships reads it. One a rule, a script or an anchor names stays, and so does
 * one whose removal would change what a class attribute selector matches.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
};
$html = '<!doctype html><html lang="en"><head><title>Guide</title><link rel="stylesheet" href="base.css"></head><body><main>'
    . '<h1 class="lead builder-heading">Guide</h1>'
    . '<section class="panel builder-section"><p class="note builder-text">One</p><p class="note scripted">Two</p></section>'
    . '<p class="tone label-end builder-last">Three</p>'
    . '<h2 id="chapter" class="lead chapter">Four</h2>'
    . '<p class="only-name">Five</p>'
    . '</main><script src="view.js"></script></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => 'example', 'files' => array(
    'index.html' => $html,
    'base.css' => '.lead{color:#123456}.panel{padding:20px;background:#eee}.note{margin:4px}.tone{color:#345678}[class$="label-end"]{letter-spacing:2px}',
    'view.js' => 'document.querySelectorAll(".scripted").forEach(function(node){node.title="x";});',
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$markup = $plan['pages'][0]['canonical_block_markup'];
$has = static fn(string $class): bool => 1 === preg_match('/(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])/', $markup);

foreach (array('builder-heading', 'builder-section', 'builder-text') as $class) $assert(!$has($class), "Nothing reads .$class, so no block carries it.");
foreach (array('lead', 'panel', 'note', 'tone') as $class) $assert($has($class), "A rule selects .$class.");
$assert($has('scripted'), 'A script selects .scripted.');
$assert(1 === preg_match('/class="[^"]*\bchapter\b/', $markup), 'An anchor of the same name keeps its class.');
$assert($has('builder-last'), 'Without .builder-last the attribute would end in label-end and match [class$="label-end"].');
preg_match_all('/<!-- wp:\S+ (\{.*?\}) -->\s*<(?:h1|h2|p|section)\b[^>]*class="([^"]*)"/', $markup, $blocks, PREG_SET_ORDER);
$assert(count($blocks) > 3, 'The page has blocks to compare.');
foreach ($blocks as $block) foreach (explode(' ', json_decode($block[1], true)['className'] ?? '') as $class) {
    $assert('' === $class || in_array($class, explode(' ', $block[2]), true), "The block comment and its HTML both hold .$class.");
}
fwrite(STDOUT, "unused-source-classes: ok\n");
