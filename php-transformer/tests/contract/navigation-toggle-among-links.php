<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A worded toggle that sits among the links of its menu, whose collapsed bar
// hides links one by one rather than the whole menu.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static fn (string $css, string $toggle): string => '<!doctype html><html><head><title>Harbor</title><style>*{box-sizing:border-box}body{margin:0;font-family:sans-serif}'
    . '.bar{display:flex;align-items:center;justify-content:space-between;gap:22px;min-height:68px;padding:0 18px}.links{display:flex;align-items:center;gap:18px}.links a{color:#123;text-decoration:none}.links .cta{display:inline-flex;padding:10px 14px;background:#123;color:#fff}'
    . $css . '</style></head><body><header class="bar"><a class="brand" href="/">Harbor</a><nav class="links" aria-label="Main"><a class="item" href="/boats">Boats for hire</a><a class="item" href="/prices">Prices</a><a class="item" href="/journal">Journal</a><a class="item" href="/crew">The crew</a><a class="account" href="/account">Log in</a><a class="cta" href="/book">Book a trip</a>'
    . $toggle . '</nav></header><main><h1>Days on the water</h1></main><script>document.querySelector(".toggle").addEventListener("click",function(){document.querySelector(".links").classList.toggle("open")})</script></body></html>';
$collapse = static fn (string $hidden): string => '.toggle{display:none;padding:8px 12px;border:1px solid #ccc;font:700 14.4px/23px sans-serif}@media(max-width:720px){' . $hidden . '{display:none}.toggle{display:inline-flex}.links.open{position:absolute;top:65px;left:0;right:0;display:grid;background:#fff}.links.open a{display:block}}';
$toggle = '<button class="toggle" type="button" aria-expanded="false" aria-label="Open menu">Menu</button>';
$all = array('Boats for hire', 'Prices', 'Journal', 'The crew', 'Log in', 'Book a trip');
// Source CSS, toggle, overlay mode, links in the collapsed bar.
$cases = array(
    'a call to action stays in the bar' => array($collapse('.item,.account'), $toggle, 'mobile', array('Book a trip')),
    'every link is hidden' => array($collapse('.item,.account,.links .cta'), $toggle, 'mobile', array()),
    'a button shown at every width is not a menu toggle' => array('', $toggle, 'never', $all),
);

// Core's rendered shape of the serialized menu.
$render = static fn (string $menu): string => preg_replace_callback('/<!-- (\/?)wp:navigation(-link)? (?:(\{.*?\}) )?\/?-->/', static function (array $match): string {
    if ('/' === $match[1]) return '</ul></div></div></div></div></nav>';
    $attrs = json_decode($match[3], true);
    $class = htmlspecialchars($attrs['className'] ?? '');
    if ('' !== $match[2]) return '<li class="wp-block-navigation-item wp-block-navigation-link ' . $class . '"><a class="wp-block-navigation-item__content" href="#"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a></li>';
    $responsive = 'mobile' === $attrs['overlayMenu'];
    return '<nav class="wp-block-navigation ' . ($responsive ? 'is-responsive ' : '') . $class . '">' . ($responsive ? '<button class="wp-block-navigation__responsive-container-open">Menu</button>' : '')
        . '<div class="' . ($responsive ? 'wp-block-navigation__responsive-container' : 'plain') . '"><div class="wp-block-navigation__responsive-close"><div class="wp-block-navigation__responsive-dialog">'
        . ($responsive ? '<button class="wp-block-navigation__responsive-container-close">Close</button>' : '') . '<div class="wp-block-navigation__responsive-container-content"><ul class="wp-block-navigation__container wp-block-navigation ' . $class . '">';
}, $menu);

$pages = array();
$core = file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css');
foreach ($cases as $name => [$css, $button, $overlay]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(array('path' => 'index.html', 'content' => $page($css, $button)))))->toArray();
    $assert(1 === preg_match('/<!-- wp:navigation (\{.*?\}) -->.*?<!-- \/wp:navigation -->/s', $result['serialized_blocks'], $menu), $name . ': the menu is a navigation block');
    $assert($overlay === json_decode($menu[1], true)['overlayMenu'], $name . ': overlay mode');
    $styles = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && !str_contains($asset['path'], 'editor')), 'content'));
    $pages[$name] = '<!doctype html><style>' . $core . $styles . '</style><header class="bar"><a class="brand">Harbor</a>' . $render($menu[0]) . '</header>';
}

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $file = HeadlessChrome::tempDirectory() . '/navigation-toggle-among-links-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><meta charset="utf-8"><body><script>const documents=' . json_encode($pages, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';' . <<<'JS'
(async () => {
    const measured = {};
    for (const [name, html] of Object.entries(documents)) {
        measured[name] = {};
        for (const [state, width, open] of [['closed390', 390], ['open390', 390, true], ['closed720', 720], ['open720', 720, true], ['closed768', 768], ['closed1440', 1440]]) {
            const frame = document.createElement('iframe');
            frame.style.cssText = `width:${width}px;height:600px;border:0`;
            frame.srcdoc = html;
            await new Promise(done => { frame.onload = done; document.body.append(frame); });
            const doc = frame.contentDocument;
            if (open) doc.querySelector('.wp-block-navigation__responsive-container')?.classList.add('is-menu-open');
            const shown = selector => [...doc.querySelectorAll(selector)].filter(element => element.getBoundingClientRect().width > 0);
            measured[name][state] = {
                links: shown('.wp-block-navigation-item__content').map(link => link.textContent),
                word: (box => box && [Math.round(box.getBoundingClientRect().height), getComputedStyle(box).fontSize, getComputedStyle(box).fontWeight].join(' '))(shown('.wp-block-navigation__responsive-container-open')[0]),
                opener: shown('.wp-block-navigation__responsive-container-open').length === 1,
                overflows: doc.documentElement.scrollWidth > width,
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
    foreach ($cases as $name => [, , $overlay, $bar]) {
        foreach ($measured[$name] as $state => $actual) {
            $collapsed = in_array($state, array('closed390', 'closed720'), true);
            $detail = $name . ' ' . $state . ': ' . json_encode($actual);
            $assert(($collapsed ? $bar : $all) === $actual['links'], $detail);
            if (!str_starts_with($state, 'open')) $assert(($collapsed && 'mobile' === $overlay) === $actual['opener'], $detail);
            // The open button keeps the word's own type and height.
            if ($actual['opener']) $assert('41 14.4px 700' === $actual['word'], $detail);
            if ('mobile' === $overlay) $assert(!$actual['overflows'], $detail);
        }
    }
}
echo "ok\n";
