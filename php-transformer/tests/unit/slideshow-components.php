<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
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
// A frame that recorded no media resolves its image by the frame's own URL;
// an image-only frame whose image resolves nowhere is omitted and diagnosed.
$report['pages'][0]['components'][0]['slideshow']['frames'][1]['media'] = array();
$files[2]['content'] = json_encode($report);
$ownUrl = (new CapturedDialogProjector())->project($files);
if (array() !== $ownUrl['diagnostics'] || 5 !== substr_count($ownUrl['files'][0]['content'], '<img src="../website/assets/')) {
    throw new RuntimeException('A frame without recorded media should resolve its own image: ' . json_encode($ownUrl['diagnostics']));
}
$report['pages'][0]['components'][0]['slideshow']['frames'][1]['html'] = '<div><img src="https://example.org/missing.jpg"></div>';
$files[2]['content'] = json_encode($report);
$partial = (new CapturedDialogProjector())->project($files);
if (!str_contains(json_encode($partial['diagnostics']), 'slide-1') || 4 !== substr_count($partial['files'][0]['content'], '<img ')) {
    throw new RuntimeException('An unresolved image-only frame should be omitted with a slot diagnostic');
}
// A frame with its own text (a review card) stays without its unresolved image.
$report['pages'][0]['components'][0]['slideshow']['frames'][1]['html'] = '<div><img src="https://example.org/missing.jpg"><p>Caption two</p></div>';
$files[2]['content'] = json_encode($report);
$captioned = (new CapturedDialogProjector())->project($files);
$captionedContent = $captioned['files'][0]['content'];
if (!str_contains(json_encode($captioned['diagnostics']), 'slide-1') || !str_contains($captionedContent, 'Caption two')
    || 4 !== substr_count($captionedContent, '<img ') || str_contains($captionedContent, 'missing.jpg')) {
    throw new RuntimeException('A text frame should stay without its unresolved image: ' . $captionedContent);
}
// The slides' image paths never replace the route's own path: scripts after the
// slider stay bound to the page, whether the last slide's image resolves or not.
foreach (array('resolved' => false, 'unresolved' => true) as $case => $unresolved) {
    $boundFiles = require dirname(__DIR__) . '/fixtures/slideshow-components.php';
    $boundReport = json_decode($boundFiles[2]['content'], true);
    if ($unresolved) {
        $boundFrames = &$boundReport['pages'][0]['components'][0]['slideshow']['frames'];
        $lastFrame = 4; // The last real slide; a loop clone follows it.
        $boundFrames[$lastFrame]['media'] = array();
        $boundFrames[$lastFrame]['html'] = '<div><img src="https://example.org/missing.jpg"><p>Last caption</p></div>';
        unset($boundFrames);
    }
    $boundFiles[2]['content'] = json_encode($boundReport);
    $boundPage = HtmlSerialization::parseDocument($boundFiles[0]['content']);
    $boundRoot = $boundPage->getElementById(ltrim($boundReport['pages'][0]['components'][0]['selector'], '#'));
    if (null === $boundRoot) throw new RuntimeException('The slideshow fixture root should be an id selector');
    $boundRoot->appendChild($boundPage->createElement('script', 'slider()'));
    $boundPage->getElementsByTagName('body')->item(0)->appendChild($boundPage->createElement('script', 'after()'));
    $boundFiles[0]['content'] = (string) HtmlSerialization::documentHtml($boundPage);
    $scriptCount = $boundPage->getElementsByTagName('script')->length;
    $boundFiles[] = array('path' => 'website/after.js', 'source' => 'inline-script', 'content' => 'after()',
        'inline_references' => array(array('source_path' => $boundFiles[0]['path'], 'selector' => 'script:nth-of-type(' . $scriptCount . ')')));
    $bound = (new CapturedDialogProjector())->project($boundFiles);
    $selectors = array();
    foreach ($bound['files'] as $file) {
        if ('inline-script' !== ($file['source'] ?? null)) continue;
        foreach ($file['inline_references'] ?? array() as $reference) $selectors[] = $reference['selector'] ?? null;
    }
    if (array('script:nth-of-type(' . ($scriptCount - 1) . ')') !== $selectors) {
        throw new RuntimeException("A script after a slideshow should stay bound to its page ($case last image): " . json_encode($selectors));
    }
}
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
// Without usable asset evidence no slide image resolves: the source slider keeps
// its images instead of becoming text-only slides.
$unprovenFiles = require dirname(__DIR__) . '/fixtures/slideshow-components.php';
$unprovenReport = json_decode($unprovenFiles[2]['content'], true);
foreach ($unprovenReport['pages'][0]['components'][0]['slideshow']['frames'] as &$unprovenFrame) $unprovenFrame['html'] .= '<p>Caption</p>';
unset($unprovenFrame);
$unprovenFiles[2]['content'] = json_encode($unprovenReport);
$unprovenFiles = array_values(array_filter($unprovenFiles, static fn (array $file): bool => 'asset-evidence.json' !== $file['path']));
$unproven = (new CapturedDialogProjector())->project($unprovenFiles);
if (str_contains($unproven['files'][0]['content'], 'data-blocks-engine-slideshow') || !str_contains($unproven['files'][0]['content'], 'Frozen')
    || !str_contains(json_encode($unproven['diagnostics']), 'captured_slideshow_partial')) {
    throw new RuntimeException('A slideshow whose images all stay unresolved should keep its source: ' . $unproven['files'][0]['content']);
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
