<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EditorCanvasStylesheets;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// An editor-only arm stays in the sheet visitors download when a later rule
// could tie with it in the editor. A later selector list ties only through
// an arm of equal specificity, and a `::before`/`::after` arm styles its
// generated box, never an element. Weighing the list as a whole, or the
// pseudo-element arm as unreadable, kept every editor arm declaring the same
// property in the front-end sheet.
$css = ':root .editor-styles-wrapper .panel{position:relative}'
    . ':root .editor-styles-wrapper .rail::before{position:absolute}'
    . '#gallery .item .link,.card{position:relative;display:block}'
    . '.rail:before{position:absolute;top:0}'
    . '.rail{position:relative}';
$parts = EditorCanvasStylesheets::separate($css);
$assert(null !== $parts, 'Editor arms no later rule can tie with leave the front-end sheet.');
[$frontend, $editor] = $parts;
$assert(! str_contains($frontend, 'editor-styles-wrapper'), 'The front-end sheet keeps no editor arm: ' . $frontend);
$assert(str_contains($frontend, '#gallery .item .link,.card{position:relative;display:block}') && str_contains($frontend, '.rail:before{position:absolute;top:0}'), 'Front-end rules are kept: ' . $frontend);
$assert(':root .editor-styles-wrapper .panel{position:relative}:root .editor-styles-wrapper .rail::before{position:absolute}' === $editor, 'Both editor arms move to the extract: ' . $editor);

// A rule that stays and ties with a moved arm on another value would lose to
// it in the extract. The extract states that declaration again after the arm,
// in its own media context, so the canvas computes what the one sheet did and
// visitors download no editor rule. An arm of the list ties like a rule of its
// own, and a pseudo-element arm only with the same generated box.
$tied = EditorCanvasStylesheets::separate(
    ':root .editor-styles-wrapper .panel{position:relative}'
    . ':root .editor-styles-wrapper .rail::before{position:absolute}'
    . '.card,.a .b .c{position:static;color:red}'
    . '@media (min-width:600px){.g .h .i{position:sticky}}'
    . '.d .e .f{position:absolute!important;margin:0}'
    . '.x .y .z::after{position:static}.x .y .z:before{position:static}'
);
$assert('.card,.a .b .c{position:static;color:red}@media (min-width:600px){.g .h .i{position:sticky}}.d .e .f{position:absolute!important;margin:0}.x .y .z::after{position:static}.x .y .z:before{position:static}' === ($tied[0] ?? null), 'Visitors load every rule but the editor arms: ' . json_encode($tied));
$assert(':root .editor-styles-wrapper .panel{position:relative}:root .editor-styles-wrapper .rail::before{position:absolute}.a .b .c{position:static}@media (min-width:600px){.g .h .i{position:sticky}}.x .y .z:before{position:static}' === $tied[1], 'The extract states only the tied declarations again: ' . $tied[1]);

// A tie on the same value has no loser, so nothing is stated again.
$same = EditorCanvasStylesheets::separate('.editor-styles-wrapper .panel{position:relative}.a .b{position:relative}');
$assert('.a .b{position:relative}' === ($same[0] ?? null) && '.editor-styles-wrapper .panel{position:relative}' === $same[1], 'A rule stating the same value does not hold the arm: ' . json_encode($same));

// The editor does not load a second copy of the sheet for one small arm.
$rivals = '';
for ($i = 0; $i < 60; ++$i) $rivals .= '.row-' . $i . ' .cell{position:static}';
$assert(null === EditorCanvasStylesheets::separate('.editor-styles-wrapper .panel{position:relative}' . $rivals), 'An arm whose rivals weigh far more than it stays in place.');

// Rows inside the canvas carry the editor's own element classes. No visitor's
// page does, unless the source's content was pasted from an editor.
$sheet = array('kind' => 'css', 'source_path' => 'site.css', 'target_path' => 'assets/site.css', 'token' => 'asset-1', 'frame_fallback' => true, 'scopes' => array(), 'content' => '.card{color:red}.shell:where(:not(.editor-styles-wrapper *))>img{width:100%}'
    . str_repeat('.shell>.block-editor-inner-blocks>.block-editor-block-list__layout,.shell .is-root-container{display:contents}', 3));
$split = EditorCanvasStylesheets::split(array($sheet), '<p class="card">Rye</p>');
$assert(2 === count($split) && '.card{color:red}.shell:where(:not(.editor-styles-wrapper *))>img{width:100%}' === $split[0]['content'], 'Visitors load no rule for the editor\'s own elements, and keep one that only excludes the canvas: ' . $split[0]['content']);
$assert('editor' === $split[1]['stylesheet_target'] && 3 === substr_count($split[1]['content'], 'is-root-container'), 'The editor loads them.');
// A page not saved yet has no stylesheets of its own: it borrows the sheet.
$assert(true === ($split[1]['frame_fallback'] ?? null), 'A canvas that borrows the sheet borrows its extract too.');
$assert(array($sheet) === EditorCanvasStylesheets::split(array($sheet), '<div class="block-editor-inner-blocks">Rye</div>'), 'Content that prints such a class keeps its rules.');

// A later rule with nested rules (`&:hover{…}`, as Tailwind v4 writes its
// variants) ties only through the properties its nested rules declare, at
// any weight. Reading its body as unreadable kept every editor arm before it
// in the front-end sheet, whatever it declared.
$nested = EditorCanvasStylesheets::separate(
    ':where(:root) .editor-styles-wrapper{--accent:#0a7}'
    . ':root .editor-styles-wrapper .panel{position:relative}'
    . '.hover\:underline{@media (hover:hover){&:hover{text-decoration-line:underline}}}'
    . '.a,.b>.c{&:focus{color:red}}'
);
$assert(null !== $nested, 'Editor arms whose properties no nested rule declares leave the front-end sheet.');
$assert(':where(:root) .editor-styles-wrapper{--accent:#0a7}:root .editor-styles-wrapper .panel{position:relative}' === $nested[1], 'Both editor arms move past the nested rules: ' . $nested[1]);
$assert(! str_contains($nested[0], 'editor-styles-wrapper') && str_contains($nested[0], '&:hover{text-decoration-line:underline}') && str_contains($nested[0], '&:focus{color:red}'), 'The nested rules stay whole: ' . $nested[0]);

// A nested rule weighs more than its parent: `.card{&:hover{…}}` is (0,2,0)
// and ties with an editor arm of that weight declaring the same property.
$tiedNested = EditorCanvasStylesheets::separate(
    '.editor-styles-wrapper .x{position:relative}'
    . '.card{&:hover{position:static}}'
);
$assert(null === $tiedNested, 'An editor arm a nested rule ties with stays in place.');

echo "editor-canvas-extract-rival-weights: ok\n";
