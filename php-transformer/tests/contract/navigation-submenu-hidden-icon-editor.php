<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// Gutenberg's submenu edit view draws core's icon in every editing mode but
// the default one, even with `showSubmenuIcon: false`. The import hides it
// there, in the editor only, and only for a navigation saved without the icon.
$page = static fn (string $parent, string $css): string => '<!doctype html><html><head><style>'
    . 'ul{list-style:none;margin:0;padding:0}.menu{display:flex;gap:24px}.menu>li{position:relative}'
    . '.submenu{display:none;position:absolute;top:100%;left:0}' . $css
    . '</style></head><body><header><nav><ul class="menu"><li><a href="/">Home</a></li>'
    . '<li>' . $parent . '<ul class="submenu"><li><a href="/one/a/">First</a></li></ul></li>'
    . '<li><a href="/two/">Two</a></li></ul></nav></header><main><p>Body.</p></main></body></html>';
$hover = '.menu>li:hover .submenu{display:block}';
$cases = array(
    'no indicator' => array( '<a href="/one/" aria-haspopup="true">One</a>', $hover, false ),
    'own chevron' => array( '<a class="dropdown-toggle" href="/one/" aria-haspopup="true">One</a>', $hover . '.dropdown-toggle::after{content:"";display:inline-block;margin-left:4px;border-top:4px solid;border-right:4px solid transparent;border-left:4px solid transparent}', false ),
    'core icon' => array( '<div class="row"><a href="/one/" aria-haspopup="true" aria-expanded="false">One</a><button class="toggle" aria-label="More"><svg width="10" height="6" viewBox="0 0 10 6"><path d="M0 0l5 6 5-6z"/></svg></button></div>', $hover . '.row{display:flex;align-items:center}.toggle{padding:0}', true ),
);
$rule = ':root .editor-styles-wrapper .wp-block-navigation.blocks-engine-no-submenu-icon .wp-block-navigation-item.open-on-click>.wp-block-navigation__submenu-icon{display:none}';

foreach ($cases as $case => [$parent, $css, $showsIcon]) {
    $result = (new HtmlTransformer())->transform($page($parent, $css))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $styles = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
    $attrs = 1 === preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', $markup, $match) ? (json_decode($match[1], true) ?: array()) : array();
    $marked = in_array('blocks-engine-no-submenu-icon', explode(' ', (string) ($attrs['className'] ?? '')), true);

    $assert(str_contains($markup, '<!-- wp:navigation-submenu '), "{$case}: the dropdown lowers to a native submenu.");
    $assert($showsIcon === (false !== ($attrs['showSubmenuIcon'] ?? true)), "{$case}: the navigation keeps the source's icon choice.");
    $assert($marked === ! $showsIcon, "{$case}: only a navigation without core's icon carries the marker.");
    $assert(($showsIcon ? 0 : 1) === substr_count($styles, $rule), "{$case}: the editor rule is emitted only for a navigation without core's icon.");
    // Nothing else names the marker, so the front end is untouched.
    $assert(($showsIcon ? 0 : 1) === substr_count($styles, 'blocks-engine-no-submenu-icon'), "{$case}: the marker is styled in the editor only.");
}

echo "navigation submenu hidden icon editor contract passed\n";
