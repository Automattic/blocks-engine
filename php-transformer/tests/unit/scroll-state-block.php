<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$config = json_encode(array(
    'thresholdPx' => 80,
    'addClasses' => array('sticky-animate', 'x-c-bg'),
    'removeClasses' => array(),
    'styleTargets' => array(array(
        'selector' => '#logo-1',
        'properties' => array('max-height' => array('rest' => '131px', 'scrolled' => '64px')),
    )),
), JSON_THROW_ON_ERROR);
$configAttr = htmlspecialchars($config, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$source = '<html><body><header id="header_stickynav67826" class="hdr" data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . $configAttr . '">'
    . '<img id="logo-1" style="max-height:131px" src="logo.png" alt="logo">'
    . '</header></body></html>';

$result = (new HtmlTransformer())->transform($source, array())->toArray();
$block = $result['blocks'][0] ?? array();
$markup = (string) ($result['serialized_blocks'] ?? '');
$blockName = (string) ($block['blockName'] ?? '');

$assert('core/group' === $blockName, 'a captured scroll wrapper is editable with core Group tools');
$assert('header_stickynav67826' === ($block['attrs']['anchor'] ?? null), 'the source id is preserved as the block anchor');
$assert('hdr' === ($block['attrs']['className'] ?? null), 'the source class list is preserved');
$assert('header' === ($block['attrs']['metadata']['blocksEngineScrollState']['tagName'] ?? null), 'a non-div source tag is remembered so save() restores the original element');
$decodedConfig = json_decode((string) ($block['attrs']['metadata']['blocksEngineScrollState']['config'] ?? ''), true);
$assert(is_array($decodedConfig) && array('sticky-animate', 'x-c-bg') === ($decodedConfig['addClasses'] ?? null) && 80 === ($decodedConfig['thresholdPx'] ?? null), 'the captured threshold and classes round-trip through the block attribute');

$assert(str_contains($markup, '<header id="header_stickynav67826" class="wp-block-group hdr">'), 'saved markup is the canonical core Group shape');
$assert(str_contains($markup, 'blocksEngineScrollState'), 'captured evidence persists in core metadata');
$assert(str_contains($markup, '<img'), 'the logo child block survives inside the wrapper');
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? null), 'scroll-state serialization is editor-valid');
$assert($blockName === ((new Runtime())->parseBlocks((new Runtime())->serializeBlocks(array($block)))[0]['blockName'] ?? null), 'the scroll-state block persists through parse and serialize');

$assert(array() === ($result['source_reports']['generated_blocks'] ?? array()), 'scroll behavior requires no generated block registration');
$view = \Automattic\BlocksEngine\PhpTransformer\WordPress\ScrollStateScript::viewScript();
$assert(str_contains($view, "data-blocks-engine-scroll-state=\"true\"") && str_contains($view, 'window.scrollY > threshold') && str_contains($view, 'requestAnimationFrame') && str_contains($view, 'window.scrollY <= threshold') && str_contains($view, 'classList.toggle') && str_contains($view, 'style.setProperty') && str_contains($view, "':scope'"), 'the runtime is generic: it reads scrollY against a captured threshold and replays captured class/style diffs, including :scope self-targets');

// A plain container without the marker is unaffected.
$plain = (new HtmlTransformer())->transform('<html><body><header id="ordinary" class="hdr"><img id="logo-2" src="logo.png" alt="logo"></header></body></html>', array())->toArray();
$assert('blocks-engine/scroll-state' !== ($plain['blocks'][0]['blockName'] ?? null), 'an unmarked header converts through the ordinary generic path');

// A scroll-state header is a converted block like any other: rules that
// target it by projection marker (here, releasing the backdrop-filter that
// would trap the native navigation overlay inside the header) must find it.
$header = '<style>.site-header{position:sticky;top:0;backdrop-filter:blur(14px)}.nav-wrap{display:flex;justify-content:space-between}.nav-toggle{display:none}'
    . '@media(max-width:800px){.nav-toggle{display:flex}.nav{position:absolute;top:80px;opacity:0;pointer-events:none}.nav.open{opacity:1;pointer-events:auto}}</style>'
    . '<header class="site-header" data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . $configAttr . '"><div class="nav-wrap"><a href="/">Brand</a>'
    . '<nav class="nav" id="menu"><a href="/a/">A</a><a href="/b/">B</a></nav><button class="nav-toggle" aria-controls="menu" aria-expanded="false">Menu</button></div></header>'
    . '<script>document.querySelector(".nav-toggle").onclick=()=>document.getElementById("menu").classList.toggle("open")</script>';
$headerResult = (new HtmlTransformer())->transform($header, array())->toArray();
$headerCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($headerResult['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
$assert(1 === preg_match('/\.(blocks-engine-semantic-[a-f0-9]+-\d+):has\(\.wp-block-navigation__responsive-container\.is-menu-open\)\{backdrop-filter:none/', $headerCss, $release), 'the open overlay releases the header backdrop-filter');
$headerBlock = $headerResult['blocks'][0] ?? array();
$assert('core/group' === ($headerBlock['blockName'] ?? ''), 'the header remains an editable core Group');
$assert(in_array($release[1], explode(' ', (string) ($headerBlock['attrs']['className'] ?? '')), true) && str_contains((string) ($headerResult['serialized_blocks'] ?? ''), $release[1]), 'the scroll-state header carries the marker its release rule targets');
$assert('pass' === ($headerResult['source_reports']['wp_block_validity']['status'] ?? null), 'the projected scroll-state header stays editor-valid');

// A device copy that also changes on scroll stays hidden where the source
// hides it: a desktop header must not join the phone header on a phone.
$copy = static fn (string $attribute): string => '<header id="bar" class="hdr" data-blocks-engine-capture-device-' . $attribute . '="mobile" data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . $configAttr . '"><p>Brand</p></header>';
$visibility = '<style data-blocks-engine-capture-device-visibility="">html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
foreach (array('hide' => array('mobile' => false), 'only' => array('tablet' => false, 'desktop' => false)) as $attribute => $viewports) {
    $native = (new HtmlTransformer())->transform('<html><body>' . $copy($attribute) . '</body></html>', array())->toArray();
    $assert($viewports === ($native['blocks'][0]['attrs']['metadata']['blockVisibility']['viewport'] ?? null), 'a scroll-state device-' . $attribute . ' copy keeps its core block visibility');
    $assert(isset($native['blocks'][0]['attrs']['metadata']['blocksEngineScrollState']), 'and its scroll behavior');

    $selected = (new HtmlTransformer())->transform('<html><head>' . $visibility . '</head><body>' . $copy($attribute) . '</body></html>', array())->toArray();
    $class = 'blocks-engine-device-' . $attribute . '-mobile';
    $assert(in_array($class, explode(' ', (string) ($selected['blocks'][0]['attrs']['className'] ?? '')), true), 'a scroll-state device-' . $attribute . ' copy selected by document keeps its device class');
    $assert(1 === preg_match('/<header id="bar" class="[^"]*\b' . $class . '\b/', (string) ($selected['serialized_blocks'] ?? '')), 'and saves it on the wrapper');
    $assert('pass' === ($selected['source_reports']['wp_block_validity']['status'] ?? null), 'a scroll-state device copy is editor-valid');
}

fwrite(STDOUT, "Scroll state companion tests passed\n");
