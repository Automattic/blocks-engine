<?php
declare(strict_types=1);

// A menu kept in its own source panel renders without core's overlay, where the
// engine makes the generated list `display:contents` and the navigation's flex
// row lays the items out. A source list that is a block stacks its links, so
// the generated list must be a block at exactly the widths where the source is.
// Pass a path to write the compiled cases for
// tests/unit/navigation-source-panel-list-display-browser.mjs.

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EditorRestingStateRuntime;

function add_filter(string $name, callable $callback, int $priority, int $accepted): void
{
    $GLOBALS['navigationCurrentFilter'] = $callback;
}

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

const LIST_MARKUP = '<ul class="links"><li><a href="#one">First</a></li><li><a href="#two">Second</a></li><li><a href="#three">Third</a></li></ul>';

$compile = static function (string $css, string $header, string $footer = '', array $extra = array()): array {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><header>' . $header . '</header>'
        . '<main><h1>Page</h1><p id="one">A</p><p id="two">B</p><p id="three">C</p></main>' . $footer . '</body></html>';
    $artifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html) + $extra));
    $result = $artifact->toArray();
    $currentFilter = null;
    if (str_contains((string) ($result['serialized_blocks'] ?? ''), 'blocksEngineCurrentFragmentEntry')) {
        $plan = $artifact->toWordPressSitePlanView()['wordpress_site_plan'];
        foreach ($plan['writes'] as $write) {
            if ($write['target_path'] !== $plan['theme']['bootstrap']) continue;
            $payload = $write['payload'];
            $php = 'base64' === $payload['encoding'] ? base64_decode($payload['data'], true) : $payload['data'];
            if (preg_match("/^add_filter\\( 'render_block_core\\/navigation-link', .*?^}, 10, 2 \\);/ms", $php, $filter)) {
                eval($filter[0]);
                $currentFilter = $GLOBALS['navigationCurrentFilter'];
            }
        }
    }
    preg_match_all('/<!-- wp:navigation (\{.*?\}) (?:\/)?-->/', (string) ($result['serialized_blocks'] ?? ''), $matches);

    return array(
        'navigations' => array_map(static fn (string $json): array => (array) json_decode($json, true), $matches[1]),
        'css' => implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') || str_ends_with((string) ($asset['path'] ?? ''), '.css') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array())),
        'frontendCss' => implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => str_ends_with($asset['path'] ?? '', '.css') && 'editor-static-state' !== ($asset['source'] ?? '')), 'content')),
        'markup' => (string) ($result['serialized_blocks'] ?? ''),
        'currentFilter' => $currentFilter,
        'source' => $html,
    );
};

// Use the generated front-end hook, including after the menu entity drops
// the route-current class. The static renderer supplies only Core's markup.
$render = static function (array $compiled) use ($assert): string {
    $markup = $compiled['markup'];
    $native = StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup);
    if (!str_contains($markup, 'blocksEngineCurrentFragmentEntry')) return $native;
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $markup, $items);
    $index = 0;
    $currentFilter = $compiled['currentFilter'];
    $assert(is_callable($currentFilter), 'the site plan emits the current-entry render hook');
    if (!is_callable($currentFilter)) return $native;
    return preg_replace_callback('/<li class="wp-block-navigation-item [^"]*">.*?<\/li>/s', static function (array $item) use (&$index, $items, $currentFilter): string {
        $attrs = json_decode($items[1][$index++] ?? '{}', true);
        if (!isset($attrs['metadata']['blocksEngineCurrentFragmentEntry'])) return $item[0];
        unset($attrs['className']);
        return $currentFilter($item[0], array('attrs' => $attrs));
    }, $native) ?? $native;
};

