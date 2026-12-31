<?php
declare(strict_types=1);

/**
 * A dropdown that source script placed against its trigger opens there.
 *
 * The panel's inline position holds only for the layout it was captured in, so
 * the capture records the panel's offset from its trigger as well.
 *
 * captured-dropdown-trigger-anchor-browser.mjs runs the written fixture.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

$assert = static function (bool $value, string $message): void {
    if (!$value) {
        fwrite(STDERR, "FAIL $message\n");
        exit(1);
    }
};
$artifact = (require __DIR__ . '/../fixtures/source-placed-scoped-dropdown.php')(true);
$flag = CaptureEvidence::OBSERVED_PLACEMENT . '="true"';
$render = static function (string $anchor) use ($artifact, $flag, $assert): string {
    $artifact['files']['index.html'] = str_replace($flag, $flag . ' ' . CaptureEvidence::DIALOG_ANCHOR . '="' . htmlspecialchars($anchor, ENT_QUOTES) . '"', $artifact['files']['index.html'], $count);
    $assert($count > 0, 'the fixture has an observed panel');
    return render_core_dialogs((new ArtifactCompiler())->compile($artifact)->toArray()['serialized_blocks']);
};
$markup = $render('{"x":-205,"y":29}');
$assert(str_contains($markup, 'data-blocks-engine-dialog-anchor="-205 29"'), 'the native dropdown carries its offset from the trigger');
$assert(!str_contains($markup, CaptureEvidence::DIALOG_ANCHOR), 'the capture evidence itself is spent');
$assert(!str_contains($render('{"x":"1;color:red","y":29}'), 'data-blocks-engine-dialog-anchor'), 'an offset that is not two integers is ignored');

// The position its script measured belongs to one page. With an offset the
// same panel is identical on every page; without one the position is all there is.
$placed = static function (string $style, string $anchor = '{"x":0,"y":0}'): string {
    $artifact = (require __DIR__ . '/../fixtures/source-placed-scoped-dropdown.php')();
    $rest = '&quot;opened&quot;:{&quot;class&quot;:&quot;drawer&quot;,&quot;style&quot;:';
    $artifact['files']['index.html'] = str_replace(array($rest . 'null', '<nav id="drawer"'), array($rest . '&quot;' . $style . '&quot;', '<nav ' . CaptureEvidence::DIALOG_ANCHOR . '="' . htmlspecialchars($anchor, ENT_QUOTES) . '" id="drawer"'), $artifact['files']['index.html']);
    return (new ArtifactCompiler())->compile($artifact)->toArray()['serialized_blocks'];
};
$first = $placed('left: 24px; top: 250px; display: block');
$assert(str_contains($first, 'left: 0px; top: 0px; display: block'), 'an anchored panel does not keep its measured position');
$assert($first === $placed('left: 167.5px; top: 163px; display: block'), 'an anchored panel is the same on every page');
$assert(str_contains($placed('left: 24px; right: 24px; margin-left: 8px'), 'left: 24px; right: 24px; margin-left: 8px'), 'offsets that size the panel stay');
$assert(str_contains($placed('left: 24px; top: 250px', '{}'), 'left: 24px; top: 250px'), 'a panel without an offset keeps its position');

// One menu lists what did not fit in its row, which is more on a phone. It
// stays one list, and each of its two buttons shows the entries it showed.
$pages = array('Breads', 'Cakes', 'Pies', 'Soups', 'Stews');
$entries = static fn(int $hidden): string => '<div><ul>' . implode('', array_map(static fn(string $page, int $at): string => '<li' . ($at < $hidden ? ' aria-hidden="true" style="display: none;"' : ' aria-hidden="false"') . '>Our <a href="/' . strtolower($page) . '">' . $page . '</a></li>', $pages, array_keys($pages))) . '</ul></div>';
$more = static fn(int $hidden): string => 'role="button" tabindex="0" aria-haspopup="menu" aria-expanded="false" aria-controls="menu" ' . CaptureEvidence::DIALOG_TRIGGER . '="menu" ' . CaptureEvidence::DIALOG_PANEL_STATE . '="' . htmlspecialchars(json_encode(array('html' => $entries($hidden))), ENT_QUOTES) . '"';
$rest = htmlspecialchars('{"resting":{"class":"menu","style":"display: none;","hidden":false},"opened":{"class":"menu","style":"display: block"}}', ENT_QUOTES);
$only = static fn(string $device): string => 'class="data-blocks-engine-capture-' . $device . '-only"';
$artifact = (require __DIR__ . '/../fixtures/source-placed-scoped-dropdown.php')();
$artifact['files']['index.html'] = '<!doctype html><html><head><style>body{margin:0}.row{display:flex;height:40px;margin:0;padding:0;list-style:none}.row>li{width:90px}.menu{position:absolute;top:60px;left:0;width:200px}'
    . '@media(max-width:745px){.data-blocks-engine-capture-desktop-only{display:none!important}}@media(min-width:746px){.data-blocks-engine-capture-mobile-only{display:none!important}}</style></head><body><header><ul class="row"><li><a href="/breads">Breads</a></li>'
    . '<li ' . $more(1) . '><a href="/cakes" ' . $only('desktop') . '>Cakes</a><div ' . $only('mobile') . '>&#8942;</div></li><li ' . $only('desktop') . '><a href="/pies">Pies</a></li><li ' . $only('desktop') . ' ' . $more(3) . '><div>&#8942;</div></li></ul>'
    . '<div class="menu data-blocks-engine-capture-dropdown" id="menu" ' . CaptureEvidence::DIALOG_PANEL . '="menu" ' . CaptureEvidence::EXISTING_PANEL . '="' . $rest . '">' . $entries(3) . '</div></header><main><h1>Example</h1></main></body></html>';
unset($artifact['files']['interaction-states.json']);
$compiled = (new ArtifactCompiler())->compile($artifact)->toArray();
$menu = $compiled['serialized_blocks'];
foreach ($pages as $page) $assert(1 === preg_match_all('/<li[^>]*>Our <a href="\/' . strtolower($page) . '"/', strstr($menu, 'data-blocks-engine-triggers') ?: ''), "$page is one entry of the saved menu");

$definition = (new CapturedDialogBlockContract())->definition('custom/captured-dialog');
$card = static fn(int $index): string => '<article><button id="more-' . $index . '" type="button" aria-label="More" aria-expanded="false" aria-controls="panel-' . $index . '">+</button></article>';
$panel = static fn(int $index): string => '<div id="panel-' . $index . '" class="menu" style="top:' . (322 * $index) . 'px;right:24px" data-blocks-engine-presentation="dropdown"'
    . ' data-blocks-engine-placement="in-place" data-blocks-engine-dialog-anchor="-205 29" data-blocks-engine-triggers="more-' . $index . '"><button type="button">Share post</button></div>';
file_put_contents(sys_get_temp_dir() . '/captured-dropdown-trigger-anchor.json', json_encode(array(
    'html' => '<header></header><main>' . $card(1) . $card(2) . '<div style="position:relative">' . $panel(1) . $panel(2) . '</div></main>',
    'css' => 'body{margin:0}header{height:90px}article{position:relative;height:180px}article button{position:absolute;top:20px;right:40px;width:24px;height:24px;padding:0}'
        . '.menu{position:absolute;width:200px;height:52px}@media(max-width:600px){header{height:40px}article{height:300px}article:nth-of-type(2) button{right:auto;left:16px}}' . $definition['assets']['style.css'],
    'script' => $definition['view_js'],
    'perDevice' => render_core_dialogs($menu),
    'perDeviceCss' => implode("\n", array_map(static fn(array $file): string => str_ends_with((string) $file['path'], '.css') ? (string) ($file['content'] ?? '') : '', $compiled['assets'] ?? array())),
    // A list item that shows a menu icon here and holds a link only another device shows.
    'overflow' => '<ul><li id="more"><a href="#gone" style="display:none">Cakes</a><span>&#8942;</span></li></ul><div id="menu" class="menu" style="left:0;top:0;display:none" data-blocks-engine-presentation="dropdown"'
        . ' data-blocks-engine-placement="in-place" data-blocks-engine-dialog-anchor="-150 0" data-blocks-engine-triggers="more" data-blocks-engine-resting-state="'
        . htmlspecialchars('{"closed":{"class":"menu","style":"display:none"},"opened":{"class":"menu","style":"left:0;top:0;display:block"}}', ENT_QUOTES) . '"><a href="#soups">Soups</a></div>',
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

echo "Captured dropdown trigger anchor contract passed\n";
