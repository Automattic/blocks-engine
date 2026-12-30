<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// An icon-font glyph that is an absolutely positioned child of a flex or grid
// container, with no offsets, sits where the container's alignment puts it.
// The paragraph that carries its RichText must not become an item of its own:
// a zero-width item takes the alignment, and the glyph starts at its edge.
$base = '@font-face{font-family:ContractIcons;src:url(icons.woff2)}'
    . '.glyph{font:normal normal normal 14px/1 ContractIcons;display:inline-block}'
    . '.glyph-open:before{content:"\\f0c9"}.glyph-close:before{content:"\\f00d"}'
    . '.host{position:relative;width:200px;height:48px}.host .glyph{font-size:24px;width:20px}';
$two = '<div class="host"><i class="glyph glyph-open"></i><i class="glyph glyph-close"></i></div>';
$one = '<div class="host"><i class="glyph glyph-open"></i></div>';
$beside = '<div class="host"><i class="glyph glyph-open"></i><p>Alpha</p><p>Beta</p></div>';
$cases = array(
    // name => css, host markup, glyphs whose carrier is out of flow
    'flex-centre'      => array('.host{display:flex;justify-content:center;padding-top:12px}.host .glyph{position:absolute;display:flex}.host .glyph-close{opacity:0}', $two, 2),
    'flex-end'         => array('.host{display:flex;justify-content:flex-end;align-items:center}.host .glyph{position:absolute}', $two, 2),
    'grid-end'         => array('.host{display:grid;justify-items:end;align-items:center}.host .glyph{position:absolute}', $two, 2),
    'grid-single'      => array('.host{display:grid;justify-items:end;align-items:center}.host .glyph{position:absolute}', $one, 1),
    'child-combinator' => array('.host{display:flex;justify-content:center}.host>.glyph{position:absolute}', $two, 2),
    'beside-items'     => array('.host{display:flex;justify-content:space-between;gap:20px}.host .glyph{position:absolute}', $beside, 1),
    'offset'           => array('.host{display:flex;justify-content:center}.host .glyph{position:absolute;left:4px;top:6px}', $two, 2),
    'narrow-only'      => array('.host{display:flex;justify-content:center}@media(max-width:600px){.host .glyph{position:absolute}}', $two, 2),
    'in-flow'          => array('.host{display:flex;justify-content:center}', $two, 0),
    'block-parent'     => array('.host .glyph{position:absolute}', $two, 0),
);

$fixtures = array();
$failures = array();
foreach ( $cases as $name => list($css, $body, $expected) ) {
    $source = '<!doctype html><html><head><style>' . $base . $css . '</style></head><body><main><p>Before</p>' . $body . '<p>After</p></main></body></html>';
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $markup = (string) $result['serialized_blocks'];
    $emitted = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && ! str_contains((string) ($asset['path'] ?? ''), 'editor-'))));
    $editor = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'frontend' !== ($asset['stylesheet_target'] ?? ''))));
    $fixtures[ $name ] = array('source' => $source, 'markup' => $markup, 'css' => $emitted, 'editorCss' => $editor);
    $carriers = preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-out-of-flow-item\b[^"]*"[^>]*><mark class="glyph /', $markup);
    if ( $expected !== $carriers ) $failures[] = "$name: expected $expected out-of-flow carriers, got $carriers: $markup";
    $rule = str_contains($emitted, ':where(p.blocks-engine-synthetic-out-of-flow-item){display:contents}');
    if ( ( 0 < $expected ) !== $rule ) $failures[] = "$name: the boxless rule ships only with such a carrier";
    // Re-importing the saved markup keeps the marker.
    $again = (string) (new HtmlTransformer())->transform('<style>' . $base . $css . '</style>' . preg_replace('/<!--.*?-->/s', '', $markup))->toArray()['serialized_blocks'];
    if ( $expected !== preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-out-of-flow-item\b/', $again) ) {
        $failures[] = "$name: the marker survives a second transform";
    }
}
if ( in_array('--browser-fixtures', $argv, true) ) {
    echo json_encode($fixtures, JSON_THROW_ON_ERROR);
    exit(0);
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Out-of-flow glyph static position contract passed.\n";
