<?php
declare(strict_types=1);

// A phone menu button made of a word keeps the word and the look its author gave it.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $button, string $style): string {
    $html = '<!doctype html><html lang="es"><head><title>Shop</title><style>'
        . 'header{position:relative;display:flex;justify-content:space-between;padding:20px}nav{display:flex;gap:24px}.menu-button{display:none}'
        . '@media(max-width:700px){.menu-button{display:block;' . $style . '}nav{display:none;position:absolute;inset:100% 0 auto;flex-direction:column;padding:20px;background:#fff}nav.open{display:flex}}'
        . '</style></head><body><header><b>Shop</b><button class="menu-button" aria-expanded="false" aria-controls="site-nav">' . $button . '</button>'
        . '<nav id="site-nav"><a href="#how">How</a><a href="#plans">Plans</a></nav></header><main><h1>Hola</h1><p id="how">How text.</p><p id="plans">Plans text.</p></main>'
        . '<script>const b=document.querySelector(".menu-button"),n=document.querySelector("nav");b.onclick=()=>b.setAttribute("aria-expanded",n.classList.toggle("open"));</script></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)));

    return (string) json_encode(array($result->toArray(), $result->toWordPressSitePlanView()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};
$assert = static function (bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
};
$rules = static function (string $output, string $part): string {
    preg_match_all('/wp-block-navigation__responsive-container-' . $part . '\{([^}]*)\}/', $output, $matches);

    return implode(';', $matches[1]);
};

$styled = $compile('Menú', 'background:#fc3;border:2px solid #222;padding:12px 18px;font:700 18px Georgia,serif;color:#222');
foreach (array('open', 'close') as $part) {
    $css = $rules($styled, $part);
    foreach (array('background:#fc3', 'padding:12px 18px', 'font-size:18px', 'font-weight:700', 'Georgia') as $value) {
        $assert(str_contains($css, $value), "The $part button keeps $value: $css");
    }
}

foreach (array(
    'its own word' => array('Menú', 'Menú'),
    'the visible word of two' => array('<span>Menú</span><span hidden>Cerrar</span>', 'Menú'),
    'the word Core prints anyway' => array('Menu', null),
) as $case => [$button, $label]) {
    $output = str_replace('\\"', '"', $compile($button, 'background:none;border:0'));
    $assert(null === $label ? !str_contains($output, 'blocksEngineNavigationOpener') : str_contains($output, '"blocksEngineNavigationOpener":{"label":"' . $label . '"}'), "The button shows $case.");
}

echo "Text menu button look passed.\n";
