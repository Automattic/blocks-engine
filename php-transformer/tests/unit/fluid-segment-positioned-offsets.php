<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A device-scoped capture keeps the varying offsets and heights of absolutely
// positioned tiles in learned fluid rules, keyed by a capture attribute inside
// the subject's :is(). Lowering drops that attribute, so each rule must follow
// its tile through the tile's attribute marker; a rule left live paints
// nothing and every tile collapses onto the container origin with no height.
$fluid = static fn (string $segment, string $declarations): string => ':where([data-blocks-engine-capture-device-document="desktop"]) '
    . ':is(#data-blocks-engine-capture-fluid-specificity, [data-blocks-engine-capture-fluid-segment="' . $segment . '"]) { ' . $declarations . ' }';
$tile = static fn (string $segment, string $style, string $label): string => '<div class="tile" data-blocks-engine-capture-fluid-segment="' . $segment . '" style="' . $style . '"><p>' . $label . '</p></div>';
$width = 'width:clamp(430px, round(down, -60px + 50vw, 1px), 900px)';
$html = '<!doctype html><html><head><style>'
    . '.board{position:relative;width:100%;height:1200px}.tile{position:absolute;overflow:hidden;margin:0}.tile p{margin:0}'
    . $fluid('desktop-1', 'height: calc(30vw + -40px) !important;')
    . $fluid('desktop-2', 'left: clamp(470px, round(down, calc(50vw - 20px), 1px), 940px) !important;')
    . '@media (min-width:980px) { ' . $fluid('desktop-2', 'height: calc(75vw + -90px) !important;') . ' }'
    . $fluid('desktop-3', 'top: 480px !important; height: 645px !important;')
    . '</style></head><body><div data-blocks-engine-capture-device-document="desktop"><main><div class="board">'
    . $tile('desktop-1', 'inset:0px auto auto 0px;' . $width, 'First tile')
    . $tile('desktop-2', 'top:0px;' . $width, 'Second tile')
    . $tile('desktop-3', 'left:0px;' . $width, 'Third tile')
    . '</div></main></div></body></html>';

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array()));
$markup = (string) ($result['serialized_blocks'] ?? '');

$fail = static function (string $message) use ($css): never {
    fwrite(STDERR, "fluid-segment-positioned-offsets: {$message}\n{$css}\n");
    exit(1);
};
if (str_contains($css, 'data-blocks-engine-capture-fluid-segment')) {
    $fail('a fluid rule still selects the capture attribute that lowering dropped');
}
$tiles = array();
preg_match_all('/<div class="wp-block-group tile ([^"]*)"[^>]*>(?:<!--[^>]*-->)*<p[^>]*>(First|Second|Third) tile</', $markup, $found, PREG_SET_ORDER);
foreach ($found as [, $classes, $label]) $tiles[$label] = preg_split('/\s+/', $classes) ?: array();
$expected = array(
    'First' => array('height: calc(30vw + -40px) !important'),
    'Second' => array('left: clamp(470px, round(down, calc(50vw - 20px), 1px), 940px) !important', 'height: calc(75vw + -90px) !important'),
    'Third' => array('top: 480px !important; height: 645px !important'),
);
foreach ($expected as $label => $declarations) {
    if (!isset($tiles[$label])) $fail("{$label} tile is missing from the emitted markup");
    foreach ($declarations as $declaration) {
        $owned = false;
        foreach (array_filter($tiles[$label], static fn (string $class): bool => str_starts_with($class, 'blocks-engine-attribute-')) as $marker) {
            if (preg_match('/:where\(\.' . preg_quote($marker, '/') . '\)[^{,]*\{\s*' . preg_quote($declaration, '/') . '/', $css)) $owned = true;
        }
        if (!$owned) $fail("{$label} tile does not own `{$declaration}` through its attribute marker");
    }
}
fwrite(STDOUT, "fluid-segment-positioned-offsets: passed\n");
