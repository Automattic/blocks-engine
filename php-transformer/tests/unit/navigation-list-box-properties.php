<?php
declare(strict_types=1);

$loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
$root = getenv('BE_TRANSFORMER_ROOT');
if (is_string($root) && '' !== $root) $loader->addPsr4('Automattic\\BlocksEngine\\PhpTransformer\\', $root . '/src', true);

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void { $GLOBALS['scroll_controls_filter'] = $callback; }
function add_action(string $hook, callable $callback): void {}
function wp_kses(string $html, array $allowed): string { return $html; }

$failures = 0;
$assert = static function(bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};
$flatten = static function(array $blocks) use (&$flatten): array {
    $out = array();
    foreach ($blocks as $block) { $out[] = $block; array_push($out, ...$flatten($block['innerBlocks'] ?? array())); }
    return $out;
};
foreach (require dirname(__DIR__) . '/fixtures/navigation-list-box-properties.php' as $name => $source) {
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $navs = array_values(array_filter($flatten($result['blocks']), static fn(array $b): bool => 'core/navigation' === $b['blockName']));
    $assert(1 === count($navs), "$name lowers to one native navigation");
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<nav class="wp-block-navigation ' . htmlspecialchars($navs[0]['attrs']['className'] ?? '') . '"><ul class="wp-block-navigation__container"></ul></nav>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $nav = $dom->getElementsByTagName('nav')->item(0);
    $facts = array();
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'] ?? '', static function(string $selectors, string $body, array $conditions) use (&$facts, $nav): void {
            // Only facts that actually select the rendering box count, not
            // declarations stranded on Core's display:contents container.
            if (!(CssSelectorMatcher::matches($nav, CssSelectorMatcher::parse($selectors))['matches'] ?? false)) return;
            foreach (array('display', 'min-width', 'overflow-x', 'column-count', 'margin', 'margin-top', 'margin-bottom', 'padding') as $property) {
                if (preg_match('/(?:^|;)\s*' . $property . '\s*:\s*([^;!}]+)/', $body, $m)) $facts[] = array($property, trim($m[1]), $conditions);
            }
        });
    }
    if ('category-separators' === $name) {
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'margin' === $f[0] && '10px 0' === $f[1]), 'source 10px vertical margins reach the rendered nav wrapper (44px rather than 24px)');
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'padding' === $f[0] && '0' === $f[1]), 'source list padding reaches the rendered nav wrapper too');
        $css = implode("\n", array_column($result['assets'], 'content'));
        $assert(1 === preg_match('/nav\\.wp-block-navigation\\.blocks-engine-navigation-list-box-[^{}]+:not\\(:last-child\\)::after\\{[^}]*content:"\\|"/', $css), 'instance-scoped native items retain the separator, except the last');
        $assert(str_contains($css, 'margin:0 10px') && str_contains($css, 'color:#888'), 'separator spacing and colour survive');
        $assert(array('Dad Hat', 'Stickers') === array_column(array_column($navs[0]['innerBlocks'], 'attrs'), 'label'), 'navigation labels remain editable without decorative markup');
    } elseif ('hidden' === $name) {
        $none = array_keys(array_filter($facts, static fn(array $f): bool => 'display' === $f[0] && 'none' === $f[1] && array() === $f[2]));
        $flex = array_keys(array_filter($facts, static fn(array $f): bool => 'display' === $f[0] && 'flex' === $f[1] && str_contains(implode(' ', $f[2]), '1279px')));
        $assert(array() !== $none, 'narrow rendering box receives display:none outside media');
        $assert(array() !== $flex, 'desktop rendering box receives display:flex inside source media');
        $assert($none && $flex && max($none) < max($flex), 'responsive override follows base declaration');
    } elseif ('inline-rows' === $name) {
        $assert(!array_filter($facts, static fn(array $f): bool => 'display' === $f[0] && !in_array($f[1], array('flex', 'none'), true)), 'shown list keeps the native flex row instead of the source block display');
    } elseif ('spaced-nav' === $name) {
        $spacing = array_values(array_filter($facts, static fn(array $f): bool => in_array($f[0], array('margin', 'padding'), true)));
        $assert(array(array('margin', '0 auto', array()), array('padding', '10px 30px', array())) == $spacing || array(array('padding', '10px 30px', array()), array('margin', '0 auto', array())) == $spacing, 'the list reset does not take the place of the nav spacing: ' . json_encode($spacing));
    } elseif ('columns' === $name) {
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'column-count' === $f[0] && '3' === $f[1] && array() === $f[2]), 'multi-column rendering box receives column-count');
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'display' === $f[0] && 'block' === $f[1] && array() === $f[2]), 'multi-column list stays a block, the box columns apply to');
    } elseif ('scroll-controls' === $name) {
        $css = implode("\n", array_column($result['assets'], 'content'));
        $controls = $navs[0]['attrs']['metadata']['blocksEngineNavigationScrollControls'] ?? array();
        $assert(array('back', 'forward') === array_keys($controls) && str_contains($controls['forward'], 'M6 6L0 0z'), 'the menu block records the source artwork of both scroll controls');
        $assert(20 === count($navs[0]['innerBlocks']) && !array_filter($flatten($result['blocks']), static fn(array $b): bool => 'core/html' === $b['blockName']), 'the menu stays one native navigation without raw HTML');
        foreach (array('background:#123456', 'padding:0 10px', 'fill:#eeddcc', 'width:16px', 'transform:scaleX(-1)') as $declaration) $assert(1 === preg_match('/blocks-engine-navigation-scroll-control[^{}]*\{[^}]*' . preg_quote($declaration, '/') . '/', $css), "a scroll control keeps $declaration");
        $assert(0 === preg_match('/blocks-engine-navigation-scroll-control[^{}]*\{[^}]*opacity:0/', $css), 'the captured resting state does not hide a control the menu needs');
        // Rendered beside the menu, hidden until the script measures overflow.
        eval(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationScrollControlsRuntime::source());
        $rendered = $GLOBALS['scroll_controls_filter']('<nav class="wp-block-navigation"><ul></ul></nav>', array('attrs' => $navs[0]['attrs']));
        $assert(2 === preg_match_all('/<span class="blocks-engine-navigation-scroll-control is-(?:back|forward)" data-direction="-?1" aria-hidden="true" hidden><button type="button" tabindex="-1"><svg /', $rendered) && str_ends_with($rendered, '</span></nav>'), 'both controls render as buttons inside the menu: ' . $rendered);
        $assert('<nav></nav>' === $GLOBALS['scroll_controls_filter']('<nav></nav>', array('attrs' => array())), 'a menu without scroll controls is untouched');
    } elseif (str_starts_with($name, 'scrolling-landmark')) {
        $unclipped = 'scrolling-landmark' === $name;
        $landmark = array_values(array_filter($flatten($result['blocks']), static fn(array $b): bool => 'nav' === ($b['attrs']['tagName'] ?? '')));
        $assert(array('strip blocks-engine-scrolling-navigation-landmark' . ($unclipped ? ' blocks-engine-unclipped-navigation-submenu' : '')) === array_column(array_column($landmark, 'attrs'), 'className'), "$name: the landmark keeps its own box and records whether its submenus escape it");
        $css = implode("\n", array_column($result['assets'], 'content'));
        $assert(str_contains($css, ':where(.wp-block-group:not(.blocks-engine-scrolling-navigation-landmark):not(:has(main)):not(dialog *):has('), 'a submenu does not release the scrolling landmark');
        $item = '.blocks-engine-unclipped-navigation-submenu:not(:has(.is-menu-open)) .wp-block-navigation__container>.wp-block-navigation-item';
        $assert($unclipped === str_contains($css, $item . '{position:static!important}'), "$name: top-level items are unpositioned only when the source leaves them so");
        $assert($unclipped === str_contains($css, $item . '>.wp-block-navigation__submenu-container{inset:auto!important}'), "$name: an open submenu takes its place under the item");
        $assert($unclipped === str_contains($css, '>.wp-block-navigation__submenu-container{left:0!important}'), "$name: a closed submenu cannot widen the page");
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'min-width' === $f[0] && 'fit-content' === $f[1]), 'the list width reaches the navigation that renders the list');
        $assert(!array_filter($facts, static fn(array $f): bool => 'overflow-x' === $f[0]), 'the box sized to the list is not the scroll container');
    } else {
        $assert((bool) array_filter($facts, static fn(array $f): bool => 'overflow-x' === $f[0] && 'scroll' === $f[1] && array() === $f[2]), 'scroller rendering box receives overflow-x:scroll');
    }
}
if ($failures) exit(1);
echo "Navigation list box properties passed\n";
