<?php
declare(strict_types=1);

/**
 * A list whose items each hold one styled paragraph is one core/list, with
 * the paragraph's styles on its items. The bullets were drawn in the list's
 * own colour and font, so the list states those on `::marker`. A bullet that
 * cannot be proven to look the same keeps the items as groups.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $css = '', array $list = array(), string $style = 'color:rgb(1, 2, 3);font-size:14px', string $devices = '{"mobile":"color:rgb(1, 2, 3);font-size:15px"}', string $tag = 'ul') : array {
    $inline = static fn (string $json): string => ' data-blocks-engine-capture-device-inline="' . htmlspecialchars($json, ENT_QUOTES) . '"';
    $text = ' class="text" style="font-size:14px"' . $inline('{"mobile":"font-size:15px"}');
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<' . $tag . ' class="points" style="' . $style . '"' . $inline($devices) . ' data-blocks-engine-node-id="l"><li data-blocks-engine-node-id="i1"><p' . $text . ' data-blocks-engine-node-id="p1">First</p></li>'
        . '<li data-blocks-engine-node-id="i2"><p' . $text . ' data-blocks-engine-node-id="p2">Second</p></li></' . $tag . '></main><footer><p>Foot</p></footer></body></html>';
    $list += array('color' => 'rgb(1, 2, 3)', 'font-family' => 'serif', 'font-size' => '14px', 'font-weight' => '400', 'font-style' => 'normal', 'line-height' => 'normal', 'letter-spacing' => 'normal', 'text-transform' => 'none', 'list-style-type' => 'ol' === $tag ? 'decimal' : 'disc', 'list-style-position' => 'outside');
    $paragraph = array('margin-top' => $list['margin-top'] ?? '0px', 'color' => 'rgb(9, 9, 9)', 'font-family' => 'georgia', 'line-height' => '19.6px') + $list;
    $item = array('styles' => array('display' => 'list-item', 'margin-left' => '7px') + $list);
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'main{font-family:serif}p{margin:0}.points li{margin-left:.5em}.points .text{font:400 20px/1.4em georgia;color:rgb(9,9,9)}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array('m' => array(), 'l' => array('styles' => $list), 'i1' => $item, 'i2' => $item, 'p1' => array('styles' => $paragraph), 'p2' => array('styles' => $paragraph))),
    )))->toArray();
    return array((string) $result['serialized_blocks'], (string) json_encode($result['assets'], JSON_UNESCAPED_SLASHES));
};
$isList = static fn (string $markup): bool => 2 === substr_count($markup, '<!-- wp:list-item ') && 1 === substr_count($markup, '<!-- wp:list ') && ! str_contains($markup, '"tagName":"li"');

$failures = array();
[$markup, $assets] = $compile();
if (! $isList($markup)) $failures[] = 'items holding one paragraph are not list items';
if (1 !== preg_match('/<ul class="[^"]*\b(be-inline-geometry-[0-9a-f]+)/', $markup, $carrier) || 1 !== preg_match('/\.' . ($carrier[1] ?? 'none') . '>li::marker\{color:rgb\(1,\s?2,\s?3\);font-family:serif[;}]/', $assets)) $failures[] = 'the bullets lost the colour and font of the list';

foreach (array(
    'a bullet colour that differs between devices' => array('', array(), 'color:rgb(1, 2, 3);font-size:14px', '{"mobile":"color:rgb(4, 5, 6);font-size:15px"}'),
    'a bullet colour only some widths have' => array('@media(min-width:600px) and (max-width:900px){.points{color:red!important}}'),
    'a bullet size the text does not have on phones' => array('', array(), 'color:rgb(1, 2, 3);font-size:14px', '{"mobile":"color:rgb(1, 2, 3);font-size:18px"}'),
    'a paragraph with margins of its own' => array('.points p{margin:revert}', array('margin-top' => '14px')),
    'a bullet inside its item' => array('.points{list-style-position:inside}', array('list-style-position' => 'inside')),
    'an item rule stronger than the paragraph'\''s' => array('.points.points li{line-height:inherit}'),
    'a bullet the author styles' => array('.points li::marker{color:green}'),
    'numbers spaced otherwise than the text' => array('.points{letter-spacing:2px}.points .text{letter-spacing:0}', array(), 'color:rgb(1, 2, 3);font-size:14px', '{"mobile":"color:rgb(1, 2, 3);font-size:15px"}', 'ol'),
) as $case => $arguments) {
    if ($isList($compile(...$arguments)[0])) $failures[] = $case . ' did not keep its groups';
}

if (array() !== $failures) {
    fwrite(STDERR, "list-item-paragraph-marker:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "list-item-paragraph-marker: ok\n";
