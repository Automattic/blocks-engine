<?php
declare(strict_types=1);

/**
 * A solid layer laid behind a section's content is the section's background.
 *
 * Site builders paint a section with an empty, absolutely positioned layer
 * before its content. When the box tree proves the layer paints one colour
 * over exactly the section, under everything else in it, the section takes the
 * colour and the layer is dropped, so the editor shows no empty Groups and the
 * colour is where an editor looks for it.
 *
 * Anything that could make the two paint differently keeps the layer.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function cll_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "covering-layer-lowering: {$message}\n");
        exit(1);
    }
}

/** @param array<string, array<string, mixed>> $overrides Per node id, merged over the proven case. */
$stylesheet = '';
$compile = static function (array $overrides = array(), string $css = '', string $extra = '', bool $evidence = true, string $attributes = '') use (&$stylesheet): string {
    $box = array(0, 0, 1000, 300);
    $layer = array('position' => 'absolute', 'top' => '0px', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden');
    $nodes = array(
        's' => array('box' => $box, 'styles' => array('position' => 'relative')),
        'l' => array('box' => $box, 'styles' => $layer),
        'f' => array('box' => $box, 'styles' => array('position' => 'absolute', 'top' => '0px', 'background-color' => 'rgb(232, 220, 200)')),
        'm' => array('box' => array(0, 0, 1000, 0)),
        'c' => array('box' => $box, 'styles' => array('position' => 'relative')),
        'h' => array('box' => array(0, 0, 1000, 40)),
        'p' => array('box' => array(0, 40, 1000, 24)),
    );
    foreach ($overrides as $id => $override) $nodes[$id] = array_replace_recursive($nodes[$id], $override);
    $html = '<!doctype html><html><head><style>'
        . '.band{position:relative;min-height:300px;--tint:#e8dcc8}'
        . '.layer{position:absolute;top:0;width:100%;height:100%;overflow:hidden}'
        . '.fill{position:absolute;top:0;width:100%;height:100%;background-color:var(--tint)}'
        . '.body{position:relative}h2,p{margin:0}' . $css
        . '</style></head><body>'
        . '<section class="band"' . $attributes . ' data-blocks-engine-node-id="s"><div id="bg-1" class="layer" data-blocks-engine-node-id="l">'
        . '<div class="fill" data-blocks-engine-node-id="f"></div><div class="media" data-blocks-engine-node-id="m"></div></div>'
        . '<div class="body" data-grid="offer" data-blocks-engine-node-id="c"><h2 data-blocks-engine-node-id="h">Quality care</h2><p data-blocks-engine-node-id="p">Every day</p></div></section>' . $extra . '</body></html>';
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html));
    if ($evidence) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
    $stylesheet = (string) ($result['source_reports']['compiled_site']['theme']['static_css'] ?? '');
    return (string) $result['serialized_blocks'];
};

$folded = static fn (string $blocks): bool => ! str_contains($blocks, 'layer') && ! str_contains($blocks, 'fill')
    && 1 === preg_match('/<section class="[^"]*\bband\b[^"]*" style="[^"]*background-color:rgb\(232, 220, 200\)/', $blocks);
$kept = static fn (string $blocks): bool => 1 === preg_match('/<div [^>]*class="[^"]*\blayer\b/', $blocks);

$proven = $compile();
cll_assert($folded($proven), 'a proven layer should become its section\'s background: ' . $proven);
$reset = $compile(array(), '.band{background:0 0}');
cll_assert($folded($reset), 'a background reset on the section should not keep the layer: ' . $reset);

// A rule that finds the content by an attribute reaches it by the class the
// editor has in its place, although the content is now the first child.
$addressed = $compile(array('c' => array('styles' => array('display' => 'grid'))), '.band{color:#111}[data-grid=offer]{display:grid;margin:0 auto}');
cll_assert(1 === preg_match('/\.(blocks-engine-attribute-[\w-]+)[^{}]*\{[^{}]*display:\s*grid/', $stylesheet, $marker) && 1 === preg_match('/class="[^"]*' . preg_quote($marker[1], '/') . '\b/', $addressed), 'a rule reading an attribute of the content should follow it: ' . $addressed . $stylesheet);

// A device whose inline style replaces the section's shows the colour too: the
// layer that painted it there is gone.
$devices = static fn (string $blocks): array => 1 === preg_match('/<!-- wp:group (\{.*?\}) -->\s*<section/', $blocks, $match)
    ? (array) json_decode((string) (json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE] ?? ''), true) : array();