// A drawer a toggle opens on phones, which rests in the page's header.
$panel = static function (string $css, string $list = LIST_MARKUP) use ($compile): array {
    $content = '<nav class="menu" aria-label="Main">' . $list . '</nav>';
    $opened = array('style' => null, 'class' => 'drawer open');
    $state = htmlspecialchars(json_encode(array('html' => $content) + $opened, JSON_THROW_ON_ERROR), ENT_QUOTES);
    $snapshot = htmlspecialchars(json_encode(array('resting' => array('style' => null, 'class' => 'drawer', 'hidden' => false), 'opened' => $opened), JSON_THROW_ON_ERROR), ENT_QUOTES);
    $components = captured_components(array(array('status' => 'captured', 'trigger' => array('selector' => '#toggle', 'tag' => 'button', 'label' => 'Menu', 'dataBindings' => array()), 'dialog' => array('html' => $content, 'htmlBytes' => strlen($content), 'htmlTruncated' => false, 'presentation' => 'dropdown'))));

    return $compile(
        'body{margin:0}.links{list-style:none;margin:0;padding:0}.links a{display:block;padding:10px}@media(max-width:991px){.drawer{display:none}.drawer.open{display:block}}@media(min-width:992px){.toggle{display:none}}' . $css,
        '<button id="toggle" class="toggle" type="button" aria-haspopup="menu" aria-expanded="false" aria-controls="drawer" data-blocks-engine-capture-dialog-trigger="drawer" data-blocks-engine-capture-dialog-panel-state="' . $state . '">Menu</button>'
        . '<div id="drawer" class="drawer open" data-blocks-engine-capture-existing-panel="' . $snapshot . '" data-blocks-engine-capture-observed-placement="true" hidden="" data-blocks-engine-capture-dialog-panel="drawer">' . $content . '</div>',
        '',
        array(
            'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html')))),
            'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => $components)))),
        )
    );
};

/**
 * The display each source-flow rule gives the generated list, in order, keyed by its conditions.
 *
 * @return list<string>
 */
$listRules = static function (array $compiled): array {
    preg_match('/(?:^|\s)(blocks-engine-navigation-(?:source-flow|grid-list)-[a-f0-9]{12})(?:\s|$)/', (string) ($compiled['navigations'][0]['className'] ?? ''), $marker);
    if (array() === $marker) return array();
    preg_match_all('/(?:(@media[^{}]*)\{\s*)?([^{}]*\.' . $marker[1] . '[^{}]*>\s*\.wp-block-navigation__container)\s*\{\s*display:\s*([a-z]+)\s*!important/', $compiled['css'], $matches, PREG_SET_ORDER);

    return array_values(array_unique(array_map(static fn (array $match): string => str_replace(' ', '', $match[1]) . '|' . $match[3], $matches)));
};

