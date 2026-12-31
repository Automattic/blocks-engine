<?php
declare(strict_types=1);

/**
 * A wrapper folds into its only child when no rule could tell. A rule that
 * reaches nothing on a page, and a declaration nothing below it reads, are
 * no reason to keep one.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$box = array(0, 120, 1440, 400);
$compile = static function (string $css, string $before = '', array $child = array(), array $title = array(), string $outer = 'id="page" class="outer"') use ($box): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>' . $before
        . '<div class="around" data-blocks-engine-node-id="h"><div ' . $outer . ' data-blocks-engine-node-id="w"><div id="offer" class="inner" data-blocks-engine-node-id="c">'
        . '<h2 class="head" data-blocks-engine-node-id="t">Prices</h2><p class="text" data-blocks-engine-node-id="p">One session</p></div></div></div></main><footer><p>Foot</p></footer></body></html>';
    $boxes = array('box' => $box);
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'div,h2,p{margin:0;padding:0}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => $boxes, 'h' => $boxes, 'w' => $boxes + array('styles' => array('box-sizing' => str_contains($css, 'border-box') ? 'border-box' : 'content-box')), 'c' => $boxes + array('styles' => $child + array('box-sizing' => 'content-box')),
            't' => array('box' => array(0, 120, 1440, 40), 'styles' => $title + array('box-sizing' => 'content-box')), 'p' => array('box' => array(0, 160, 1440, 40), 'styles' => array('box-sizing' => 'content-box')),
        )),
    )))->toArray();
    $css = implode("\n", array_map(static fn (array $file): string => str_ends_with((string) ($file['path'] ?? ''), '.css') ? (string) ($file['content'] ?? '') : '', $result['assets'] ?? array()));
    return array((string) $result['serialized_blocks'], $css);
};
$failures = array();

// Rules for a shadow host reach nothing on a page: `:host` is only something inside a shadow tree.
$host = '.outer{min-height:40px}:host(:not(.phone)) .outer{padding:20px}:host .outer>*{color:red}';
$plain = 'class="outer"';
$hosted = static fn (array $page): bool => 1 === preg_match('/<div (?=[^>]*\bid="offer")[^>]*class="(?=[^"]*\bouter\b)[^"]*"/', $page[0]);
if (! $hosted($compile($host, '', array(), array(), $plain))) $failures[] = 'a rule for a shadow host keeps a wrapper';
if ($hosted($compile('.outer{min-height:40px}:not(:host) .outer>.inner:only-child{color:red}', '', array(), array(), $plain))) $failures[] = 'a rule for all but a shadow host was taken for one that reaches nothing';

// A box sizing is not inherited by itself: what is inside with a padding keeps its own.
$padded = array('padding-top' => '10px');
if (! $hosted($compile('.outer{min-height:40px;box-sizing:border-box}.head{padding-top:10px}', '', array(), $padded, $plain))) $failures[] = 'a box sizing nothing inherits keeps a wrapper';
if ($hosted($compile('.outer{min-height:40px;box-sizing:border-box}.head{padding-top:10px;box-sizing:inherit}', '', array(), $padded, $plain))) $failures[] = 'a box sizing something inherits moved';
if ($hosted($compile('.outer{min-height:40px;box-sizing:border-box}.inner{padding-top:10px}', '', $padded, array(), $plain))) $failures[] = 'a box sizing moved to a padded box';

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-idle-rules:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-idle-rules: ok\n";
