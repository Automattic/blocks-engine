<?php
/**
 * A captured slideshow whose root holds far more than its slots (a theme
 * toggle swapping two footer logos, recorded with the whole page app root as
 * the slideshow) must not replace that root: the page content outside the
 * slots and navigation controls survives, and a diagnostic names the decline.
 */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;

$root = 'body > main:nth-of-type(1) > div:nth-of-type(1)';
$toggle = $root . ' > header:nth-of-type(1) > nav:nth-of-type(1) > div:nth-of-type(2) > button:nth-of-type(1)';
$slot = $root . ' > footer:nth-of-type(1) > div:nth-of-type(1) > div:nth-of-type(1) > div:nth-of-type(1) > a:nth-of-type(1) > span:nth-of-type(1) > img:nth-of-type(%d)';
$page = '<html><body><main><div><header><nav><div></div><div><button type="button">toggle</button></div></nav></header>'
    . '<section><h1>Frequently Asked Questions</h1><p>How long does shipping take?</p></section>'
    . '<footer><div><div><div><a href="/"><span><img src="https://example.org/a.png" alt="Logo"><img src="https://example.org/b.png" alt=""></span></a></div></div></div></footer>'
    . '</div></main></body></html>';
$frames = array(
    array('id' => 'slide-0', 'media' => array(array('asset' => 'https://example.org/a.png'))),
    array('id' => 'slide-1', 'media' => array(array('asset' => 'https://example.org/b.png'))),
);
$component = array('selector' => $root, 'kind' => 'carousel', 'function' => 'slideshow', 'status' => 'captured',
    'slideshow' => array('initial' => 1, 'active' => 1, 'slots' => array(sprintf($slot, 1), sprintf($slot, 2)), 'frames' => $frames,
        'navigation' => array(array('mode' => 'arrows')), 'views' => array(array('width' => 1440, 'framesPerView' => 1)),
        'next' => $toggle, 'previous' => $toggle));
$files = array(
    array('path' => 'website/faq/index.html', 'content' => $page),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.org/faq', 'path' => 'website/faq/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.org/faq', 'components' => array($component)))))),
    array('path' => 'website/assets/a.png', 'content' => 'fixture'),
    array('path' => 'website/assets/b.png', 'content' => 'fixture'),
    array('path' => 'asset-evidence.json', 'content' => json_encode(array('assets' => array(
        array('id' => 'https://example.org/a.png', 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/a.png'),
        array('id' => 'https://example.org/b.png', 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/b.png'),
    )))),
);

$projection = (new CapturedDialogProjector())->project($files);
$html = (string) $projection['files'][0]['content'];
foreach (array('Frequently Asked Questions', 'How long does shipping take?', 'toggle') as $text) {
    if (!str_contains($html, $text)) throw new RuntimeException('Slideshow projection discarded root content "' . $text . '": ' . $html);
}
if (str_contains($html, 'data-blocks-engine-slideshow')) throw new RuntimeException('A root holding content beyond its slides must not become a slideshow: ' . $html);
if (!str_contains(json_encode($projection['diagnostics']), 'captured_slideshow_root_content')) {
    throw new RuntimeException('Declined slideshow projection must emit captured_slideshow_root_content: ' . json_encode($projection['diagnostics']));
}

// The same slots in a root holding only the slides and their control still project.
$files[0]['content'] = '<html><body><main><div><header><nav><div></div><div><button type="button" aria-label="Next"></button></div></nav></header>'
    . '<footer><div><div><div><a href="/"><span><img src="https://example.org/a.png" alt="Logo"><img src="https://example.org/b.png" alt=""></span></a></div></div></div></footer>'
    . '</div></main></body></html>';
$slideshow = (new CapturedDialogProjector())->project($files);
if (!str_contains((string) $slideshow['files'][0]['content'], 'data-blocks-engine-slideshow')) {
    throw new RuntimeException('A root holding only its slots and controls must still project: ' . $slideshow['files'][0]['content']);
}
echo "Slideshow root content conservation passed\n";
