<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Core clears every item's background in the open overlay, and shrinks each
// item to its text in a menu that justifies its items. An item keeps the
// background its source gives it there, at each width, and one the source lays
// out as a full row fills the list (#9703). The closed row does not change.
const BACKGROUND = 'blocks-engine-navigation-row-background-';
const ROWS = 'blocks-engine-navigation-full-rows';
const CONTENT_ROW = 'blocks-engine-navigation-content-row';
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static function (string $css, string $direction = 'ltr', string $contact = '', string $current = ''): string {
    $item = static fn (string $label, string $attributes = '', string $submenu = ''): string => '<li' . ($current === $label ? ' class="active"' : $attributes) . '><a href="/' . strtolower($label) . '/"' . ($current === $label ? ' aria-current="page"' : '') . '>' . $label . '</a>' . $submenu . '</li>';
    return '<!doctype html><html dir="' . $direction . '"><head><title>Page ' . $current . '</title><style>ul{list-style:none;margin:0;padding:0}.sub{display:none}.menu a{display:block;padding:10px}@media(max-width:991px){.panel{position:fixed;top:80px;right:0;width:0;visibility:hidden;opacity:0;background:#292930}}@media(min-width:992px){.burger{display:none}.menu{display:flex}.sub{position:absolute;top:100%}.menu li:hover>.sub{display:block}}' . $css
        . '</style></head><body><header><a href="/">Brand</a><button class="burger" aria-controls="menu" aria-expanded="false" aria-label="Menu"><span></span></button><div class="panel"><nav id="menu" aria-label="Main"><ul class="menu">'
        . $item('Home') . $item('Services', '', '<ul class="sub">' . $item('Legal') . '</ul>') . $item('Contact', $contact)
        . '</ul></nav></div></header><main><p>Body ' . $current . '.</p></main></body></html>';
};
$compile = static fn (array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();

$dark = 'rgb(44, 44, 50)';
$clear = 'rgba(0, 0, 0, 0)';
$align = static fn (string $side): string => '@media(max-width:991px){.menu{text-align:' . $side . '}}';
// Source CSS, direction, attributes of "Contact", then in the open overlay:
// each top item's background at 390px and 700px ("Contact" last when it
// differs), the side its text sits on, and the labels of the items that fill
// the list (null: not a question the case asks).
$all = array('Home', 'Services', 'Contact');
$cases = array(
    'left-to-right rows aligned right' => array('.menu li{background-color:#2c2c32;border-radius:25px}' . $align('right'), 'ltr', '', array($dark, $dark), 'right', $all),
    'right-to-left rows aligned right' => array('.menu li{background-color:#2c2c32}' . $align('right'), 'rtl', '', array($dark, $dark), 'right', $all),
    'right-to-left rows aligned left' => array('.menu li{background-color:#2c2c32}' . $align('left'), 'rtl', '', array($dark, $dark), 'left', $all),
    'centred rows' => array('.menu li{background-color:#2c2c32}' . $align('center'), 'ltr', '', array($dark, $dark), 'center', $all),
    'right-to-left rows without an alignment' => array('.menu li{background-color:#2c2c32}', 'rtl', '', array($dark, $dark), 'right', $all),
    'a desktop row justified to its end' => array('@media(min-width:992px){.menu{justify-content:flex-end}}', 'ltr', '', array($clear, $clear), 'left', $all),
    'a flex column that stretches' => array('@media(max-width:991px){.menu{display:flex;flex-direction:column;text-align:right}}', 'ltr', '', array($clear, $clear), 'right', $all),
    'items sized to their content' => array('.menu li{background-color:#2c2c32}@media(max-width:991px){.menu{display:flex;flex-direction:column;align-items:flex-end}}', 'ltr', '', array($dark, $dark), 'right', array()),
    'one item sized to its content' => array('.menu .cta{width:fit-content;margin-left:auto}' . $align('right'), 'ltr', ' class="cta"', array($clear, $clear), 'right', array('Home', 'Services')),
    'shorthand' => array('.menu li{background:#2c2c32 none}', 'ltr', '', array($dark, $dark), null, null),
    'media values' => array('.menu li{background-color:#111}@media(max-width:991px){.menu li{background-color:#2c2c32}}@media(max-width:600px){.menu li{background:#0a0b0c}}', 'ltr', '', array('rgb(10, 11, 12)', $dark), null, null),
    'media value only' => array('@media(max-width:600px){.menu li{background-color:#2c2c32}}', 'ltr', '', array($dark, $clear), null, null),
    'custom property set per width' => array(':root{--row:#2c2c32}@media(max-width:600px){:root{--row:#0a0b0c}}.menu li{background-color:var(--row)}', 'ltr', '', array('rgb(10, 11, 12)', $dark), null, null),
    'inline over a media value' => array('@media(max-width:600px){.menu li{background-color:#111}}', 'ltr', ' style="background-color:#2c2c32"', array('rgb(17, 17, 17)', $clear, $dark), null, null),
    'background reset for a width' => array('.menu li{background-color:#2c2c32}@media(max-width:600px){.menu li{background:none}}', 'ltr', '', array($clear, $dark), null, null),
    'no background' => array('.menu li{border-radius:25px}', 'ltr', '', array($clear, $clear), null, null),
);

// Core's rendered shape of the serialized menu: the block's classes are on the
// landmark and on the list.
$render = static function (string $blocks): string {
    preg_match('/<!-- wp:navigation \{.*?<!-- \/wp:navigation -->/s', $blocks, $menu);
    return preg_replace_callback('/<!-- (\/?)wp:navigation(-link|-submenu)? (?:(\{.*?\}) )?(\/)?-->/', static function (array $match): string {
        $kind = $match[2] ?? '';
        if ('/' === $match[1]) return '-submenu' === $kind ? '</ul></li>' : '</ul></div></div></div></div></nav>';
        $attrs = json_decode($match[3], true);
        $class = htmlspecialchars($attrs['className'] ?? '');
        if ('' === $kind) {
            $class .= isset($attrs['layout']['justifyContent']) ? ' items-justified-' . $attrs['layout']['justifyContent'] : '';
            return '<nav class="wp-block-navigation ' . $class . '"><div class="wp-block-navigation__responsive-container"><div class="wp-block-navigation__responsive-close"><div class="wp-block-navigation__responsive-dialog"><div class="wp-block-navigation__responsive-container-content"><ul class="wp-block-navigation__container wp-block-navigation ' . $class . '">';
        }
        $link = '<li class="wp-block-navigation-item ' . ('-submenu' === $kind ? 'has-child wp-block-navigation-submenu ' : 'wp-block-navigation-link ') . $class . '"><a class="wp-block-navigation-item__content" href="#"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a>';
        return '-submenu' === $kind ? $link . '<ul class="wp-block-navigation__submenu-container">' : $link . '</li>';
    }, $menu[0]);
};

$documents = array();
$core = file_get_contents(getenv('CORE_NAVIGATION_CSS') ?: dirname(__DIR__) . '/fixtures/core-navigation-style.css');
foreach ($cases as $name => [$css, $direction, $contact, $backgrounds, , $filling]) {
    $result = $compile(array('index.html' => $page($css, $direction, $contact)));
    $blocks = $result['serialized_blocks'];
    $documents[$name] = array('direction' => $direction, 'blocks' => $blocks, 'css' => implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')));
}

if (!in_array('--inspect', $argv, true)) {
    foreach ($cases as $name => [, , , $backgrounds, , $filling]) {
        $blocks = $documents[$name]['blocks'];
        $assert((array($clear) !== array_values(array_unique($backgrounds))) === str_contains($blocks, BACKGROUND), $name . ': only items their source paints are marked');
        if (null !== $filling) $assert(substr_count($blocks, CONTENT_ROW) === (array() === $filling ? 0 : 3 - count($filling)), $name . ': only an item sized to its content beside full rows is an exception');
    }
}

// Routes that differ only in their current item share one header, whose items
// keep their resting background and width.
$css = '.menu li{background-color:#2c2c32}.menu li.active{background-color:#c00;width:fit-content}' . $align('right');
$plan = $compile(array(
    'index.html' => $page($css),
    'legal/index.html' => $page($css, 'ltr', '', 'Legal'),
    'contact/index.html' => $page($css, 'ltr', '', 'Contact'),
))['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
if (in_array('--inspect', $argv, true)) $assert = static fn (): bool => true;
$assert(1 === count($headers), 'Routes share one header');
$menus = json_encode(array($headers, $plan['menus']), JSON_UNESCAPED_SLASHES);
preg_match_all('/' . BACKGROUND . '[a-f0-9]{64}/', $menus, $markers);
$assert(1 === count(array_unique($markers[0])), 'Every route carries the same resting background');
$assert(!str_contains($menus, CONTENT_ROW), 'A current item is not an exception to the full rows');
$styles = implode("\n", array_column($plan['assets'], 'content'));
$assert(1 === preg_match('/is-menu-open [^{}]*' . BACKGROUND . '[a-f0-9]{64}\{background-color:(?:var\([\w-]+,)?#2c2c32\)?!important\}/', $styles), 'The shared stylesheet carries the resting background');
$assert(1 === preg_match('/' . ROWS . '[^{}]*is-menu-open[^{}]*\{align-self:stretch!important/', $styles), 'The shared stylesheet carries the full rows');

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $pages = array();
    foreach ($documents as $name => $document) {
        // Without the markers the page is what it was before: the control.
        foreach (array('' => $document['css'], 'control ' => str_replace(array(BACKGROUND, ROWS, 'blocks-engine-navigation-full-list'), 'unmatched-', $document['css'])) as $variant => $styles) {
            $pages[$variant . $name] = '<!doctype html><html dir="' . $document['direction'] . '"><style>body{margin:0}' . $core . $styles . '</style>' . $render($document['blocks']);
        }
    }
    $file = HeadlessChrome::tempDirectory() . '/navigation-overlay-item-boxes-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><meta charset="utf-8"><body><script>const documents=' . json_encode($pages, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';' . <<<'JS'
(async () => {
    const measured = {};
    for (const [name, html] of Object.entries(documents)) {
        measured[name] = {};
        for (const [state, width, open] of [['open390', 390, true], ['open700', 700, true], ['closed1440', 1440, false]]) {
            const frame = document.createElement('iframe');
            frame.style.cssText = `width:${width}px;height:600px;border:0`;
            frame.srcdoc = html;
            await new Promise(done => { frame.onload = done; document.body.append(frame); });
            const doc = frame.contentDocument;
            if (open) doc.querySelector('.wp-block-navigation__responsive-container').classList.add('is-menu-open');
            const box = element => { const { x, y, width, height } = element.getBoundingClientRect(); return [x, y, width, height].map(Math.round); };
            measured[name][state] = {
                list: box(doc.querySelector('.wp-block-navigation__container')),
                submenu: [box(doc.querySelector('.wp-block-navigation__submenu-container')), frame.contentWindow.getComputedStyle(doc.querySelector('.wp-block-navigation__submenu-container')).backgroundColor],
                items: Object.fromEntries([...doc.querySelectorAll('.wp-block-navigation-item')].map(item => [item.querySelector('.wp-block-navigation-item__label').textContent, {
                    background: frame.contentWindow.getComputedStyle(item).backgroundColor,
                    box: box(item),
                    label: box(item.querySelector('.wp-block-navigation-item__label')),
                }])),
            };
            frame.remove();
        }
    }
    const output = document.createElement('pre');
    output.id = 'measured';
    output.textContent = JSON.stringify(measured);
    document.body.append(output);
})();
JS . '</script>');
    try {
        $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measured');
    } finally {
        unlink($file);
    }
    preg_match('/<pre id="measured">(.*?)<\/pre>/s', $dom, $match);
    $measured = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
    if (in_array('--inspect', $argv, true)) {
        foreach ($measured as $name => $states) foreach ($states as $state => $value) echo $name, ' ', $state, ' ', json_encode($value), "\n";
        exit(0);
    }
    foreach ($cases as $name => [, , , $backgrounds, $side, $filling]) {
        $assert($measured['control ' . $name]['closed1440'] === $measured[$name]['closed1440'], $name . ': the closed row does not change');
        foreach (array('open390', 'open700') as $index => $state) {
            ['list' => [$listX, , $listWidth], 'items' => $items, 'submenu' => $submenu] = $measured[$name][$state];
            $assert($measured['control ' . $name][$state]['submenu'][1] === $submenu[1], $name . ' ' . $state . ': the submenu panel keeps its background');
            foreach ($all as $label) {
                $item = $items[$label];
                $expected = 'Contact' === $label ? $backgrounds[2] ?? $backgrounds[$index] : $backgrounds[$index];
                $assert($expected === $item['background'], "$name $state: $label is painted {$item['background']}");
                if (null === $filling) continue;
                $fills = $listX === $item['box'][0] && $listWidth === $item['box'][2];
                if (!in_array($label, $filling, true)) {
                    $assert($measured['control ' . $name][$state]['items'][$label]['box'] === $item['box'], "$name $state: $label keeps the size of its content");
                    continue;
                }
                $assert($fills, "$name $state: $label is {$item['box'][2]}px wide in a {$listWidth}px list");
                // The list fills the overlay too: a full row of a shrunken list is not full.
                $assert($listWidth === ('open390' === $state ? 390 : 700), "$name $state: the list is {$listWidth}px wide");
                $before = $item['label'][0] - $item['box'][0];
                $after = $item['box'][2] - $item['label'][2] - $before;
                $sits = abs($before - $after) <= 1 ? 'center' : ($before < $after ? 'left' : 'right');
                $assert($side === $sits, "$name $state: $label sits on the $sits");
            }
        }
    }
}
echo "ok\n";
