<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/*
 * A button that holds only an icon saves the icon as a bare image in the
 * link. The boxes that sized and centred the icon in the source are gone, so
 * the image states the size it inherited from them and the link centres it.
 */

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

/** @return array{markup: string, css: string, image: string, link: string} */
$convert = static function (string $css, string $label): array {
    $html = '<!doctype html><html><head><style>.host{width:38px;height:38px}'
        . '.badge{display:block;width:100%;height:100%;border-radius:50%;background:#fff}' . $css
        . '</style></head><body><main><div class="host"><a class="badge" href="https://example.com/">' . $label . '</a></div></main></body></html>';
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $sheet = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') ) {
            $sheet .= (string) ($asset['content'] ?? '');
        }
    }
    // Every rule of the image's own carrier, and of the button's alignment marker.
    $rules = static function (string $prefix) use ($markup, $sheet): string {
        if ( 1 !== preg_match('/' . $prefix . '-[a-f0-9]+/', $markup, $class) ) {
            return '';
        }
        preg_match_all('/(?:@media[^{}]*\{)?[^{}]*' . $class[0] . '[^{}]*\{[^{}]*\}/', $sheet, $matches);

        return implode("\n", $matches[0]);
    };

    return array( 'markup' => $markup, 'css' => $sheet, 'image' => $rules('be-inline-geometry'), 'link' => $rules('blocks-engine-button-label-align') );
};

$svg = '<svg viewBox="0 0 16 16" width="16" height="16"><path d="M4 0h8v16H4z"/></svg>';
$label = '<span class="box"><span class="icon"><span>' . $svg . '</span></span></span>';
$box = '.box{display:flex;width:100%;height:100%;align-items:center;justify-content:center}';

$inherited = $convert($box . '.icon{width:16px;height:50px}.icon>span,.icon svg{display:flex;width:inherit;height:inherit}', $label);
$assert(str_contains($inherited['markup'], '<!-- wp:button '), 'an icon-only link stays a core button');
$assert(str_contains($inherited['image'], 'width:16px') && str_contains($inherited['image'], 'height:50px'), 'an icon that inherits its size keeps the size of the dropped box: ' . $inherited['image']);
$assert(! str_contains($inherited['image'], 'inherit'), 'the image does not inherit the size of the link');
$assert(str_contains($inherited['link'], 'display:flex') && str_contains($inherited['link'], 'justify-content:center') && str_contains($inherited['link'], 'align-items:center'), 'the link centres the icon as the dropped flex box did: ' . $inherited['link']);

$unsized = $convert($box . '.icon{width:16px}.icon svg{width:inherit;height:inherit}', '<span class="box"><span class="icon">' . $svg . '</span></span>');
$assert(str_contains($unsized['image'], 'width:16px') && str_contains($unsized['image'], 'height:auto'), 'an axis the box leaves automatic stays automatic: ' . $unsized['image']);

$responsive = $convert($box . '.icon{width:16px;height:16px}.icon svg{width:inherit;height:inherit}@media (min-width:800px){.icon{width:24px;height:24px}}', '<span class="box"><span class="icon">' . $svg . '</span></span>');
$assert(1 === preg_match('/@media[^{]*min-width:\s*800px[^{]*\{[^{}]*\{[^{}]*width:24px/', $responsive['image']), 'the icon follows the box size a media query sets: ' . $responsive['image']);

$grid = $convert('.box{display:grid;width:100%;height:100%;place-items:center}.icon svg{width:16px;height:16px}', $label);
$assert(str_contains($grid['link'], 'display:grid') && str_contains($grid['link'], 'place-items:center'), 'a grid box centres the icon too: ' . $grid['link']);

$short = $convert('.box{display:flex;width:100%;align-items:center;justify-content:center}.icon svg{width:16px;height:16px}', $label);
$assert(str_contains($short['link'], 'justify-content:center') && ! str_contains($short['link'], 'align-items:center'), 'a box as tall as its icon centres it only sideways: ' . $short['link']);

$plain = $convert('.icon svg{width:16px;height:16px}', $label);
$assert('' === $plain['link'], 'boxes that align nothing add no rule: ' . $plain['link']);

if ( 0 < $failures ) {
    exit(1);
}
echo "Icon-only button icon box contract passed.\n";
