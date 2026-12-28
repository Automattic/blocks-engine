<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationOpenerRuntime;

function add_filter(string $hook, callable $filter, int $priority, int $args): void { $GLOBALS['openerFilters'][$hook] = $filter; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function wp_kses(string $html, array $allowed): string { return $html; }

$source = require dirname(__DIR__) . '/fixtures/navigation-opener-presentation.php';
// The header of a page captured as desktop and phone documents may render
// from its entry template part, so the emitted markup is the page plus parts.
$compile = static function (string $html): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    foreach ($plan['template_parts'] ?? array() as $part) $plan['pages'][] = array('canonical_block_markup' => $part['canonical_block_markup'] ?? '');
    return $plan;
};
$assert = static function(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };
$plan = $compile($source);
$page = '';
foreach ($plan['pages'] as $document) $page .= $document['canonical_block_markup'] ?? '';
$assert(str_contains($page, 'blocksEngineNavigationOpener'), 'source-only single passive SVG reaches native navigation metadata');
$assert(str_contains($page, 'M2 3h16v2H2zM2 9h16v2H2zM2 15h16v2H2z'), 'original source artwork is retained rather than a generic menu variant');
$wrappedSource = str_replace($icon, '<div class="icon-wrapper"><div>' . $icon . '</div></div>', $source);
// The wrapper is the icon's box inside the opener's padding: it sizes the
// artwork, not the padded button around it.
$wrappedSource = str_replace('</style>', '.source-opener{box-sizing:border-box;padding:12px}.icon-wrapper{--icon-size:30px;width:var(--icon-size);height:var(--icon-size)}.icon-wrapper svg{width:100%;height:100%}</style>', $wrappedSource);
$wrapped = $compile($wrappedSource);
$wrappedMarkup = '';
foreach ($wrapped['pages'] as $document) $wrappedMarkup .= $document['canonical_block_markup'] ?? '';
$assert(str_contains($wrappedMarkup, 'blocksEngineNavigationOpener'), 'nested wrapper SVG reaches native navigation metadata');
$assert(str_contains($wrappedMarkup, 'M2 3h16v2H2zM2 9h16v2H2zM2 15h16v2H2z'), 'wrapped source artwork is retained');
$wrappedCss = implode("\n", array_column($wrapped['assets'], 'content'));
$assert(1 === preg_match('/responsive-container-open>svg\{[^}]*width:30px!important;height:30px!important/', $wrappedCss), 'wrapper custom-property dimensions size the native SVG');
$assert(0 === preg_match('/responsive-container-open\{[^}]*width:30px!important/', $wrappedCss), 'wrapper dimensions do not become the padded native button\'s border box');
foreach (array(
    'multiple icons' => str_replace('data-blocks-engine-capture-dialog-trigger="phone-menu">', 'data-blocks-engine-capture-dialog-trigger="phone-menu"><svg width="12" height="12"><circle r="4" /></svg>', $source),
    'document-dependent svg' => str_replace('data-blocks-engine-capture-dialog-trigger="phone-menu">' . $icon, 'data-blocks-engine-capture-dialog-trigger="phone-menu"><svg width="20" height="20"><defs><linearGradient id="paint" /></defs><rect fill="url(#paint)" width="20" height="20" /></svg>', $source),
) as $name => $negative) {
    $result = $compile($negative);
    $markup = '';
    foreach ($result['pages'] as $document) $markup .= $document['canonical_block_markup'] ?? '';
    $assert(!str_contains($markup, 'blocksEngineNavigationOpener'), $name . ' does not justify replacing Core button content');
    $assert(str_contains($markup, 'wp:navigation'), $name . ' retains native menu behavior');
}
// Core renders a text opener ("Menu"/"Close") or an icon. A text-labelled
// source opener keeps the text; an icon opener keeps Core's icon.
$opener = static function (string $content, string $css = '', bool $always = false) use ($compile): array {
    $plan = $compile('<!doctype html><html><head><style>header{display:flex;gap:20px}nav{display:flex;gap:28px}'
        . ($always ? '' : '.opener{display:none}@media(max-width:760px){.opener{display:block}header nav{display:none;flex-direction:column}}') . $css . '</style></head><body>'
        . '<header><a href="/">Brand</a><button class="opener" type="button" aria-label="Open menu" aria-expanded="false"' . ($always ? ' aria-haspopup="dialog" data-blocks-engine-capture-disclosure-label="Open menu"' : '') . ' aria-controls="nav" data-blocks-engine-capture-dialog-trigger="nav">' . $content . '</button>'
        . ($always ? '<div id="nav" class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden data-blocks-engine-capture-dialog-panel="nav"><div class="menu is-open"><button type="button" aria-label="Close menu">Close</button><nav><a href="/a">A</a><a href="/b">B</a></nav></div></div>'
            : '<nav id="nav" class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" hidden data-blocks-engine-capture-dialog-panel="nav"><a href="#a">A</a><a href="#b">B</a></nav>') . '</header>'
        . '<main><h1>Home</h1><h2 id="a">A</h2><h2 id="b">B</h2></main></body></html>');
    $markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
    $mode = $always ? 'always' : 'mobile';
    preg_match('~<!-- wp:navigation (\{[^\n]*"overlayMenu":"' . $mode . '"[^\n]*?\})\s*/?-->~', $markup, $navigation);
    return array($navigation[0] ?? '', json_decode($navigation[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR), implode("\n", array_column($plan['assets'], 'content')));
};
[$text] = $opener('Menu');
$assert(str_contains($text, '"hasIcon":false') && !str_contains($text, 'blocksEngineNavigationOpener'), 'a text-only opener renders Core\'s text opener: ' . $text);
$svg = '<svg width="20" height="20" viewBox="0 0 20 20"><path d="M2 3h16v2H2z"/></svg>';
[$icon] = $opener($svg);
$assert('' !== $icon && !str_contains($icon, '"hasIcon":false'), 'an icon opener keeps Core\'s icon: ' . $icon);

eval(NavigationOpenerRuntime::source());
$render = $GLOBALS['openerFilters']['render_block_core/navigation'];
$label = 'Menu &amp; &lt;more&gt;';
$nested = '<span class="layout"><span class="label">' . $label . '</span><span class="art" aria-hidden="true"><span>' . str_replace('width="20" height="20" ', '', $svg) . '</span></span></span>';
foreach (array(
    'nested reversed column' => array($nested, '.opener{box-sizing:border-box;width:60px;height:101px;padding:0 var(--inset);--inset:6px}.layout{display:flex;flex-direction:column-reverse;align-items:center;justify-content:flex-end;gap:2px;color:#123456}.art{width:30px}.label{font:700 13px/16px Georgia;letter-spacing:1px;text-transform:uppercase;margin-top:3px}@media(max-width:600px){.opener{width:48px;--inset:2px}.art{width:24px}.layout{gap:4px}}', true, array('span', 'svg')),
    'label after icon' => array($svg . $label, '.opener{padding:0 8px}@media(max-width:450px){.opener{padding:0 3px}}', false, array('svg', 'span')),
    'label before icon' => array($label . $svg, '', false, array('span', 'svg')),
    'display-none label' => array($svg . '<span class="label">' . $label . '</span>', '@media(max-width:600px){.label{display:none}}', false, array('svg')),
    'visually hidden label' => array($svg . '<span class="label">' . $label . '</span>', '@media(max-width:600px){.label{position:absolute;clip-path:inset(50%)}}', false, array('svg')),
) as $name => [$content, $styles, $always, $children]) {
    [$markup, $attrs, $css] = $opener($content, $styles, $always);
    $assert('' !== $markup, "$name keeps a native navigation block");
    $button = $render('<button class="wp-block-navigation__responsive-container-open" aria-label="Open menu"><svg><path d="stock"/></svg></button>', array('attrs' => $attrs));
    $assert(str_contains($button, 'M2 3h16v2H2z') && !str_contains($button, 'stock'), "$name renders the source icon: $button");
    $dom = new DOMDocument();
    $dom->loadHTML($button, LIBXML_NOERROR | LIBXML_NOWARNING);
    $tags = array();
    foreach ($dom->getElementsByTagName('button')->item(0)->childNodes as $child) $tags[] = $child->nodeName;
    $assert($children === $tags, "$name preserves direct children in document order: $button");
    $assert(in_array('span', $children, true) === str_contains($button, '<span class="blocks-engine-navigation-opener-label">' . $label . '</span>'), "$name renders only visible text and escapes it: $button");
    if ($always) {
        foreach (array('width:60px', 'height:101px', 'padding:0 6px', 'width:48px', 'padding:0 2px', 'flex-direction:column-reverse', 'align-items:center', 'justify-content:flex-end', 'gap:2px', 'gap:4px') as $value) {
            $assert(1 === preg_match('/responsive-container-open\{[^}]*' . preg_quote($value, '/') . '!important/', $css), "$name button keeps $value");
        }
        foreach (array(24, 30) as $width) {
            $assert(1 === preg_match('/responsive-container-open>svg\{(?=[^}]*width:' . $width . 'px!important)(?=[^}]*height:auto!important)/', $css), "$name icon takes its width from the responsive wrapper and height from the viewBox");
        }
        foreach (array('font-family:var\(--wp--preset--font-family--body\)', 'font-size:[^;]*13px\)', 'font-weight:700', 'line-height:16px', 'letter-spacing:1px', 'text-transform:uppercase', 'color:[^;]*#123456\)', 'margin-top:3px') as $value) {
            $assert(1 === preg_match('/opener-label\{[^}]*' . $value . '!important/', $css), "$name label keeps $value");
        }
    } elseif (in_array('span', $children, true)) {
        $assert(1 === preg_match('/responsive-container-open\{[^}]*display:block!important/', $css), "$name uses the button's native inline content flow");
        if ('label after icon' === $name) {
            $assert(1 === preg_match('/responsive-container-open\{[^}]*padding:0 3px!important/', $css) && 0 === preg_match('/responsive-container-open\{[^}]*padding:0 8px!important/', $css), 'mobile-only opener uses the collapsed viewport padding');
        }
    }
}
// The host stands where the opener stood, so a percentage size needs a host that fills the source parent.
[, , $css] = $opener($nested, '.opener{width:100%;height:100%}@media(max-width:600px){.opener{height:40px}}', true);
$host = '~(?:^|[},{])[^{}>,]*wp-block-navigation[^{}>,]*\{(?:width:100%!important|height:100%!important|;)+\}~';
$assert(1 <= preg_match_all($host, $css, $fills) && str_contains(implode('', $fills[0]), 'width:100%!important;height:100%!important'), 'an always-collapsed host fills the parent its opener was a percentage of');

echo "Navigation source opener contract passed\n";
