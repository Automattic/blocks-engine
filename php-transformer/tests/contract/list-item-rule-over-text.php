<?php
declare(strict_types=1);

/**
 * A list whose items each hold one paragraph is core/list also where a rule of
 * the items (`.list li{line-height:inherit}`) beats the class of the text. The
 * rule stands in every page's copy of the stylesheet and in the shared one,
 * alone or joined with others (`:is(.a,.b) li`), and only the part with the
 * list knows its items. So the item states the value itself: no copy can
 * change the text, in the editor either.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/** Three pages with the list in their shared footer, and a plain list in each page's own content. */
$compile = static function (string $rules, string $css = '', string $heights = '19.6px,21px', string $phoneStyle = 'font-size:15px'): array {
    $inline = static fn (string $json): string => ' data-blocks-engine-capture-device-inline="' . htmlspecialchars($json, ENT_QUOTES) . '"';
    $text = ' class="text" style="font-size:14px"' . $inline('{"mobile":"' . $phoneStyle . '"}');
    $item = static fn (int $index): string => '<li data-blocks-engine-node-id="i' . $index . '"><p' . $text . ' data-blocks-engine-node-id="p' . $index . '">Line ' . $index . '</p></li>';
    $list = array('color' => 'rgb(1, 2, 3)', 'font-family' => 'serif', 'font-size' => '14px', 'font-weight' => '400', 'font-style' => 'normal', 'line-height' => 'normal', 'letter-spacing' => 'normal', 'text-transform' => 'none', 'list-style-type' => 'disc', 'list-style-position' => 'outside');
    $phone = static fn (string $height): array => array('mobile' => array('styles' => array('font-size' => '15px') + ('' === $height ? array() : array('line-height' => $height))));
    [$desktop, $mobile] = explode(',', $heights);
    $li = array('styles' => array('display' => 'list-item') + $list, 'viewports' => $phone(''));
    $p = array('styles' => array('color' => 'rgb(9, 9, 9)', 'font-family' => 'georgia', 'line-height' => $desktop) + $list, 'viewports' => $phone($mobile));
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => ':root{--text:400 20px/1.4em georgia}main,footer{font-family:serif}p{margin:0}' . $rules . '.text{font:var(--text);color:rgb(9,9,9)}' . $css));
    foreach (array('index', 'two', 'three') as $page) {
        $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>About ' . $page . '</p><div class="points"><ul><li>Plain ' . $page . '</li></ul></div></main>'
            . '<footer data-blocks-engine-node-id="m"><ul class="points notes" style="color:rgb(1, 2, 3);font-size:14px"' . $inline('{"mobile":"color:rgb(1, 2, 3);font-size:15px"}') . ' data-blocks-engine-node-id="l">' . $item(1) . $item(2) . '</ul></footer></body></html>';
        $files[] = array('path' => $page . '.html', 'kind' => 'html', 'content' => $html);
        $files[] = box_tree_fixture_sidecar($page . '.html', $html, array('m' => array(), 'l' => array('styles' => $list, 'viewports' => $phone('')), 'i1' => $li, 'i2' => $li, 'p1' => $p, 'p2' => $p));
    }
    $footer = $sheets = '';
    foreach ((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan']['writes'] as $write) {
        $data = (string) ($write['payload']['data'] ?? '');
        if (str_ends_with($write['target_path'], '.css')) $sheets .= $data;
        if ('parts/footer.html' === $write['target_path']) $footer = $data;
    }
    return array($footer, $sheets);
};
$isList = static fn (string $footer): bool => 2 === substr_count($footer, '<!-- wp:list-item ') && ! str_contains($footer, '"tagName":"li"');

$failures = array();
foreach (array(
    'the same rule in a shared and in a page sheet' => '.points li{line-height:inherit}',
    'a rule joined with others' => '.points li,.notes li{line-height:inherit}',
) as $case => $rules) {
    [$footer, $sheets] = $compile($rules);
    if (1 !== preg_match('/line-height:\s*inherit/', $sheets)) $failures[] = $case . ': the rule is gone, so nothing is tested';
    if (! $isList($footer)) $failures[] = $case . ': the items are no list items';
    elseif (2 !== preg_match_all('/<li [^>]*style="[^"]*line-height:1\.4em/', $footer)) $failures[] = $case . ': the items leave the height of their lines to the stylesheets: ' . $footer;
    // A phone replaces the whole inline style of the page.
    elseif (2 !== preg_match_all('/<!-- wp:list-item [^>]*mobile[^>]*font-size:15px;line-height:1\.4em/', $footer)) $failures[] = $case . ': on a phone the items lose the height of their lines: ' . substr($footer, 0, 1400);
}
if (! str_contains($compile('.points li,.notes li{line-height:inherit}')[1], ':is(.')) $failures[] = 'the joined rule was not written in its compacted form, so nothing is tested';

foreach (array(
    'an important rule of the item' => array('.points li{line-height:inherit!important}'),
    'a height only some widths have' => array('.points li{line-height:inherit}', '@media(min-width:600px){.text{line-height:2}}'),
    'a height some token changes at a width' => array('.points li{line-height:inherit}', '@media(min-width:600px) and (max-width:900px){:root{--text:400 20px/2em georgia}}'),
    'a height that changes under the pointer' => array('.points li{line-height:inherit}', '.text:hover{line-height:2}'),
    'a height a phone states itself' => array('.points li{line-height:inherit}', '', '19.6px,30px', 'font-size:15px;line-height:30px'),
    'a height that is not the captured one' => array('.points li{line-height:inherit}', '', '19.6px,40px'),
) as $case => $arguments) {
    if ($isList($compile(...$arguments)[0])) $failures[] = $case . ' did not keep its groups';
}

if (array() !== $failures) {
    fwrite(STDERR, "list-item-rule-over-text:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "list-item-rule-over-text: ok\n";
