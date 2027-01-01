<?php
declare(strict_types=1);

// An image whose devices load files of their own is not always an Image block:
// it can stand in a line of text, a button or a media-text block. Every host has
// to offer the phone its file, and none may show the compiler's own note.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\InlineImageSourcesRuntime;

function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
function add_filter(string $name, callable $callback, int $priority, int $arguments): void { $GLOBALS['filters'][$name] = $callback; }
$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) throw new RuntimeException($message);
};
$compile = static function (string $html, string $css = ''): array {
    $pixel = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => '<!doctype html><html><head><title>Bakery</title><style>' . $css . '</style></head><body><main><h1>Bakery</h1>' . $html . '</main></body></html>', 'cake.png' => $pixel, 'cake-phone.png' => $pixel . ' ', 'menu.pdf' => '%PDF-1.4' ) ));

    return array( $result->toArray()['serialized_blocks'], (string) json_encode($result->toWordPressSitePlanView(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) );
};
$offered = static fn (string $image): string => '<picture data-blocks-engine-capture-device-sources="" style="display:contents"><source media="(max-width:320px)" srcset="cake-phone.png">' . $image . '</picture>';
$menu = '<img alt="Menu" src="cake.png" style="width:200px;height:100px;object-fit:contain">';
$plan = str_replace('Menu', 'Plan', $menu);

// Pictures alone are no file name. Each is an image the owner can replace.
[$markup] = $compile('<div><a href="menu.pdf" target="_blank"><span>' . $offered($menu) . '</span><span>' . $plan . '</span></a></div>');
$assert(! str_contains($markup, 'wp:file') && 2 === substr_count($markup, '<!-- wp:image ') && 2 === substr_count($markup, '<a href="menu.pdf" target="_blank">'), 'both pictures are images that link to the file: ' . $markup);
$assert(str_contains($markup, '"sources":[{"media":"(max-width:320px)","srcset":"cake-phone.png"}]'), 'the phone keeps its file: ' . $markup);
[$named] = $compile('<div><a href="menu.pdf">' . $offered($menu) . ' Our menu</a></div>');
$assert(str_contains($named, '<!-- wp:file '), 'a link with a name stays a file');
[$download] = $compile('<div><a href="menu.pdf" download><span>' . $menu . '</span><span>' . $plan . '</span></a></div>');
$assert(str_contains($download, '"showDownloadButton":true'), 'a download link stays a file');

eval(InlineImageSourcesRuntime::source());
$hosts = array(
    'file name' => '<div><a href="menu.pdf">%s Our menu</a></div>',
    'paragraph' => '<p>Text %s more</p>',
    'heading' => '<h2>Title %s</h2>',
    'button' => '<form action="/order"><button>%s Order</button></form>',
    'caption' => '<figure>' . $plan . '<figcaption>By %s</figcaption></figure>',
    'quote' => '<blockquote><p>Good %s</p></blockquote>',
    'summary' => '<details><summary>%s More</summary><p>Hidden</p></details>',
    'menu' => '<nav><a href="/">%s Home</a><a href="/about">About</a></nav>',
    'media and text' => '<div style="display:flex"><div>%s</div><div><h2>Cake</h2><p>Fresh</p></div></div>',
);
foreach ( $hosts as $host => $html ) {
    [$markup, $plan_view] = $compile(sprintf($html, $offered($menu)));
    $assert(! str_contains($markup . $plan_view, 'device-image-sources'), $host . ': no note of the compiler ships: ' . $markup);
    $assert(1 === preg_match_all('~<!-- wp:([a-z/-]+) (\{(?:(?!-->).)*"blocksEngineInlineImageSources"(?:(?!-->).)*\}) /?-->~', $markup, $blocks), $host . ': one block keeps the sources: ' . $markup);
    $assert(1 === preg_match('~"blocksEngineInlineImageSources":\[\{"src":"\{\{wordpress-site-plan:asset:[^}]+\}\}","sources":\[\{"media":"\(max-width:320px\)","srcset":"\{\{wordpress-site-plan:asset:~', stripslashes($plan_view)), $host . ': both files are theme assets');
    $attrs = json_decode($blocks[2][0], true);
    $rendered = ($GLOBALS['filters']['render_block'])('<p>' . $menu . $menu . '<picture><source srcset="other.png">' . $menu . '</picture></p>', array( 'attrs' => $attrs ));
    $assert(2 === substr_count($rendered, '<picture style="display:contents"><source media="(max-width:320px)" srcset="cake-phone.png">' . $menu . '</picture>') && 3 === substr_count($rendered, '<picture'), $host . ': the theme offers the phone its file: ' . $rendered);
    $replaced = '<p>' . str_replace('cake.png', 'tart.png', $menu) . '</p>';
    $assert($replaced === ($GLOBALS['filters']['render_block'])($replaced, array( 'attrs' => $attrs )), $host . ': a replaced image is the same on every device');
}

// Two images that show one file to desktops and differ on phones, in a block that kept only the file.
[$ambiguous] = $compile('<div style="display:flex"><div>' . $offered($menu) . '</div><div><h2>Cake</h2><p>Fresh</p></div></div><p>Also ' . $plan . ' here</p>');
$assert(1 !== preg_match('~<!-- wp:paragraph \{(?:(?!-->).)*blocksEngineInlineImageSources~', $ambiguous), 'an image without a file of its own gets none: ' . $ambiguous);

// A rule for the image's place still reaches it once it stands in the picture.
[, $plan_view] = $compile('<p class="line">Text ' . $offered('<img alt="Menu" src="cake.png">') . ' more</p>', '.line > img{width:40px}');
$assert(str_contains($plan_view, '.line>:where(picture)>img'), 'the rule for a child image reaches it in its picture');
echo "Images in text, buttons and media blocks offer each device its file.\n";