$cases = array(
    'block list' => array('.links{text-align:right}', array('|block')),
    'block list, inline-block items on desktop' => array('.menu ul{text-align:right}.links li{margin-bottom:7px}@media(min-width:992px){.links>li{display:inline-block}}', array('|block')),
    'inherited alignment' => array('.menu{text-align:center}@media(min-width:992px){.menu{text-align:right}.links>li{display:inline-block}}', array('|block')),
    // Capture shape: a separate nav, an unclassed list and an explicitly
    // marked fragment link (the source script sets aria-current="true").
    'boxed grid navigation' => array(
        '.menu{background:#152846;color:#fff;margin:17px auto 0;padding:9px;border:2px solid;box-sizing:border-box;width:94%;position:relative;left:2px}.menu ul{list-style:none;margin:0;padding:3px;background:#314769;display:grid;grid-template-columns:repeat(3,1fr);gap:7px}.menu a{display:block;color:inherit;padding:4px}.menu a[aria-current]{background:#fff;color:#152846;font-weight:700}@media(max-width:600px){.menu{margin-top:11px;padding:5px}.menu ul{grid-template-columns:repeat(2,1fr)}}',
        array('|grid'),
        '<ul><li><a href="season.html#one" aria-current="true"><span>First</span></a></li><li><a href="season.html#two">Second</a></li><li><a href="season.html#three">Third</a></li></ul>'
    ),
    'boxed block list' => array('.links{max-width:300px;padding:12px;margin:8px;border:2px solid;background:rgba(0,0,0,.2);opacity:.8}', array('|block')),
    'block on phones, flex on desktop' => array('.links{display:block}@media(min-width:992px){.links{display:flex}}', array('|block', '@media(min-width:992px)|flex')),
    'flex on phones, block on desktop' => array('.links{display:flex}@media(min-width:992px){.links{display:block}}', array('|flex', '@media(min-width:992px)|block')),
    'grid on phones' => array('@media(max-width:991px){.links{display:grid}}', array('|block', '@media(max-width:991px)|grid')),
    'grid on desktop' => array('@media(min-width:992px){.links{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}}', array('|block', '@media(min-width:992px)|grid')),
    'spaced row on desktop' => array('.links li{border-bottom:1px solid}@media(min-width:992px){.links{display:flex;justify-content:flex-end;gap:20px}}', array('|block', '@media(min-width:992px)|flex')),
    'column on tablets' => array('@media(min-width:600px){.links{display:flex;flex-direction:column;align-items:flex-end}}@media(min-width:992px){.links{flex-direction:row;justify-content:center;align-items:center}}', array('|block', '@media(min-width:600px)|flex')),
    'stronger base display' => array('.menu .links{display:block}@media(min-width:992px){.links{display:flex}}', array('|block')),
    'grid loses to a stronger row' => array('.menu .links{display:flex}@media(min-width:992px){.links{display:grid}}', array()),
    'flex list' => array('.links{display:flex}', array()),
    'grid list' => array('.links{display:grid;grid-template-columns:repeat(2,1fr);gap:7px 11px}.links>li:first-child{grid-column:2;order:1}', array('|grid')),
    'row to grid to row' => array('.links{display:flex;gap:5px;justify-content:space-between}@media(min-width:600px) and (max-width:991px){.links{display:grid;grid-template-columns:repeat(2,1fr);column-gap:19px}.links>li:first-child{grid-column:2;order:1}}', array('|flex', '@media(min-width:600px)and(max-width:991px)|grid')),
    'inline-block list' => array('.links{display:inline-block}', array()),
);
$fixtures = array();
foreach ($cases as $case => $test) {
    [$css, $expected] = $test;
    $compiled = $panel($css, $test[2] ?? LIST_MARKUP);
    // Keep the core CSS in the fixture so the browser exercises the cascade.
    if (isset($argv[1]) && array() !== $expected) {
        // The layout CSS WordPress generates from the block's layout attribute.
        $layout = $compiled['navigations'][0]['layout'] ?? array();
        $justify = array('right' => 'flex-end', 'center' => 'center', 'space-between' => 'space-between')[$layout['justifyContent'] ?? ''] ?? 'flex-start';
        $layoutCss = 'default' === ($layout['type'] ?? 'flex') ? '' : ':root :where(nav.wp-block-navigation){display:flex;flex-wrap:' . ($layout['flexWrap'] ?? 'wrap') . ';'
            . ('vertical' === ($layout['orientation'] ?? '') ? 'flex-direction:column;align-items:' . $justify : 'align-items:center;justify-content:' . $justify) . '}';
        $fixtures[$case] = array(
            'source' => $compiled['source'],
            'native' => $render($compiled),
            'css' => file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css') . $layoutCss . "\n" . $compiled['css'],
        );
    }
    $assert(1 === count($compiled['navigations']) && 'never' === ($compiled['navigations'][0]['overlayMenu'] ?? null), $case . ': the menu keeps its source panel', $compiled['markup']);
    $actual = $listRules($compiled);
    $assert($expected === $actual, $case . ': the generated list follows the source display', json_encode($actual, JSON_UNESCAPED_SLASHES) . ' ' . json_encode($compiled['navigations']));
    $assert(array() !== $expected || ! preg_match('/navigation-(?:source-flow|grid-list)-/', $compiled['css'] . $compiled['markup']), $case . ': no layout repair reaches the list');
}

// The rule carries more classes than the engine's `display:contents!important` list rule.
$css = $panel('')['css'];
$assert(1 === preg_match('/\.wp-block-navigation\.blocks-engine-list-navigation\.blocks-engine-navigation-source-flow-[a-f0-9]{12}:not\(\.blocks-engine-native-responsive-navigation\)\s*>\s*\.wp-block-navigation__container/', $css), 'the block rule outranks the transparent list rule', $css);