$record = static fn (array $styles): string => ' ' . CaptureEvidence::DEVICE_INLINE . '="' . htmlspecialchars((string) json_encode($styles), ENT_QUOTES) . '"';
$replaced = $compile(array(), '', '', true, ' style="direction:ltr"' . $record(array('mobile' => '', 'tablet' => 'direction:rtl;')));
cll_assert($folded($replaced), 'a section with a style per device should still take the colour: ' . $replaced);
cll_assert(array('mobile' => 'background-color:rgb(232, 220, 200)', 'tablet' => 'direction:rtl;background-color:rgb(232, 220, 200)') === $devices($replaced), 'every device\'s style should state the colour: ' . $replaced);

// A solid border hides what is behind it, so the colour may go on under it.
$line = array('border-top' => '2px solid rgb(122, 122, 122)', 'border-right' => '2px solid rgb(122, 122, 122)', 'border-bottom' => '2px solid rgb(122, 122, 122)', 'border-left' => '2px solid rgb(122, 122, 122)');
$inside = array('l' => array('box' => array(2, 2, 996, 296)), 'f' => array('box' => array(2, 2, 996, 296)));
$bordered = $compile(array('s' => array('styles' => $line)) + $inside, '.band{border-width:2px;border-style:solid;border-color:rgba(122,122,122,1)}');
cll_assert($folded($bordered), 'a solid border around the layer should not keep it: ' . $bordered);
$glass = array_map(static fn (): string => '2px solid rgba(122, 122, 122, 0.5)', $line);

$cases = array(
    'the border is translucent' => $compile(array('s' => array('styles' => $glass)) + $inside, '.band{border:2px solid rgba(122,122,122,.5)}'),
    'the border is translucent between the captured widths' => $compile(array('s' => array('styles' => $line)) + $inside, '.band{border:2px solid #7a7a7a}@media (min-width:800px) and (max-width:900px){.band{border-color:rgba(122,122,122,.5)}}'),
    'the border is dashed' => $compile(array('s' => array('styles' => str_replace('solid', 'dashed', $line))) + $inside, '.band{border:2px dashed #7a7a7a}'),
    'a hover changes the border' => $compile(array('s' => array('styles' => $line)) + $inside, '.band{border:2px solid #7a7a7a}.band:hover{border-color:transparent}'),
    'the layer is under the border too' => $compile(array('s' => array('styles' => $line)), '.band{border:2px solid #7a7a7a}'),
    'the layer is smaller than the section' => $compile(array('l' => array('box' => array(0, 0, 1000, 200)), 'f' => array('box' => array(0, 0, 1000, 200)))),
    'the layer is smaller between the captured widths' => $compile(array(), '@media (min-width:800px) and (max-width:900px){.layer{width:50%}}'),
    'the section paints' => $compile(array('s' => array('styles' => array('background-color' => 'rgb(0, 0, 0)'))), '.band{background-color:#000}'),
    'the section has rounded corners' => $compile(array('s' => array('styles' => array('border-radius' => '12px'))), '.band{border-radius:12px}'),
    'content in flow is painted under the layer' => $compile(array('c' => array('styles' => array('position' => 'static'))), '.body{position:static}'),
    'content is stacked under the layer' => $compile(array('p' => array('styles' => array('position' => 'relative', 'z-index' => '-1'))), 'p{position:relative;z-index:-1}'),
    'the layer is translucent' => $compile(array('l' => array('styles' => array('opacity' => '0.5'))), '.layer{opacity:.5}'),
    'the layer is stacked' => $compile(array('l' => array('styles' => array('z-index' => '2'))), '.layer{z-index:2}'),
    'the colour changes with the width' => $compile(array(), '@media (max-width:900px){.band{--tint:#fff}}'),
    'a hover repaints the layer' => $compile(array(), '.fill:hover{background-color:red}'),
    'a link names the layer' => $compile(array(), '', '<a href="#bg-1">Background</a>'),
    'a rule reads the layer from beside it' => $compile(array(), '.layer + .body{padding-top:20px}'),
    'there is no evidence' => $compile(array(), '', '', false),
);
// A grid that fills the section takes the colour with the section's place.
$filling = $compile(array('c' => array('styles' => array('display' => 'grid'))), '.body{display:grid}');
cll_assert(1 === preg_match('/<section class="(?=[^"]*\bbody\b)(?=[^"]*\bband\b)[^"]*" style="[^"]*background-color/', $filling), 'a grid that fills it should become the painted section: ' . $filling);

// The section keeps its colour across the page when its content is capped wider than any capture.
$capped = $compile(array(), '.body{max-width:1600px}');
cll_assert(1 === preg_match('/<section class="(?![^"]*\bbody\b)[^"]*\bband\b[^"]*" style="[^"]*background-color/', $capped) && 1 === preg_match('/<div class="[^"]*\bbody\b/', $capped), 'a capped box should not take the section\'s colour: ' . $capped);

foreach ($cases as $case => $blocks) cll_assert($kept($blocks), $case . ': the layer should be kept: ' . $blocks);

echo "covering-layer-lowering: ok\n";
