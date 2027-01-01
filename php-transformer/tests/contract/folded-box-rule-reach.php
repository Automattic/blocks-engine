<?php
declare(strict_types=1);

/**
 * A rule kept off a folded box is kept off it in every copy of its stylesheet.
 *
 * The same wrappers stand in the header, where something beside their child
 * keeps them, and alone in the footer and on one page, where they fold. Header,
 * footer and pages are projected apart and share one stylesheet: the header's
 * copy of a rule knows no folded box, and must not reach one (#11030). What a
 * delivered stylesheet does is asked of its selectors, however they are written.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

$css = 'div,p,h3{margin:0}'
    . '.column-o{position:relative;display:flex;flex-direction:column;background-color:#fff}.column-i{flex:1 1 auto;padding:20px}'
    . '.moved-o{position:relative;left:20px}.case .moved-i{position:static}'
    . '.full-o{width:300px}.case .full-i{width:100%}'
    . '.text-w .text-o{line-height:3}.text-i{line-height:1.5}'
    . '.level-o>*>:first-child{letter-spacing:6px}.level-b{letter-spacing:0}';
// By case: what is in the wrapper, and what no rule may give the folded box (or what is named inside it).
$cases = array(
    'column' => array('<div class="column-i"%2$s><p%3$s>One</p></div>', 'column-o', 'display', 'flex'),
    'moved' => array('<div class="moved-i"%2$s><p%3$s>Two</p></div>', 'moved-o', 'position', 'static'),
    'full' => array('<div class="full-i"%2$s><p%3$s>Three</p></div>', 'full-o', 'width', '100%'),
    'text' => array('<p class="text-i"%2$s>Four</p>', 'text-i', 'line-height', '3'),
    'level' => array('<h3 class="level-i"%2$s><span class="level-a"><b class="level-b">Five</b> words</span></h3>', 'level-b', 'letter-spacing', '6px'),
);
$place = static function (string $at, string $beside) use ($cases): string {
    $html = '';
    foreach ($cases as $case => [$inner]) {
        $id = static fn (string $part): string => '' === $beside ? ' data-blocks-engine-node-id="' . $at . '-' . $case . '-' . $part . '"' : '';
        $html .= '<div class="case ' . $case . '-w"' . $id('w') . '><div class="' . $case . '-o"' . $id('o') . '>' . sprintf($inner, '', $id('i'), $id('p')) . $beside . '</div></div>';
    }
    return $html;
};
$files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
foreach (array('index', 'two', 'three') as $page) {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p>' . $place('h', '<p>Beside</p>') . '</header><main><p>About ' . $page . '</p>'
        . ('two' === $page ? $place('m', '') : '') . '</main><footer>' . $place('f', '') . '</footer></body></html>';
    $nodes = array();
    foreach (array('m', 'f') as $at) {
        foreach (array_keys($cases) as $row => $case) {
            $full = array('box' => array(0, 100 + 100 * $row, 1440, 60), 'viewports' => array('mobile' => array('box' => array(0, 100 + 100 * $row, 390, 60))));
            $box = match ($case) {
                'moved' => array('box' => array(20, 200, 1440, 60), 'viewports' => array('mobile' => array('box' => array(20, 200, 390, 60)))),
                'full' => array('box' => array(0, 300, 300, 60)),
                default => $full,
            };
            $nodes["$at-$case-w"] = $full;
            $nodes["$at-$case-o"] = $box + array('styles' => match ($case) {
                'column' => array('display' => 'flex', 'flex-direction' => 'column', 'position' => 'relative', 'background-color' => 'rgb(255, 255, 255)'),
                'moved' => array('position' => 'relative', 'left' => '20px', 'right' => '-20px'),
                'text' => array('font-size' => '16px', 'line-height' => '48px'),
                default => array(),
            });
            $nodes["$at-$case-i"] = $box + array('styles' => match ($case) {
                'column' => array('padding-top' => '20px', 'padding-right' => '20px', 'padding-bottom' => '20px', 'padding-left' => '20px', 'flex-grow' => '1'),
                'text' => array('font-size' => '16px', 'line-height' => '24px'),
                default => array(),
            });
            $nodes["$at-$case-p"] = $box;
        }
    }
    $files[] = array('path' => $page . '.html', 'kind' => 'html', 'content' => $html);
    $files[] = box_tree_fixture_sidecar($page . '.html', $html, $nodes);
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$sheets = $markups = array();
foreach ($plan['writes'] as $write) {
    $data = (string) ($write['payload']['data'] ?? '');
    if (str_ends_with($write['target_path'], '.css')) $sheets[$write['target_path']] = $data;
    if ('parts/footer.html' === $write['target_path']) $markups['the footer'] = array($data, '');
}
foreach ($plan['pages'] as $page) {
    if ('two.html' === $page['source_path']) $markups['a page'] = array($page['canonical_block_markup'], (string) ($page['document_metadata']['root_attributes']['class'] ?? ''));
}

$failures = array();
foreach ($markups as $where => [$markup, $root]) {
    $document = new DOMDocument();
    @$document->loadHTML('<html class="' . $root . '"><body>' . preg_replace('/<!--.*?-->/s', '', $markup) . '</body></html>');
    $xpath = new DOMXPath($document);
    foreach ($cases as $case => [, $class, $property, $value]) {
        $named = static fn (string $name): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $name . ' ")';
        $boxes = $xpath->query('//*[' . $named($class) . ']');
        if (! $boxes instanceof DOMNodeList || 1 !== $boxes->length || 0 !== $xpath->query('//*[' . $named($case . '-o') . ']/*[' . $named($case . '-i') . ']')->length) {
            $failures[] = "$where: the $case wrapper did not fold, so nothing is tested: $markup";
            continue;
        }
        foreach ($sheets as $path => $sheet) {
            (new CssStylesheetTransformer())->visitStyleRules($sheet, static function (string $prelude, string $body) use ($boxes, $property, $value, $where, $case, $path, &$failures): void {
                if ($value !== (SourceDeclarations::parse($body)[$property] ?? null)) return;
                $matching = array_filter(CssStylesheetTransformer::splitSelectorList($prelude) ?? array(), static fn (string $arm): bool => CssSelectorMatcher::matches($boxes->item(0), CssSelectorMatcher::parse(trim($arm)))['matches']);
                if (array() !== $matching) $failures[] = "$where: $path gives the folded $case box $property:$value through " . implode(',', $matching);
            });
        }
    }
}
if (2 !== count($markups)) $failures[] = 'the footer or the page is missing';
// The rules still stand for the wrappers the header keeps.
foreach ($cases as [, , $property, $value]) {
    if (1 !== preg_match('/(?<![\w-])' . $property . ':\s*' . preg_quote($value, '/') . '/', implode('', $sheets))) $failures[] = "no stylesheet says $property:$value any more";
}

if (array() !== $failures) {
    fwrite(STDERR, "folded-box-rule-reach:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "folded-box-rule-reach: ok\n";
