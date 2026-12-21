<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
$files = require dirname(__DIR__) . '/fixtures/slideshow-components.php';
$compiler = new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler();
$artifact = array('entrypoint' => 'website/index.html', 'files' => $files);
$shared = $compiler->prepareShared($artifact);
$compiled = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)))->toArray();
if (!str_contains(json_encode($compiled), 'authored-carousel')) throw new RuntimeException('Artifact compiler omitted slideshow');
$projection = (new CapturedDialogProjector())->project($files);
$result = (new HtmlTransformer())->transform($projection['files'][0]['content'])->toArray();
$markup = $result['serialized_blocks'];
if (1 !== substr_count($markup, '<!-- wp:custom/authored-carousel ') || 5 !== substr_count($markup, '<!-- wp:image ')
    || str_contains($markup, 'example.org') || str_contains($markup, '-319px') || !str_contains($markup, 'data-carousel-swipe="true"')
    || !str_contains($markup, '"initialSlide":2')) throw new RuntimeException('Slideshow frame/materialization contract failed: ' . $markup);
$report = json_decode($files[2]['content'], true);
$report['pages'][0]['components'][0]['status'] = 'partial';
$report['pages'][0]['components'][0]['slideshow']['frames'][1]['media'] = array();
$files[2]['content'] = json_encode($report);
$partial = (new CapturedDialogProjector())->project($files);
if (!str_contains(json_encode($partial['diagnostics']), 'slide-1')) throw new RuntimeException('Missing slot diagnostic absent');
$missingFiles = require dirname(__DIR__) . '/fixtures/slideshow-components.php';
$missingReport = json_decode($missingFiles[2]['content'], true);
$missingReport['pages'][0]['components'][0]['slideshow']['frames'][4]['media'][0]['asset'] = 'https://example.org/missing.jpg';
$missingFiles[2]['content'] = json_encode($missingReport);
$missing = (new CapturedDialogProjector())->project($missingFiles);
$missingBlocks = (new HtmlTransformer())->transform($missing['files'][0]['content'])->toArray()['serialized_blocks'];
if (!str_contains(json_encode($missing['diagnostics']), 'slide-4') || !str_contains($missing['files'][0]['content'], 'data-blocks-engine-slideshow')
    || !str_contains($missingBlocks, '<!-- wp:custom/authored-carousel ')) {
    throw new RuntimeException('Missing final slideshow asset should diagnose its slot while preserving authored carousel');
}
// A captured "slideshow" whose every view shows all frames never pages: it is
// a static grid, so its source cards stay native content, not a carousel.
$grid = $compiler->compile(array('entrypoint' => 'website/index.html', 'files' => require dirname(__DIR__) . '/fixtures/static-grid-slideshow.php'))->toArray()['serialized_blocks'];
foreach (array('First project', 'Second project', 'Third project', 'Description of the third project.') as $text) {
    if (!str_contains($grid, $text)) throw new RuntimeException('Static grid lost "' . $text . '": ' . $grid);
}
if (str_contains($grid, 'authored-carousel') || 3 !== substr_count($grid, '<!-- wp:image ')) {
    throw new RuntimeException('Captured views showing every frame must keep a static grid, not a carousel: ' . $grid);
}
echo "Slideshow components passed\n";