// Navigations outside a source panel keep their layout.
$footer = $compile('.links{list-style:none}', '<p>Head</p>', '<footer><nav class="menu" aria-label="Footer">' . LIST_MARKUP . '</nav></footer>');
$assert('never' === ($footer['navigations'][0]['overlayMenu'] ?? null) && ! str_contains($footer['css'] . $footer['markup'], 'navigation-source-flow'), 'a footer list is unchanged', $footer['markup']);
$row = $compile('.links li{display:inline-block}', '<nav class="menu" aria-label="Main">' . LIST_MARKUP . '</nav>');
$assert('never' === ($row['navigations'][0]['overlayMenu'] ?? null) && ! str_contains($row['css'] . $row['markup'], 'navigation-source-flow'), 'an inline header row is unchanged', $row['markup']);
$overlay = $compile(
    '.toggle{display:none}@media(max-width:800px){.toggle{display:block}.menu{display:none}.menu.open{display:block}}',
    '<button class="toggle" type="button" aria-controls="menu" aria-expanded="false" aria-label="Menu">☰</button><nav id="menu" class="menu" aria-label="Main">' . LIST_MARKUP . '</nav>'
);
$assert('mobile' === ($overlay['navigations'][0]['overlayMenu'] ?? null) && ! str_contains($overlay['css'] . $overlay['markup'], 'navigation-source-flow'), 'a menu using core\'s overlay is unchanged', $overlay['markup']);

// A native mobile overlay adds another container chain; the list owns the
// layout in the open menu, and the same declarations reach the editor list.
$mobileCss = 'body{margin:0}.links{display:flex;gap:5px;list-style:none;padding:0;margin:0}.links a{display:block;padding:4px}'
    . '#menu{background:#152846;margin:16px 0 0;padding:8px;border:2px solid;box-sizing:border-box;position:relative;left:2px}'
    . '#menu ul{background:#ddd}#menu a[aria-current]{background:#fff;color:#152846;font-weight:700}'
    . '.toggle{display:none}@media(max-width:740px){.toggle{display:block}#menu{display:none;padding:4px}#menu.open{display:block}'
    . '.links{display:grid;grid-template-columns:1fr 1fr;gap:13px;justify-content:space-between}.links>li:first-child{grid-column:2;order:1}.links>li:nth-child(2){width:80%}}';
$mobileList = str_replace('href="#one"', 'href="season.html#one" aria-current="true"', LIST_MARKUP);
$mobile = $compile($mobileCss, '<button class="toggle" type="button" aria-controls="menu" aria-expanded="false">Menu</button><nav id="menu" aria-label="Main">' . $mobileList . '</nav>');
$assert(1 === substr_count($mobile['markup'], 'blocks-engine-current-navigation-item'), 'the fragment link keeps its captured current item');
$assert('mobile' === ($mobile['navigations'][0]['overlayMenu'] ?? null), 'the mobile grid uses the native responsive chain');
$assert(array('|flex', '@media(max-width:740px)|grid') === $listRules($mobile), 'the mobile grid keeps the source media condition');
$native = $render($mobile);
$assert(1 === substr_count($native, 'aria-current="page"'), 'the generated render filter restores only the captured fragment entry');
if (isset($argv[1])) {
    preg_match('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $mobile['markup'], $item);
    file_put_contents($argv[1], json_encode(array('panels' => $fixtures, 'mobile' => array(
        'source' => $mobile['source'], 'native' => $native,
        'coreCss' => file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css'),
        'frontendCss' => $mobile['frontendCss'], 'editorCss' => $mobile['css'],
        'editorRuntime' => EditorRestingStateRuntime::script(true),
        'editorItem' => json_decode($item[1] ?? '{}', true),
    )), JSON_THROW_ON_ERROR));
}
if ($failures > 0) exit(1);
echo "navigation-source-panel-list-display: ok\n";
