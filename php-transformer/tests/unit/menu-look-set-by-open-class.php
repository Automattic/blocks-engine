<?php
declare(strict_types=1);

// The class script adds to open a phone menu can carry all of its look. Core
// opens the imported menu with a class of its own, so that look moves there.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$openMenu = static function (string $css, string $opened): string {
    $html = '<!doctype html><html lang="en"><head><title>Shop</title><style>'
        . 'header{position:relative;display:flex;justify-content:space-between;padding:20px}nav{display:flex;gap:24px}nav a{color:#222}.menu-button{display:none}'
        . '@media(max-width:700px){.menu-button{display:block}nav{display:none}' . $css . '}'
        . '</style></head><body><header><b>Shop</b><button class="menu-button" aria-expanded="false" aria-controls="site-nav">Menu</button>'
        . '<nav id="site-nav"><a href="#how">How</a><a href="#plans">Plans</a></nav></header><main><h1>Hello</h1><p id="how">How text.</p><p id="plans">Plans text.</p></main>'
        . '<script>const b=document.querySelector(".menu-button");b.onclick=()=>b.setAttribute("aria-expanded",document.querySelector("' . $opened . '").classList.toggle("open"));</script></body></html>';
    $files = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan']['writes'];
    $css = implode("\n", array_map(static fn (array $file): string => str_ends_with($file['target_path'] ?? '', '.css') ? (string) ($file['payload']['data'] ?? '') : '', $files));
    preg_match_all('/navigation-overlay-[0-9a-f]{12} [^{}]*\.is-menu-open[^{}]*\{[^}]*\}/', $css, $rules);

    return implode("\n", $rules[0]);
};
$cases = array(
    'the header opens' => array('header', 'header.open{position:fixed;inset:0;background:#111;color:#fff}header.open nav{display:flex;flex-direction:column;padding-top:30px}header.open nav a{color:#fff;font-size:32px}',
        array('/default-overlay\)\{background:#111!important;color:[^;]*#fff\)?!important;padding:20px!important/', '/item__content\{color:[^;]*#fff\)?!important;font-size:[^;]*32px\)?!important/', '/__container\{padding-top:30px!important/')),
    'the menu opens' => array('nav', 'nav.open{display:flex;position:absolute;inset:100% 0 auto;flex-direction:column;background:#111;padding:20px}nav.open a{color:#fff}',
        array('/default-overlay\)\{background:#111!important/', '/item__content\{color:[^;]*#fff\)?!important/', '/__container\{padding:20px!important/')),
);
foreach ($cases as $name => [$opened, $css, $expected]) {
    $rules = $openMenu($css, $opened);
    foreach ($expected as $pattern) {
        if (1 !== preg_match($pattern, $rules)) throw new RuntimeException("$name: no rule matches $pattern in\n$rules");
    }
}

echo "Menu look set by the open class passed.\n";
