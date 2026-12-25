<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// A "More" overflow toggle in an inline-block list item: the link (inside
// two wrapper boxes) lays out its label and a trailing SVG chevron in one
// flex row. Core replaces the chevron with its submenu toggle, a sibling of
// the content inside the item, so the item must stay Core's flex row or the
// chevron stacks below the label.
$source = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Nav</title><style>'
    . '.x .ib{display:inline-block}.x .pad{padding-left:32px}.x .navbox{display:block}'
    . '.x .menu{margin:0;padding:0;list-style:none;white-space:nowrap}'
    . '.x .toggle{display:flex;align-items:center}.x .drop{display:none}'
    . '</style></head><body><div class="x"><header><p class="ib">Site Title</p>'
    . '<nav class="navbox"><ul class="menu">'
    . '<li class="ib pad"><a href="/">Home</a></li><li class="ib pad"><a href="/team/">Team</a></li>'
    . '<li class="ib pad"><div><span><a class="toggle" href="#" role="button" aria-haspopup="menu">'
    . '<div style="display:flex;align-items:center"><span style="margin-right:4px">More</span>'
    . '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M18.6 7l-6.8 7-6.4-7L4 8.5 11.8 17 20 8.5z"/></svg></div></a></span></div>'
    . '<ul class="drop"><li><a href="/">Home</a></li><li><a href="/team/">Team</a></li></ul></li>'
    . '</ul></nav></header><main><p>Body text.</p></main></div></body></html>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));

$assert(1 === preg_match('/<!-- wp:navigation-submenu \{[^\n]*blocks-engine-submenu-icon-[a-f0-9]+/', $markup), 'Core\'s toggle stands in for the source chevron.');
$item = '\.wp-block-navigation__container>\.wp-block-navigation-item:nth-child\(3\)';
$assert(1 === preg_match('/' . $item . '[^{},]*\{display:inline-flex\}/', $css, $row, PREG_OFFSET_CAPTURE), 'The toggle item keeps its inline box as Core\'s row, so the chevron stays beside the label.');
$assert(1 === preg_match('/' . $item . '[^{}]*\{display:inline-block\}/', $css, $authored, PREG_OFFSET_CAPTURE) && $authored[0][1] < $row[0][1], 'The row follows the item\'s authored display rule at its cascade position.');
$assert(0 === preg_match('/:nth-child\([12]\)[^{},]*\{display:inline-flex\}/', $css), 'Items without a toggle keep their authored display.');


// A list item stacks its children, while the row inside it holds the label and the chevron. The item takes over that row, and
// the toggle steps over the row's end padding to where the chevron stood.
$itemCss = static function (string $row, string $extra = ''): string {
    $result = (new HtmlTransformer())->transform('<!DOCTYPE html><style>ul{list-style:none;margin:0;padding:0}.row{' . $row . '}.chev{width:16px;height:16px}.sub{display:none}' . $extra . '</style>'
        . '<header><nav><ul><li><div class="row"><a href="/">Home</a></div></li><li class="parent"><div class="row"><a href="/dogs/">Dogs</a>'
        . '<div class="chev"><svg viewBox="0 0 24 24" width="16" height="16"><path d="M6 9l6 6 6-6"/></svg></div></div>'
        . '<ul class="sub"><li><div class="row"><a href="/kings/">Kings</a></div></li></ul></li></ul></nav></header><main><p>Body</p></main>')->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
    preg_match_all('/submenu-icon-[a-f0-9]+:not\(\.is-menu-open \*\)(>:first-child)?(>\.wp-block-navigation__submenu-icon)?\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER);

    return implode('|', array_map(static fn (array $rule): string => $rule[1] . '{' . $rule[3] . '}', $rules));
};
$spread = $itemCss('display:flex;justify-content:space-between;padding:8px 16px');
$assert(str_contains($spread, '{display:flex;justify-content:space-between;align-items:normal;}|>:first-child{flex:1 1 0;min-width:0;}') && str_contains($spread, 'margin:8px 16px 8px -16px;'), 'A spread row keeps its toggle at the row\'s end: ' . $spread);
$packed = $itemCss('display:flex;align-items:center;gap:6px;padding:8px 16px');
$assert(str_contains($packed, '{display:flex;justify-content:normal;align-items:center;}') && ! str_contains($packed, ':first-child') && str_contains($packed, 'margin:8px 16px 8px -10px;'), 'A packed row keeps its toggle a gap after the label: ' . $packed);
$assert($spread === $itemCss('display:flex;justify-content:space-between;padding:8px 16px', '.parent{display:list-item}'), 'An item that states its list-item display takes over the row too.');
foreach ( array(
    'a block box is no row' => array( 'padding:8px 16px', '' ),
    'a column is no row' => array( 'display:flex;flex-direction:column', '' ),
    'an item that is a row itself keeps its own layout' => array( 'display:flex', '.parent{display:flex}' ),
    'a row that changes with the viewport stays with the author' => array( 'display:flex', '@media(max-width:600px){.row{padding:4px}}' ),
) as $case => $input ) {
    $assert(! str_contains($itemCss(...$input), '{display:flex;justify'), $case);
}

echo "navigation submenu toggle row contract passed\n";
