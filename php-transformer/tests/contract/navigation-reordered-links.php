<?php
declare(strict_types=1);

/**
 * An owner reorders, adds and removes the links of a menu. Each link keeps the
 * look its author gave it, at every width and in every state, wherever it goes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    echo "navigation reordered links: skipped, no Chrome\n";
    return;
}

$link = 'nav a{color:#224466;text-decoration:none}';
$filled = '.cta{padding:10px 18px;background:#b00020;color:#fff}.cta:hover{background:#600010}@media(max-width:600px){.cta{padding:6px 9px}}';
$quiet = '.quiet{padding:4px 12px;border:1px solid #224466}@media(max-width:600px){.quiet{display:none}}';
$list = 'ul{display:flex;list-style:none;margin:0;padding:0}';
$anchor = static fn (string $label, string $class = ''): string => '<a' . ('' === $class ? '' : ' class="' . $class . '"') . ' href="/' . strtolower($label) . '">' . $label . '</a>';
$items = static fn (string ...$links): string => '<ul>' . implode('', array_map(static fn (string $item): string => '<li>' . $item . '</li>', $links)) . '</ul>';
// Source CSS and menu.
$cases = array(
    'links directly in the menu' => array('nav{display:flex;gap:12px}' . $link . $filled . $quiet, $anchor('Boats') . $anchor('Prices') . $anchor('Journal') . $anchor('Account', 'quiet') . $anchor('Book', 'cta')),
    'links in a list' => array($list . $link . $filled . $quiet, $items($anchor('Boats'), $anchor('Prices'), $anchor('Journal'), $anchor('Account', 'quiet'), $anchor('Book', 'cta'))),
    'every link classed, one apart' => array($list . '.item{padding:8px 12px;color:#224466}' . $filled, $items($anchor('Boats', 'item'), $anchor('Prices', 'item'), $anchor('Journal', 'item'), $anchor('Book', 'cta'))),
    'two filled links alike' => array($list . $link . $filled, $items($anchor('Boats'), $anchor('Account', 'cta'), $anchor('Prices'), $anchor('Book', 'cta'))),
    'the last link closes the row' => array($list . $filled . '.item{padding:8px 12px;margin-right:8px;color:#224466}li:last-child .item{margin-right:0}', $items($anchor('Book', 'cta'), $anchor('Boats', 'item'), $anchor('Prices', 'item'), $anchor('Journal', 'item'))),
    'a menu with a submenu' => array($list . $link . $filled . 'ul ul{display:none}li:hover ul{display:block}', $items($anchor('Boats'), $anchor('Prices') . $items($anchor('Hire'), $anchor('Moor')), $anchor('Journal'), $anchor('Book', 'cta'))),
);

// Core's rendered shape of the serialized menu, its top-level items edited.
$render = static function (string $class, string $menu, callable $edit): string {
    preg_match_all('/<!-- wp:navigation-submenu .*?<!-- \/wp:navigation-submenu -->|<!-- wp:navigation-link .*?\/-->/s', $menu, $blocks);
    $markup = preg_replace_callback('/<!-- (\/?)wp:navigation-(link|submenu) ?(\{.*?\})? ?\/?-->/', static function (array $block): string {
        if ('/' === $block[1]) return '</ul></li>';
        $attrs = json_decode($block[3], true);
        $anchor = $attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '';
        return '<li class="wp-block-navigation-item wp-block-navigation-' . $block[2] . ' ' . htmlspecialchars($attrs['className'] ?? '') . '"><a class="wp-block-navigation-item__content ' . htmlspecialchars($anchor) . '" href="#"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a>'
            . ('submenu' === $block[2] ? '<ul class="wp-block-navigation__submenu-container wp-block-navigation-submenu">' : '</li>');
    }, implode('', $edit($blocks[0])));
    return '<header><nav class="wp-block-navigation ' . $class . '"><ul class="wp-block-navigation__container wp-block-navigation ' . $class . '">' . $markup . '</ul></nav></header>';
};
$added = '<!-- wp:navigation-link {"label":"Added","url":"/added"} /-->';
$edits = array(
    'imported' => static fn (array $items): array => $items,
    'last link first' => static fn (array $items): array => array_merge(array_splice($items, -1), $items),
    'reversed' => 'array_reverse',
    'first link removed' => static fn (array $items): array => array_slice($items, 1),
    'link added in front' => static fn (array $items): array => array_merge(array($added), $items),
    'link added at the end' => static fn (array $items): array => array_merge($items, array($added)),
);
$pages = array();
$core = file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css');
foreach ($cases as $name => [$css, $nav]) {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Harbor</title><style>' . $css . '</style></head><body><header><nav>' . $nav . '</nav></header><main><h1>Days on the water</h1></main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    if (1 !== preg_match('/<!-- wp:navigation (\{.*?\}) \/-->/', implode('', array_column($plan['template_parts'], 'canonical_block_markup')), $host) || 1 !== count($plan['menus'])) throw new RuntimeException($name . ': the header holds one shared menu');
    $class = htmlspecialchars(json_decode($host[1], true)['className'] ?? '');
    $styles = implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && !str_contains($asset['target_path'], 'editor')), 'content'));
    foreach ($edits as $edit => $change) $pages[$name][$edit] = '<!doctype html><style>' . $core . str_replace(':hover', '.hovered', $styles) . '</style>' . $render($class, $plan['menus'][0]['block_markup'], $change);
}

$file = HeadlessChrome::tempDirectory() . '/navigation-reordered-links-' . bin2hex(random_bytes(6)) . '.html';
file_put_contents($file, '<!doctype html><meta charset="utf-8"><body><script>const documents=' . json_encode($pages, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';' . <<<'JS'
(async () => {
    const measured = {};
    for (const [name, edits] of Object.entries(documents)) for (const [edit, html] of Object.entries(edits)) for (const width of [390, 1200]) {
        const frame = document.createElement('iframe');
        frame.style.cssText = `width:${width}px;height:600px;border:0`;
        frame.srcdoc = html;
        await new Promise(done => { frame.onload = done; document.body.append(frame); });
        const looks = {};
        for (const link of frame.contentDocument.querySelectorAll('.wp-block-navigation__container>.wp-block-navigation-item>.wp-block-navigation-item__content')) {
            const look = () => [link, link.parentElement].map(box => { const style = getComputedStyle(box); return [style.display, style.backgroundColor, style.color, style.padding, style.borderTopWidth].join(' '); }).join(' in ');
            const resting = look();
            link.classList.add('hovered');
            looks[link.textContent] = [resting, look()];
        }
        ((measured[name] ??= {})[width] ??= {})[edit] = looks;
        frame.remove();
    }
    const output = document.createElement('pre');
    output.id = 'measured';
    output.textContent = JSON.stringify(measured);
    document.body.append(output);
})();
JS . '</script>');
try {
    $output = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measured');
} finally {
    unlink($file);
}
if (1 !== preg_match('/<pre id="measured">(.*?)<\/pre>/s', $output, $match)) throw new RuntimeException('Chrome measured no menu.');
$measured = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
$failures = array();
foreach ($measured as $name => $widths) foreach ($widths as $width => $states) {
    if (!str_contains($states['imported']['Book'][0], 'rgb(176, 0, 32)') || $states['imported']['Book'][0] === $states['imported']['Book'][1] || str_contains($states['imported']['Boats'][0], 'rgb(176, 0, 32)')) $failures[] = "{$name} at {$width}: only the filled link is filled, and hovers";
    foreach ($states as $edit => $looks) foreach ($looks as $label => $look) {
        $expected = 'Added' === $label ? null : $states['imported'][$label];
        if (null === $expected ? str_contains($look[0], 'rgb(176, 0, 32)') : $look !== $expected) $failures[] = "{$name} at {$width}, {$edit}: {$label} is " . json_encode($look) . ', imported as ' . json_encode($expected);
    }
}
$last = $measured['the last link closes the row'][1200]['link added at the end'];
if ($last['Added'] !== $last['Journal']) $failures[] = 'a link added after links of one design takes it: ' . json_encode($last['Added']);
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "navigation reordered links: ok\n";
