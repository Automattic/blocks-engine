<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// Two parents open on hover and show no icon. One links to a page. The other
// links nowhere: without core's toggle, no key press or tap opens its submenu.
$sub = '<ul class="submenu"><li><a href="/one/a/">First</a></li></ul>';
$toggle = '<button class="reader" aria-label="Toggle"></button>';
$page = static fn (string $parent): string => '<!doctype html><html><head><style>'
    . 'ul{list-style:none;margin:0;padding:0}.menu{display:flex;gap:24px}.menu>li{position:relative}'
    . '.submenu{display:none;position:absolute;top:100%;left:0}.menu>li:hover .submenu{display:block}'
    . '.reader{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}'
    . '</style></head><body><header><nav><ul class="menu"><li><a href="/">Home</a></li>'
    . '<li><div class="box">' . $parent . $toggle . '</div>' . $sub . '</li><li><div class="box"><a href="/two/" aria-haspopup="true">Two</a>' . $toggle . '</div>' . $sub . '</li>'
    . '</ul></nav></header><main><p>Body.</p></main></body></html>';
$class = 'blocks-engine-navigation-unseen-submenu-toggle';

foreach (array(
    'parent without a link' => array('<div role="button" tabindex="0" aria-haspopup="true" aria-expanded="false"><span>One</span></div>', true),
    'parent with a link' => array('<a href="/one/" aria-haspopup="true">One</a>', false),
) as $case => [$parent, $rendersToggle]) {
    $result = (new HtmlTransformer())->transform($page($parent))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
    $attrs = 1 === preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', $markup, $match) ? (json_decode($match[1], true) ?: array()) : array();

    $assert(2 === substr_count($markup, '<!-- wp:navigation-submenu '), "{$case}: both parents are native submenus.");
    $assert(! isset($attrs['openSubmenusOnClick']), "{$case}: the linked parent keeps its link.");
    $assert($rendersToggle === ($attrs['showSubmenuIcon'] ?? true), "{$case}: core renders its toggle only where a parent needs it.");
    $assert($rendersToggle === in_array($class, explode(' ', (string) ($attrs['className'] ?? '')), true), "{$case}: the menu is marked to keep the toggle unseen.");
    $assert($rendersToggle === str_contains($css, $class . ' .wp-block-navigation-item.has-child:not(.is-menu-open *)>button.wp-block-navigation-submenu__toggle{position:absolute;'), "{$case}: the toggle takes no room in the menu.");
    // A laptop with a touch screen also has a pointer that hovers.
    $assert($rendersToggle === (1 === preg_match('/@media \(any-pointer:coarse\)\{[^@]*' . $class . '[^@]*place-self:stretch/', $css)), "{$case}: a tap on a label without a link reaches the toggle.");
}

echo "navigation submenu linkless parent contract passed\n";
