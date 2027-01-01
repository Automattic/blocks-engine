<?php
declare(strict_types=1);

/**
 * The footer every page shares holds a list whose items took over their
 * paragraph's styles. Pages and footer are projected apart and only the footer
 * knows those items, so the rule of the list items has to leave them out in
 * the joined stylesheet too: `line-height:inherit` took the paragraph's height.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $declaration, string $css = '', array $list = array(), string $style = 'color:rgb(1, 2, 3);font-size:14px', string $devices = '{"mobile":"color:rgb(1, 2, 3);font-size:15px"}', string $tag = 'ul') : array {
    $inline = static fn (string $json): string => ' data-blocks-engine-capture-device-inline="' . htmlspecialchars($json, ENT_QUOTES) . '"';
    $text = ' class="text" style="font-size:14px"' . $inline('{"mobile":"font-size:15px"}');
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>PAGENAME</p><ul><li>Plain</li></ul></main><footer data-blocks-engine-node-id="m">'
        . '<' . $tag . ' class="points" style="' . $style . '"' . $inline($devices) . ' data-blocks-engine-node-id="l"><li data-blocks-engine-node-id="i1"><p' . $text . ' data-blocks-engine-node-id="p1">First</p></li>'
        . '<li data-blocks-engine-node-id="i2"><p' . $text . ' data-blocks-engine-node-id="p2">Second</p></li></' . $tag . '></footer></body></html>';
    $list += array('color' => 'rgb(1, 2, 3)', 'font-family' => 'serif', 'font-size' => '14px', 'font-weight' => '400', 'font-style' => 'normal', 'line-height' => 'normal', 'letter-spacing' => 'normal', 'text-transform' => 'none', 'list-style-type' => 'ol' === $tag ? 'decimal' : 'disc', 'list-style-position' => 'outside');
    $paragraph = array('margin-top' => $list['margin-top'] ?? '0px', 'color' => 'rgb(9, 9, 9)', 'font-family' => 'georgia', 'line-height' => '19.6px') + $list;
    $item = array('styles' => array('display' => 'list-item', 'margin-left' => '7px') + $list);
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => 'main,footer{font-family:serif}p{margin:0}.points li{margin-left:.5em;' . $declaration . '}.text{font:400 20px/1.4em georgia;color:rgb(9,9,9)}' . $css));
    foreach (array('index.html', 'two.html', 'three.html') as $path) { $h = str_replace('PAGENAME', $path, $html); $files[] = array('path' => $path, 'kind' => 'html', 'content' => $h); $files[] = box_tree_fixture_sidecar($path, $h, array('m' => array(), 'l' => array('styles' => $list), 'i1' => $item, 'i2' => $item, 'p1' => array('styles' => $paragraph), 'p2' => array('styles' => $paragraph))); }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $footer = $css = '';
    foreach ($plan['writes'] as $write) {
        $data = (string) ($write['payload']['data'] ?? '');
        if (str_ends_with($write['target_path'], '.css')) $css .= $data;
        if ('parts/footer.html' === $write['target_path']) $footer = $data;
    }
    return array($footer, $css);
};
[$footer, $css] = $compile('line-height:inherit');
if (2 !== substr_count($footer, '<!-- wp:list-item ') || 1 !== preg_match('/blocks-engine-attribute-[\w-]+/', $footer, $marker)) throw new RuntimeException('The shared footer must hold a list with marked items: ' . $footer);
preg_match_all('/([^{}]*source-li-[^{}]*)\{[^{}]*line-height:\s*inherit[^{}]*\}/', $css, $rules);
if (array() === $rules[1]) throw new RuntimeException('The rule of the list items must stay for other items: ' . $css);
foreach ($rules[1] as $prelude) {
    if (!str_contains($prelude, ':not(.' . $marker[0])) throw new RuntimeException('Every copy of the rule must leave the marked items out: ' . $prelude);
}
echo "shared list item line height: passed\n";
