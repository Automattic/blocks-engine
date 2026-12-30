<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Core resets every link's padding in the open overlay. A link with a submenu
// keeps the padding its source gives it there, at each width; the closed row
// and the other links do not change (#9698).
const MARKER = 'blocks-engine-navigation-parent-link-padding-';
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static function (string $css, string $parentAttributes = '', string $current = ''): string {
    $item = static fn (string $label, string $attributes = '', string $submenu = ''): string => '<li' . ($current === $label ? ' class="active"' : '') . '><a href="/' . strtolower($label) . '/"' . $attributes . ($current === $label ? ' aria-current="page"' : '') . '>' . $label . '</a>' . $submenu . '</li>';
    return '<!doctype html><html><head><title>Page ' . $current . '</title><style>ul{list-style:none;margin:0;padding:0}.sub{display:none}@media(max-width:991px){.panel{position:fixed;top:80px;right:0;width:0;visibility:hidden;opacity:0;background:#292930}}@media(min-width:992px){.burger{display:none}.menu{display:flex}.sub{position:absolute;top:100%}.menu li:hover>.sub{display:block}}' . $css
        . '</style></head><body><header><a href="/">Brand</a><button class="burger" aria-controls="menu" aria-expanded="false" aria-label="Menu"><span></span></button><div class="panel"><nav id="menu" aria-label="Main"><ul class="menu">'
        . $item('Home') . $item('Services', $parentAttributes, '<ul class="sub">' . $item('Legal') . '</ul>') . $item('Contact')
        . '</ul></nav></div></header><main><p>Body ' . $current . '.</p></main></body></html>';
};
$compile = static fn (array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();

// Source CSS, attributes of the parent link, then the parent link's padding in
// the open overlay at 390px and 700px. Null: the source gives it none.
$cases = array(
    'shorthand' => array('.menu a{display:block;padding:10px}', '', array('10px', '10px')),
    'longhands and a later reset' => array('.menu a{display:block;padding:10px;padding-left:4px}.menu li>a{padding-top:0}', '', array('0px 10px 10px 4px', '0px 10px 10px 4px')),
    'logical longhands' => array('.menu a{display:block;padding-block:6px;padding-inline:8px 3px}', '', array('6px 3px 6px 8px', '6px 3px 6px 8px')),
    'media values' => array('.menu a{display:block;padding:10px}@media(max-width:600px){.menu a{padding:6px 4px}}@media(min-width:992px){.menu a{padding:20px}}', '', array('6px 4px', '10px')),
    'media value only' => array('.menu a{display:block}@media(max-width:600px){.menu a{padding:7px}}', '', array('7px', '0px')),
    'media value the source overrides' => array('@media(max-width:600px){.menu a{padding-left:9px}}.menu a{display:block;padding:10px}', '', array('10px', '10px')),
    'custom property set per width' => array(':root{--gap:12px}@media(max-width:600px){:root{--gap:5px}}.menu a{display:block;padding:var(--gap)}', '', array('5px', '12px')),
    'inline over a media value' => array('.menu a{display:block}@media(max-width:600px){.menu a{padding:7px}}', ' style="padding:3px"', array('3px', '3px')),
    'no padding' => array('.menu a{display:block;color:#333}', '', null),
    'reset only' => array('*{margin:0;padding:0}.menu a{display:block}', '', null),
    'parent reset' => array('.menu a{display:block;padding:10px}.menu .flat{padding:0}', ' class="flat"', null),
);

// Core's rendered shape of the serialized menu.
$render = static function (string $blocks): string {
    preg_match('/<!-- wp:navigation \{.*?<!-- \/wp:navigation -->/s', $blocks, $menu);
    return preg_replace_callback('/<!-- (\/?)wp:navigation(-link|-submenu)? (?:(\{.*?\}) )?(\/)?-->/', static function (array $match): string {
        $kind = $match[2] ?? '';
        if ('/' === $match[1]) return '-submenu' === $kind ? '</ul></li>' : '</ul></div></div></nav>';
        $attrs = json_decode($match[3], true);
        $class = htmlspecialchars($attrs['className'] ?? '');
        if ('' === $kind) return '<nav class="wp-block-navigation ' . $class . '"><div class="wp-block-navigation__responsive-container"><div class="wp-block-navigation__responsive-container-content"><ul class="wp-block-navigation__container">';
        $link = '<li class="wp-block-navigation-item ' . ('-submenu' === $kind ? 'has-child wp-block-navigation-submenu ' : 'wp-block-navigation-link ') . $class . '"><a class="wp-block-navigation-item__content" href="#"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a>';
        return '-submenu' === $kind ? $link . '<ul class="wp-block-navigation__submenu-container">' : $link . '</li>';
    }, $menu[0]);
};

$documents = array();
foreach ($cases as $name => [$css, $attributes, $expected]) {
    $result = $compile(array('index.html' => $page($css, $attributes)));
    $blocks = $result['serialized_blocks'];
    $assert(1 === preg_match('/<!-- wp:navigation-submenu (\{.*?\}) -->/', $blocks, $parent), $name . ': the parent link compiles to a submenu');
    $assert((null !== $expected) === str_contains($parent[1], MARKER), $name . ': only a parent link its source pads is marked');
    $assert(substr_count($blocks, MARKER) === (null === $expected ? 0 : 1), $name . ': other links are not marked');
    $assets = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $core = file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css');
    // Without the marker the page is what it was before: the control.
    foreach (array('' => $assets, 'control ' => str_replace(MARKER, 'unmatched-', $assets)) as $variant => $styles) {
        $documents[$variant . $name] = '<!doctype html><style>' . $core . $styles . '</style>' . $render($blocks);
    }
}

// Routes that differ only in their current item share one header, whose parent
// link keeps its resting padding.
$css = '.menu a{display:block;padding:10px}.menu .active>a{padding:14px;color:#c00}';
$plan = $compile(array(
    'index.html' => $page($css),
    'services/index.html' => $page($css, '', 'Services'),
    'contact/index.html' => $page($css, '', 'Contact'),
))['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Routes share one header');
$menus = json_encode($plan, JSON_UNESCAPED_SLASHES);
preg_match_all('/' . MARKER . '[a-f0-9]{64}/', $menus, $markers);
$assert(1 === count(array_unique($markers[0])), 'Every route carries the same resting padding');
$assert(1 === preg_match('/is-menu-open [^{}]*' . MARKER . '[a-f0-9]{64}>[^{}]*\{padding:10px\}/', implode("\n", array_column($plan['assets'], 'content'))), 'The shared stylesheet carries the resting padding');

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $file = HeadlessChrome::tempDirectory() . '/navigation-parent-link-padding-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><meta charset="utf-8"><body><script>const documents=' . json_encode($documents, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';' . <<<'JS'
(async () => {
    const measured = {};
    for (const [name, html] of Object.entries(documents)) {
        measured[name] = {};
        for (const [state, width, open] of [['open390', 390, true], ['open700', 700, true], ['closed1200', 1200, false]]) {
            const frame = document.createElement('iframe');
            frame.style.cssText = `width:${width}px;height:600px;border:0`;
            frame.srcdoc = html;
            await new Promise(done => { frame.onload = done; document.body.append(frame); });
            const doc = frame.contentDocument;
            if (open) doc.querySelector('.wp-block-navigation__responsive-container').classList.add('is-menu-open');
            measured[name][state] = Object.fromEntries([...doc.querySelectorAll('.wp-block-navigation-item__content')].map(link => [link.textContent, frame.contentWindow.getComputedStyle(link).padding]));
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
    if (in_array('--inspect', $argv, true)) echo json_encode($measured, JSON_PRETTY_PRINT), "\n";
    foreach ($cases as $name => [, , $expected]) {
        $actual = $measured[$name];
        $control = $measured['control ' . $name];
        foreach (array('open390', 'open700') as $index => $state) {
            $assert(($expected[$index] ?? '0px') === $actual[$state]['Services'], $name . ' ' . $state . ': parent link padding is ' . $actual[$state]['Services']);
            unset($actual[$state]['Services'], $control[$state]['Services']);
        }
        $assert($control === $actual, $name . ': the closed row and the other links keep their padding');
    }
}
echo "ok\n";
