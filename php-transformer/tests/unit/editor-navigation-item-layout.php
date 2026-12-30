<?php
declare(strict_types=1);

/**
 * Published, core's menu list repeats the menu's classes and each label holds
 * the source's boxes. The editor renders a bare list and a plain label, so an
 * item that inherits its flex from the list and a label its box centres need
 * both restated there.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};
$compile = static function (string $html): array {
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => is_string($asset['content'] ?? null) ? $asset['content'] : '', $result['assets'] ?? array()));

    return array( (string) ( $result['serialized_blocks'] ?? '' ), $css );
};

$menu = static fn (string $box): string => '<style>.menu{display:flex;flex:1 1 auto;list-style:none}.menu li{flex-grow:inherit}.link{display:block;height:32px}.box{' . $box . '}.text{font-size:16px}</style><nav><ul class="menu">'
    . implode('', array_map(static fn (string $label): string => '<li><div class="row"><a class="link" href="/' . strtolower($label) . '/"><div class="box"><span class="text">' . $label . '</span></div></a></div></li>', array( 'Home', 'Contact' ))) . '</ul></nav>';
$label = '/>\.wp-block-navigation-item__label\[contenteditable\]:not\(:has\(\*\)\)\{[^{}]*';

[, $css] = $compile($menu('display:flex;align-items:center;justify-content:center;height:100%'));
$assert(1 === preg_match('/\.editor-styles-wrapper [^{}]*\.wp-block-navigation[^{}]*>\.wp-block-navigation__container\{flex:inherit\}/', $css), 'the editor list hands the menu its flex on to the items', $css);
$assert(1 === preg_match($label . 'display:flex;align-items:center;justify-content:center;height:100%/', $css), 'the editor label takes the layout of the box around its text', $css);

[, $css] = $compile($menu('display:block'));
$assert(0 === preg_match($label . 'display:/', $css), 'a label in a plain box keeps its own display', $css);

$submenu = static fn (string $link): string => '<style>.menu{display:flex;list-style:none}.row{display:flex}.link{' . $link . '}.sub{position:absolute;display:none}</style><nav><ul class="menu"><li><div class="row"><a class="link" href="/work/" aria-haspopup="true">Work</a></div><ul class="sub"><li><a href="/a/">Alpha</a></li><li><a href="/b/">Beta</a></li></ul></li><li><div class="row"><a class="link" href="/contact/">Contact</a></div></li></ul></nav>';
$button = '/>button\.wp-block-navigation-item__content\{[^{}]*width:stretch\}/';
[$blocks, $css] = $compile($submenu('flex-grow:1'));
$assert(str_contains($blocks, 'wp:navigation-submenu') && 1 === preg_match($button, $css), 'the button the editor renders for a submenu parent fills the item its link fills', $blocks . $css);
[, $css] = $compile($submenu('padding:4px'));
$assert(0 === preg_match($button, $css), 'a link that keeps to its text is not widened', $css);

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failed, ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'OK: ' . $passes . ' passed' . PHP_EOL;
