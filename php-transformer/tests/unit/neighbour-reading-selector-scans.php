<?php
declare(strict_types=1);

/**
 * Rules that read an element's position or neighbours are answered around that
 * element, not from the whole page: `.list-7 > :nth-child(2)` reads the
 * children of `.list-7`, and asking whether anything notices that one empty
 * box is gone reads only inside its parent.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'neighbour-reading-selector-scans: ' . $message . PHP_EOL);
        exit(1);
    }
};

$reads = array();
foreach ( array( 10, 20 ) as $count ) {
    $css = '.panel{position:relative}.backdrop{position:absolute;top:0;bottom:0;left:0;width:100%;overflow:hidden}.fill{height:100%}'
        . '.content p:nth-child(2){color:#345}';
    $body = '';
    $nodes = array();
    for ( $i = 0; $i < $count; ++$i ) {
        $box = array( 8, 120 + 200 * $i, 1424, 200 );
        $nodes += array(
            "w$i" => array( 'box' => $box, 'styles' => array( 'position' => 'relative' ) ),
            "b$i" => array( 'box' => $box, 'styles' => array( 'position' => 'absolute', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden' ) ),
            "f$i" => array( 'box' => $box ),
            "c$i" => array( 'box' => $box ),
        );
        $css .= ".list-$i>:nth-child(2){color:#0$i}";
        $body .= "<div class=\"panel\" data-blocks-engine-node-id=\"w$i\">"
            . "<div class=\"backdrop\" data-blocks-engine-node-id=\"b$i\"><div class=\"fill\" data-blocks-engine-node-id=\"f$i\"></div></div>"
            . "<div class=\"content list-$i\" data-blocks-engine-node-id=\"c$i\"><p>One $i</p><p>Two <span class=\"mark\">$i</span></p></div></div>";
    }
    $html = '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro</p>' . $body . '</main></body></html>';
    AuthorStyleAnalysis::$neighbourCandidateReads = 0;
    $markup = (string) ( new ArtifactCompiler() )->compile(array( 'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => $html ),
        array( 'path' => 's.css', 'kind' => 'css', 'content' => $css . '.mark{color:#456}' ),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    ) ))->toArray()['serialized_blocks'];
    $reads[$count] = AuthorStyleAnalysis::$neighbourCandidateReads;
    $assert($count === substr_count($markup, 'One '), 'every panel should be converted');
    $assert(! str_contains($markup, 'backdrop'), 'the unseen empty boxes should be left out');
}
$assert($reads[10] > 0 && $reads[20] < 3 * $reads[10], 'candidate reads should grow with the panels, not panels times rules: ' . json_encode($reads));
echo 'neighbour-reading-selector-scans: candidate reads ' . json_encode($reads) . PHP_EOL;
