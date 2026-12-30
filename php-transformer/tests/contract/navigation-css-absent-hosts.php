<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An authored link rule is restated for the navigations it can reach. A rule
// for links no menu holds must not ship navigation selectors, and the menus
// must look the same at rest, hovered and in the open phone menu.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$menuCss = 'body{margin:0;font:16px Arial,sans-serif;color:#222}a{color:#06c}ul{list-style:none;margin:0;padding:0}'
    . '.menu{display:flex;gap:20px}.menu a{color:#112233;text-decoration:none;font-weight:600}.menu a:hover{color:#cc3300}'
    . '.social a{color:#00aa55;font-weight:700}.social a:hover{color:#995500}'
    . '.burger{display:none}@media(max-width:600px){.burger{display:block}.menu{display:none}.menu.open{display:flex;flex-direction:column}}';
$contentCss = '.hours a{color:#880088;display:block}.hours a:hover{text-decoration:underline}.badge a{color:#aa0000;font-weight:800}.credit a{color:#555}.credit a:hover{color:#000}';
$compile = static function (string $css, string $namespace = 'bakery') : array {
    $html = '<!doctype html><html><head><title>Bakery</title><style>' . $css . '</style></head><body><header class="top"><button class="burger" aria-controls="menu" aria-expanded="false" aria-label="Menu">Menu</button><nav aria-label="Main"><ul class="menu" id="menu"><li><a href="/">Home</a></li><li><a href="/bread">Bread</a></li><li><a href="/visit">Visit</a></li></ul></nav></header>'
        . '<main><h1>Bread</h1><div class="hours"><b>Open</b> <a href="/visit">See opening hours</a></div><div class="badge"><p>Best loaf</p><a href="/bread">Award</a></div><p class="credit">Photo by <a href="/visit">our baker</a></p></main>'
        . '<footer class="social"><nav aria-label="Social"><ul><li><a href="/news">News</a></li><li><a href="/recipes">Recipes</a></li></ul></nav></footer><script>document.querySelector(".burger").onclick=()=>document.getElementById("menu").classList.toggle("open")</script></body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => $namespace, 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
};
$navigationCss = static function (array $plan): string {
    $sheets = array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? ''));
    preg_match_all('/[^{}]*\.wp-block-navigation[^{}]*\{[^{}]*\}/', implode("\n", array_column($sheets, 'content')), $rules);
    return implode("\n", $rules[0]);
};

$plan = $compile($menuCss . $contentCss);
$css = $navigationCss($plan);
foreach (array('hours', 'badge', 'credit') as $class) {
    $assert(!preg_match('/\.' . $class . '(?:\.| )[^{},]*wp-block-navigation/', $css), 'No menu is in ".' . $class . '", so no navigation selector names it.');
}
foreach (array('/\.menu\.wp-block-navigation [^{},]*__content/', '/\.social \.wp-block-navigation [^{},]*__content/') as $live) {
    $assert(1 === preg_match($live, $css), 'A menu\'s own link rule still ships: ' . $live);
}
$extra = strlen($css) - strlen($navigationCss($compile($menuCss)));
$assert($extra <= 200, 'Rules for links outside every menu add no navigation CSS: ' . $extra . ' bytes.');

// A class name can hold punctuation: the rule that shows a menu on wide screens must ship.
foreach (array('md:flex' => 'md\\:flex', 'md:w-1/2' => 'md\\:w-1\\/2', 'md:[display:flex]' => 'md\\:\\[display\\:flex\\]') as $class => $selector) {
    $wide = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Bakery</title><style>.hidden{display:none}@media(min-width:768px){.' . $selector . '{display:flex}}</style></head><body><header><nav class="hidden ' . $class . '"><a href="/">Home</a><a href="/bread">Bread</a><a href="/visit">Visit</a></nav></header><main><h1>Bread</h1></main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    $assert(1 === preg_match('/\.wp-block-navigation\.' . preg_quote($selector, '/') . '[^{}]*\{[^{}]*display:flex/', $navigationCss($wide)), 'The rule that shows the menu ships for "' . $class . '".');
}

// The theme prefix is repeated in every published selector.
$long = $navigationCss($compile($menuCss, 'riverside-bakery-and-sandwich-shop'));
$assert(strlen($long) <= 1.05 * strlen($navigationCss($compile($menuCss))), 'A long theme name does not lengthen the navigation CSS.');

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $menus = array_column($plan['menus'], 'block_markup', 'token');
    // Core's rendered shape of a navigation block, with its menu inlined.
    $render = static fn (string $markup): string => preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/', static function (array $match) use ($menus): string {
        $attributes = json_decode($match[1], true);
        preg_match('/navigation-[a-f0-9]+/', $attributes['ref'], $token);
        $class = htmlspecialchars($attributes['className'] ?? '');
        $items = preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $link): string {
            $attributes = json_decode($link[1], true);
            return '<li class="wp-block-navigation-item wp-block-navigation-link ' . htmlspecialchars($attributes['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="#"><span class="wp-block-navigation-item__label">' . $attributes['label'] . '</span></a></li>';
        }, $menus[$token[0]]);
        return '<nav class="wp-block-navigation is-layout-flex ' . $class . '"><div class="wp-block-navigation__responsive-container"><div class="wp-block-navigation__responsive-container-content"><ul class="wp-block-navigation__container ' . $class . '">' . $items . '</ul></div></div></nav>';
    }, $markup);
    $parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
    // Headless Chrome has no pointer: a class stands in for the hover state.
    $styles = str_replace(':hover', '.test-hover', implode("\n", array_column(array_filter($plan['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')));
    $document = '<!doctype html><style>' . file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css') . $styles . '</style>' . $render($parts['header']) . $render($parts['footer']);
    $file = HeadlessChrome::tempDirectory() . '/navigation-absent-hosts-' . bin2hex(random_bytes(6)) . '.html';
    file_put_contents($file, '<!doctype html><meta charset="utf-8"><body><script>const html=' . json_encode($document, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';' . <<<'JS'
(async () => {
    const measured = {};
    for (const [state, width] of [['closed', 1200], ['open', 390]]) {
        const frame = document.createElement('iframe');
        frame.style.cssText = `width:${width}px;height:600px;border:0`;
        frame.srcdoc = html;
        await new Promise(done => { frame.onload = done; document.body.append(frame); });
        const doc = frame.contentDocument;
        if (state === 'open') doc.querySelector('.wp-block-navigation__responsive-container').classList.add('is-menu-open', 'has-modal-open');
        for (const hover of [false, true]) for (const link of doc.querySelectorAll('.wp-block-navigation-item__content')) {
            link.style.transition = 'none';
            link.classList.toggle('test-hover', hover);
            const style = frame.contentWindow.getComputedStyle(link);
            measured[`${state} ${link.textContent}${hover ? ' hover' : ''}`] = `${style.color} ${style.fontWeight}`;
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
    $assert(1 === preg_match('/<pre id="measured">(.*?)<\/pre>/', $dom, $match), 'Chrome measured the menus.');
    $measured = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
    foreach (array('closed', 'open') as $state) {
        foreach (array('Bread' => array('rgb(17, 34, 51) 600', 'rgb(204, 51, 0) 600'), 'News' => array('rgb(0, 170, 85) 700', 'rgb(153, 85, 0) 700')) as $label => [$rest, $hover]) {
            $assert($rest === $measured["$state $label"] && $hover === $measured["$state $label hover"], "$state $label: " . json_encode($measured));
        }
    }
}
echo "PASS: navigation CSS for elements that hold no menu\n";
