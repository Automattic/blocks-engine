<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// On a phone core replaces the menu by an opener. Its icon gets a 48px square.
// A design that opens its menu with a word keeps the size that word and its
// own padding give the button.
$result = (new HtmlTransformer())->transform('<style>header{display:flex;justify-content:space-between}.menu-btn{display:none;border:2px solid #333;background:none;padding:.5rem 1rem}.site-nav ul{display:flex;gap:1rem;list-style:none;margin:0;padding:0}'
    . '@media(max-width:860px){.menu-btn{display:block}.site-nav{display:none;width:100%}.site-nav.open{display:block}.site-nav ul{display:block}}</style>'
    . '<header><a href="/">Museum</a><button class="menu-btn" type="button" aria-expanded="false" aria-controls="nav">Menu</button>'
    . '<nav class="site-nav" id="nav" aria-label="Main"><ul><li><a href="/visit">Visit</a></li><li><a href="/shop">Shop</a></li><li><a href="/news">News</a></li></ul></nav></header>')->toArray();
$blocks = $result['serialized_blocks'];
if (!str_contains($blocks, 'blocks-engine-sidebar-navigation-carrier') || !str_contains($blocks, '"hasIcon":false')) throw new RuntimeException('The case needs a carrier around a word opener: ' . $blocks);
if (1 !== preg_match('/<!-- wp:navigation (\{.*?\}) /', $blocks, $navigation)) throw new RuntimeException('No navigation: ' . $blocks);
$class = json_decode($navigation[1], true, 512, JSON_THROW_ON_ERROR)['className'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$file = sys_get_temp_dir() . '/word-opener-' . bin2hex(random_bytes(6)) . '.html';
$chrome = HeadlessChrome::find(true);
$opener = static fn(string $content): string => '<nav class="wp-block-group site-nav blocks-engine-sidebar-navigation-carrier"><div class="wp-block-navigation ' . $class . '"><button class="wp-block-navigation__responsive-container-open">' . $content . '</button></div></nav>';
try {
    file_put_contents($file, '<!doctype html><style>' . $css . '</style>' . $opener('Menu') . $opener('<svg width="24" height="24"></svg>')
        . '<script>document.body.dataset.sizes=[...document.querySelectorAll("button")].map(b=>{const r=b.getBoundingClientRect();return Math.round(r.width)+"x"+Math.round(r.height)}).join(" ")</script>');
    $page = (string) shell_exec(HeadlessChrome::command($chrome) . ' --window-size=560,800 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    if (1 !== preg_match('/data-sizes="(\d+)x(\d+) (\d+x\d+)"/', $page, $size) || (int) $size[1] < 60 || (int) $size[2] > 46 || '48x48' !== $size[3]) throw new RuntimeException('The word must keep its own size and the icon its square: ' . ($size[0] ?? $page));
} finally {
    @unlink($file);
}
echo "word menu opener size: passed\n";
