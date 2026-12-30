<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Classed panes participate in the media-text layout gates through their
// stylesheet. Text laid over an image is one layered box at the widths where it
// overlaps, whichever mechanism the author used; only panes that never overlap
// are a media-text split.
$base = '.row{display:grid;position:relative}.photo{width:100%;height:100%;object-fit:cover}.copy{padding:30px}';
$panes = '<img class="photo" src="photo.jpg" alt="Portrait"><div class="copy"><h2>A thoughtful quotation</h2><p>The author</p></div>';
$cases = array(
    // name => array(css, row children, becomes media-text)
    'badge positioned by a class' => array(
        '.row{display:flex;align-items:center}.frame{width:100%;aspect-ratio:3/4;overflow:hidden}.photo{width:100%;height:100%;object-fit:cover}.absolute{position:absolute}.hidden{display:none}@media(min-width:640px){.shown{display:block}}.note{bottom:-24px;left:-24px;padding:24px}',
        '<div class="frame"><img class="photo" src="photo.jpg" alt="Portrait"></div><div class="absolute hidden shown note"><p>A thoughtful quotation.</p><p>The author</p></div>',
        false,
    ),
    'children share one grid cell' => array( $base . '.row>*{grid-area:1/1}', $panes, false ),
    'children share a named area' => array( $base . '.row{grid-template-areas:"stack"}.row>*{grid-area:stack}', $panes, false ),
    'children share a cell through longhands' => array( $base . '.photo{grid-column:1/-1;grid-row:1}.copy{grid-column-start:1;grid-row:1/span 2}', $panes, false ),
    'children share a cell from a breakpoint up' => array( $base . '@media(min-width:900px){.row>*{grid-area:1/1}}', $panes, false ),
    'text positioned from a breakpoint up' => array( $base . '@media(min-width:900px){.copy{position:absolute;inset:0}}', $panes, false ),
    'text positioned below a breakpoint' => array( $base . '@media(max-width:600px){.copy{position:absolute;inset:0}}', $panes, false ),
    'image positioned from a breakpoint up' => array( $base . '@media(min-width:900px){.photo{position:absolute;inset:0}}', $panes, false ),
    'panes in neighbouring columns' => array( $base . '.row{grid-template-columns:40% 60%}.photo{grid-area:1/1}.copy{grid-area:1/2}', $panes, true ),
    'panes sharing only a row' => array( $base . '.row{grid-template-columns:40% 60%}.row>*{grid-row:1}', $panes, true ),
    'overridden shared cell' => array( $base . '.row{grid-template-columns:40% 60%}.row>*{grid-area:1/1}.row>.copy{grid-column:2}', $panes, true ),
    'relative panes' => array( $base . '.row{grid-template-columns:40% 60%}.copy{position:relative}', $panes, true ),
);

$failures = array();
foreach ( $cases as $name => list( $css, $children, $isMediaText ) ) {
    $blocks = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<style>' . $css . '</style><main><div class="row">' . $children . '</div></main>' ),
    ))->toArray()['serialized_blocks'];
    if ( $isMediaText !== str_contains($blocks, '<!-- wp:media-text') ) {
        $failures[] = $name . ( $isMediaText ? ': side-by-side panes must stay media-text' : ': an overlay must not become a media-text pane' );
    }
    if ( ! $isMediaText && ( ! str_contains($blocks, '<!-- wp:image') || str_contains($blocks, '<!-- wp:html') ) ) {
        $failures[] = $name . ': keep the image editable in its source layout';
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo 'Classed media overlay passed (' . count($cases) . " cases)\n";
