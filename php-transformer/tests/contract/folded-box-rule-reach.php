<?php
declare(strict_types=1);

/**
 * A rule kept off a folded box is kept off it in every copy of its stylesheet.
 *
 * The same wrappers stand in the header, where something beside their child
 * keeps them, and alone in the footer and on one page, where they fold. Header,
 * footer and pages are projected apart and share one stylesheet: the header's
 * copy of a rule knows no folded box, and must not reach one (#11030). Nor must
 * a rule that moved with a fold reach a box that has the classes of both boxes
 * without one. What a delivered stylesheet does is asked of its selectors,
 * however they are written.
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
    . '.level-o>*>:first-child{letter-spacing:6px}.level-b{letter-spacing:0}'
    . '.pair-o>.pair-i{text-indent:7px}.pair-i{width:100%}';
// By case: what is in the wrapper, and what no rule may give the folded box (or what is named inside it).
$cases = array(
    'column' => array('<div class="column-i"%2$s><p%3$s>One</p></div>', 'column-o', 'display', 'flex'),
    'moved' => array('<div class="moved-i"%2$s><p%3$s>Two</p></div>', 'moved-o', 'position', 'static'),
    'full' => array('<div class="full-i"%2$s><p%3$s>Three</p></div>', 'full-o', 'width', '100%'),
    'text' => array('<p class="text-i"%2$s>Four</p>', 'text-i', 'line-height', '3'),
    'level' => array('<h3 class="level-i"%2$s><span class="level-a"><b class="level-b">Five</b> words</span></h3>', 'level-b', 'letter-spacing', '6px'),
);
$pair = '<div class="pair-o pair-i">%s<p>Six</p><p>Seven</p></div>';
$place = static function (string $at, string $beside) use ($cases): string {
    $html = '';
    foreach ($cases as $case => [$inner]) {
        $id = static fn (string $part): string => '' === $beside ? ' data-blocks-engine-node-id="' . $at . '-' . $case . '-' . $part . '"' : '';
        $html .= '<div class="case ' . $case . '-w"' . $id('w') . '><div class="' . $case . '-o"' . $id('o') . '>' . sprintf($inner, '', $id('i'), $id('p')) . $beside . '</div></div>';
    }
    $id = static fn (string $part): string => '' === $beside ? ' data-blocks-engine-node-id="' . $at . '-pair-' . $part . '"' : '';
    return $html . ('' === $beside ? '<div class="case"' . $id('w') . '><div class="pair-o"' . $id('o') . '><div class="pair-i"' . $id('i') . '><p' . $id('p') . '>Alone</p><p' . $id('q') . '>Too</p></div></div></div>' : '');
};
$files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
foreach (array('index', 'two', 'three') as $page) {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p>' . $place('h', '<p>Beside</p>') . sprintf($pair, '<p>By nature</p>') . '</header><main><p>About ' . $page . '</p>'
        . ('two' === $page ? $place('m', '') : sprintf($pair, '')) . '</main><footer>' . $place('f', '') . '</footer></body></html>';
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
    foreach (array('m' => 1, 'f' => 1) as $at => $_) foreach (array('w', 'o', 'i', 'p', 'q') as $part) {
        $nodes["$at-pair-$part"] = array('box' => array(0, 800, 1440, 60), 'viewports' => array('mobile' => array('box' => array(0, 800, 390, 60))), 'styles' => in_array($part, array('w', 'o'), true) ? array('text-indent' => '0px') : array('text-indent' => '7px'));
    }
    $files[] = array('path' => $page . '.html', 'kind' => 'html', 'content' => $html);
    $files[] = box_tree_fixture_sidecar($page . '.html', $html, $nodes);
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$sheets = $markups = $pairs = array();
foreach ($plan['writes'] as $write) {
    $data = (string) ($write['payload']['data'] ?? '');
    if (str_ends_with($write['target_path'], '.css')) $sheets[$write['target_path']] = $data;
    if ('parts/footer.html' === $write['target_path']) $markups['the footer'] = array($data, '');
    if ('parts/header.html' === $write['target_path']) $pairs['the header'] = array($data, '');
}
foreach ($plan['pages'] as $page) {
    if ('three.html' === $page['source_path']) $pairs['another page'] = array($page['canonical_block_markup'], (string) ($page['document_metadata']['root_attributes']['class'] ?? ''));
    if ('two.html' === $page['source_path']) $markups['a page'] = array($page['canonical_block_markup'], (string) ($page['document_metadata']['root_attributes']['class'] ?? ''));
}

/** The boxes of a markup with a class, and what of a property and value the stylesheets give the first. */
$boxes = static function (string $markup, string $root, string $class): DOMNodeList {
    $document = new DOMDocument();
    @$document->loadHTML('<html class="' . $root . '"><body>' . preg_replace('/<!--.*?-->/s', '', $markup) . '</body></html>');
    return (new DOMXPath($document))->query('//*[contains(concat(" ",normalize-space(@class)," ")," ' . $class . ' ")]');
};
$given = static function (DOMElement $box, string $property, string $value) use ($sheets): array {
    $given = array();
    foreach ($sheets as $path => $sheet) {
        (new CssStylesheetTransformer())->visitStyleRules($sheet, static function (string $prelude, string $body) use ($box, $property, $value, $path, &$given): void {
            if ($value !== (SourceDeclarations::parse($body)[$property] ?? null)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) if (CssSelectorMatcher::matches($box, CssSelectorMatcher::parse(trim($arm)))['matches']) $given[] = $path . ': ' . trim($arm);
        });
    }
    return $given;
};
$failures = array();
foreach ($markups as $where => [$markup, $root]) {
    foreach ($cases as $case => [, $class, $property, $value]) {
        $folded = $boxes($markup, $root, $class);
        if (1 !== $folded->length || (1 === $boxes($markup, $root, $case . '-o')->length && $boxes($markup, $root, $case . '-o')->item(0)->firstElementChild?->getAttribute('class') === $case . '-i')) {
            $failures[] = "$where: the $case wrapper did not fold, so nothing is tested: $markup";
            continue;
        }
        foreach ($given($folded->item(0), $property, $value) as $rule) $failures[] = "$where: the folded $case box takes $property:$value from $rule";
    }
    $folded = $boxes($markup, $root, 'pair-o');
    if (1 !== $folded->length || ! str_contains($folded->item(0)->getAttribute('class'), 'pair-i')) $failures[] = "$where: the pair did not fold, so nothing is tested: $markup";
    elseif (array() === $given($folded->item(0), 'text-indent', '7px')) $failures[] = "$where: the folded pair lost the rule that moved with it";
}
foreach ($pairs as $where => [$markup, $root]) {
    $natural = $boxes($markup, $root, 'pair-o');
    if (1 !== $natural->length || ! str_contains($natural->item(0)->getAttribute('class'), 'pair-i')) $failures[] = "$where: no box has both classes, so nothing is tested: $markup";
    else foreach ($given($natural->item(0), 'text-indent', '7px') as $rule) $failures[] = "$where: a box that only has the classes of two others takes their rule: $rule";
}
if (2 !== count($pairs)) $failures[] = 'the header or the other page is missing';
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
