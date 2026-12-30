<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$attributes = static function (string $markup, string $block): array {
    preg_match('/<!-- wp:' . $block . ' (\{.*?\}) (?:\/)?-->/s', $markup, $match);
    return json_decode($match[1] ?? '', true) ?: array();
};

// A Bootstrap 3 dropdown: the parent link sits directly in its list item and
// has its own class. The theme pads that link, not the item.
$css = '.nav{list-style:none;margin:0;padding:0}.nav>li{float:left;position:relative}.nav>li>a{display:block;padding:10px 15px}'
    . '.dropdown-toggle{padding:10px 8px;text-transform:uppercase}.dropdown-menu{display:none;position:absolute}';
$html = '<header><nav><ul class="nav"><li><a href="/">Home</a></li><li class="dropdown"><a href="/about/" class="dropdown-toggle">About</a>'
    . '<ul class="dropdown-menu"><li><a href="/team/">Team</a></li></ul></li></ul></nav></header><main><p>Welcome</p></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>' . $css . '</style>' . $html)))->toArray();
$markup = $result['serialized_blocks'];

$submenu = $attributes($markup, 'navigation-submenu');
$assert('About' === ($submenu['label'] ?? null) && '/about/' === ($submenu['url'] ?? null), 'the dropdown lowers to a linked submenu');
$classes = preg_split('/\s+/', $submenu['className'] ?? '') ?: array();
$assert(in_array('dropdown', $classes, true), 'the item keeps its own class');
$assert(!in_array('dropdown-toggle', $classes, true), 'the link class does not style the item');
$assert('dropdown-toggle' === ($submenu['metadata']['blocksEngineNavigationAnchor']['className'] ?? null), 'the link class belongs to the rendered link');

// Core's rendered shape (Home first, About second), with the runtime's
// anchor classes on About's link.
$navigation = $attributes($markup, 'navigation');
$navClasses = 'wp-block-navigation ' . htmlspecialchars($navigation['className'] ?? '');
$rendered = '<nav class="' . $navClasses . '"><ul class="wp-block-navigation__container ' . $navClasses . '">'
    . '<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="/">Home</a></li>'
    . '<li id="item" class="wp-block-navigation-item has-child wp-block-navigation-submenu ' . htmlspecialchars($submenu['className'] ?? '') . '">'
    . '<a id="link" class="wp-block-navigation-item__content ' . htmlspecialchars($submenu['metadata']['blocksEngineNavigationAnchor']['className'] ?? '') . '" href="/about/">About</a><ul class="wp-block-navigation__submenu-container">'
    . '<li class="wp-block-navigation-item"><a id="child" class="wp-block-navigation-item__content" href="/team/">Team</a></li></ul></li></ul></nav>';
$dom = new DOMDocument();
$dom->loadHTML('<html><body>' . $rendered . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
$reaches = static function (DOMElement $element) use ($result): bool {
    $found = false;
    foreach ($result['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body) use (&$found, $element): void {
            if (!str_contains($body, 'padding:10px 8px')) return;
            foreach (array_map('trim', explode(',', $selector)) as $candidate) {
                $parsed = CssSelectorMatcher::parse($candidate);
                if (($parsed['supported'] ?? false) && (bool) (CssSelectorMatcher::matches($element, $parsed)['matches'] ?? false)) $found = true;
            }
        });
    }
    return $found;
};
$assert(!$reaches($dom->getElementById('item')), 'the link padding does not land on the rendered item');
$assert($reaches($dom->getElementById('link')), 'the link padding lands on the rendered link');
$assert(!$reaches($dom->getElementById('child')), 'the link padding does not land on a link in the submenu');
// The exclusion of submenu links does not spell the item's path a second time.
$delivered = implode('', array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets']));
$assert(str_contains($delivered, 'submenu-container *') && 1 !== preg_match('/:where\([^()]*__container>[^,{]*submenu-container \*\)/', $delivered), 'a top-level item is named once per rule');

// A classless parent link keeps the plain linked-submenu path.
$plain = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>' . $css . '</style>' . str_replace(' class="dropdown-toggle"', '', $html))))->toArray();
$plainSubmenu = $attributes($plain['serialized_blocks'], 'navigation-submenu');
$assert('About' === ($plainSubmenu['label'] ?? null) && !isset($plainSubmenu['metadata']['blocksEngineNavigationAnchor']), 'a classless parent link stays on the plain path');
// Route state through the item. On the captured route the dropdown is the
// current section (`li.childactive`) and its child is the page; on another
// route a plain item is `.active`. The section paint must stay conditional:
// a rule frozen on the dropdown's position paints it on every route.
$stateCss = $css . '.navbar-nav>li.active>a,.navbar-nav>li.childactive>a{color:#fff;background:#f8ba16}';
$menu = static fn(string $about, string $team, string $contact): string => '<header><nav><ul class="nav navbar-nav"><li><a href="/">Home</a></li><li class="dropdown' . $about . '"><a href="/about/" class="dropdown-toggle">About</a>'
    . '<ul class="dropdown-menu"><li' . $team . '><a href="/about/team/">Team</a></li></ul></li><li' . $contact . '><a href="/contact/">Contact</a></li></ul></nav></header>';
$page = static fn(string $nav, string $title): string => '<!DOCTYPE html><html><head><link rel="stylesheet" href="/site.css"></head><body>' . $nav . '<main><h1>' . $title . '</h1></main></body></html>';
$routed = (new ArtifactCompiler())->compile(array('entrypoint' => 'about/team/index.html', 'files' => array(
    'index.html' => $page($menu('', '', ''), 'Home'),
    'about/team/index.html' => $page($menu(' childactive', ' class="active"', ''), 'Team'),
    'contact/index.html' => $page($menu('', '', ' class="active"'), 'Contact'),
    'site.css' => $stateCss,
)))->toArray();
$routedSubmenu = $attributes($routed['serialized_blocks'], 'navigation-submenu');
$assert('dropdown-toggle' === ($routedSubmenu['metadata']['blocksEngineNavigationAnchor']['className'] ?? null), 'route state: the link class still belongs to the rendered link');
$frozen = array();
foreach ($routed['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? '')) continue;
    (new CssStylesheetTransformer())->visitStyleRules((string) ($asset['content'] ?? ''), static function (string $selector, string $body) use (&$frozen): void {
        if (!str_contains(strtolower($body), 'background:#f8ba16')) return;
        foreach (array_map('trim', explode(',', $selector)) as $candidate) {
            if (1 !== preg_match('/active|aria-current|current-menu-item|\.be-r-|\.be-rs-/', $candidate)) $frozen[] = $candidate;
        }
    });
}
$assert(array() === $frozen, 'route state: the current paint never lands unconditionally on one item: ' . implode(' | ', $frozen));
echo "Navigation submenu link subject passed\n";
