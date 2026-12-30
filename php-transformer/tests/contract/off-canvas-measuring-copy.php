<?php
declare(strict_types=1);

/**
 * A menu script parks a copy of the menu row off the canvas to measure when
 * the row must collapse. The copy is `aria-hidden` and `inert`, but its labels
 * state `visibility: visible`, so only its captured position proves that no
 * one sees it. It repeats links the page keeps elsewhere, so it emits no
 * blocks. Every signal that it may be content, or may come back, keeps it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, "off-canvas-measuring-copy: {$message}\n");
        exit(1);
    }
};

$css = '.row{position:relative;height:30px}.probe{visibility:hidden;pointer-events:none;position:absolute;top:0;left:-9999px}.probe .label{visibility:visible}';
$page = static fn (string $copy, string $menu, string $htmlAttributes = ''): string => '<html lang="en"' . $htmlAttributes . '><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m">'
    . '<div class="row" data-blocks-engine-node-id="r">' . $copy . '<div class="menu" data-blocks-engine-node-id="menu">' . $menu . '</div></div><h1>Welcome</h1></main></body></html>';
$menu = '<p><a href="/works">Works</a></p><p><a href="/about">About us</a></p>';
$copy = '<div class="probe" aria-hidden="true" inert="" data-blocks-engine-node-id="p">'
    . '<div class="item" data-blocks-engine-node-id="i1"><a href="/works" data-blocks-engine-node-id="a1"><span class="label" data-blocks-engine-node-id="s1">Works</span></a></div>'
    . '<div class="item" data-blocks-engine-node-id="i2"><a href="/about" data-blocks-engine-node-id="a2"><span class="label" data-blocks-engine-node-id="s2">About us</span></a></div></div>';
$off = array(-9999, 0, 400, 30);
$nodes = array('m' => array(), 'r' => array('box' => array(0, 0, 1440, 30), 'styles' => array('position' => 'relative')), 'menu' => array());
foreach (array('p', 'i1', 'a1', 's1', 'i2', 'a2', 's2') as $id) $nodes[$id] = array('box' => $off);
$nodes['p']['styles'] = array('position' => 'absolute', 'left' => '-9999px', 'visibility' => 'hidden');

$compile = static function (string $html, string $css, ?array $nodes): string {
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    if (null !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$kept = static fn (string $markup): bool => 1 === preg_match('/class="[^"]*\bprobe\b/', $markup);

$markup = $compile($page($copy, $menu), $css, $nodes);
$assert(! $kept($markup) && 1 === substr_count($markup, '/works') && 1 === substr_count($markup, '/about'), 'a measuring copy left of the canvas emits no blocks and the menu keeps each link once: ' . $markup);
$assert(str_contains($markup, 'Welcome'), 'content after the copy stays');

$unrelated = '.probe::before{left:0}.menu .tip:before{display:block}.row:hover .menu{left:0}.menu a:hover{display:block}.menu.menu:where(.row:hover *){display:block}';
$assert(! $kept($compile($page($copy, $menu), $css . $unrelated, $nodes)), 'rules for generated boxes and other elements cannot open the copy');

// A frame's document put in its place repeats the site's rules under a class
// of the frame's box, so they reach nothing outside it.
$scope = 'data-blocks-engine-capture-content-frame-f';
$frame = static fn (string $content): string => '<div class="' . $scope . '" data-blocks-engine-node-id="f"><div class="data-blocks-engine-capture-frame-html"><div class="data-blocks-engine-capture-frame-body">' . $content . '</div></div></div>';
$scoped = $css . ':where(.' . $scope . ') .probe{position:static;left:0}';
$assert(! $kept($compile($page($copy, $menu . $frame('<p>Form</p>')), $scoped, $nodes + array('f' => array()))), 'rules of an inlined frame cannot open a copy outside it');

$onCanvas = $nodes;
$onCanvas['p']['viewports'] = array('mobile' => array('box' => array(-100, 0, 400, 30)));
$partly = $nodes;
$partly['s2']['box'] = array(-20, 0, 60, 30);
$inFlow = $nodes;
$inFlow['p']['styles']['position'] = 'relative';
$shadow = $nodes;
$shadow['s1']['styles'] = array('box-shadow' => 'rgb(0, 0, 0) 9999px 0px 0px 0px');
$unseen = $nodes;
unset($unseen['s2']);
foreach (array(
    'no captured evidence' => array($page($copy, $menu), $css, null),
    'an element without evidence' => array($page($copy, $menu), $css, $unseen),
    'a copy on the canvas at one viewport' => array($page($copy, $menu), $css, $onCanvas),
    'a descendant reaching the canvas' => array($page($copy, $menu), $css, $partly),
    'a box in flow' => array($page($copy, $menu), $css, $inFlow),
    'a shadow painted on the canvas' => array($page($copy, $menu), $css, $shadow),
    'a copy that is not inert' => array($page(str_replace(' inert=""', '', $copy), $menu), $css, $nodes),
    'a copy a neighbour is counted from' => array($page($copy, $menu), $css . '.probe + *{color:red}', $nodes),
    'a copy whose neighbour would become the only child' => array($page($copy, $menu), $css . '.row > :only-child{color:red}', $nodes),
    'a copy exposed to assistive technology' => array($page(str_replace(' aria-hidden="true"', '', $copy), $menu), $css, $nodes),
    'a link found nowhere else' => array($page(str_replace('/about', '/only-here', $copy), $menu), $css, $nodes),
    'text found nowhere else' => array($page(str_replace('About us', 'Contact', $copy), $menu), $css, $nodes),
    'a class that opens it' => array($page($copy, $menu), $css . '.probe.open{left:0}', $nodes),
    'an ancestor state that opens it' => array($page($copy, $menu), $css . '.row.open .probe{left:0}', $nodes),
    'a hover that opens it' => array($page($copy, $menu), $css . '.row:hover .probe{left:0}', $nodes),
    'a class that opens it while hovered' => array($page($copy, $menu), $css . '.probe.open:hover{left:0}', $nodes),
    'a state of any child of the row' => array($page($copy, $menu), $css . '.row:hover > div{left:0}', $nodes),
    'a breakpoint that opens it' => array($page($copy, $menu), $css . '@media(max-width:600px){.probe{left:0}}', $nodes),
    'an ancestor state that opens it, set elsewhere now' => array($page($copy, $menu . $frame('<p>Form</p>') . '<div class="open">Open</div>'), $css . '.open .probe{left:0}', $nodes + array('f' => array())),
    'a frame rule for a copy inside the frame' => array(str_replace(array('<main', '</main>'), array('<div class="' . $scope . '"><div class="data-blocks-engine-capture-frame-html"><main', '</main></div></div>'), $page($copy, $menu)), $css . ':where(.' . $scope . ') .probe.open{left:0}', $nodes),
    'a right-to-left document' => array($page($copy, $menu, ' dir="rtl"'), $css, $nodes),
    'a control inside' => array($page(str_replace('</div></div>', '</div><input type="text" name="q" data-blocks-engine-node-id="s2b"></div>', $copy), $menu), $css, $nodes + array('s2b' => array('box' => $off))),
    'an id another element refers to' => array($page(str_replace('class="probe"', 'class="probe" id="panel"', $copy), $menu . '<button aria-controls="panel">Menu</button>'), $css, $nodes),
) as $case => $input) $assert($kept($compile(...$input)), $case . ' keeps the copy');

// Two copies do not vouch for each other's links.
$assert($kept($compile($page($copy . str_replace(array('"p"', '"i1"', '"a1"', '"s1"', '"i2"', '"a2"', '"s2"'), array('"q"', '"j1"', '"b1"', '"t1"', '"j2"', '"b2"', '"t2"'), $copy), '<p>Menu</p>'), $css, $nodes + array('q' => $nodes['p'], 'j1' => $nodes['i1'], 'b1' => $nodes['a1'], 't1' => $nodes['s1'], 'j2' => $nodes['i2'], 'b2' => $nodes['a2'], 't2' => $nodes['s2']))), 'copies without a visible original stay');

fwrite(STDOUT, "off-canvas-measuring-copy: OK\n");
