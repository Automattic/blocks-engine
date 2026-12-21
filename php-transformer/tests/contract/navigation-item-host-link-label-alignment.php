<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// The reduced Wild Ember header (#8812): a flex row of links, each link a
// 48px-tall inline-flex box that centers its own label. Core puts the link's
// classes on its <li>, so the <li> is the link's box and centers the anchor.
// Stretching the anchor across that <li> would pin its label to the top,
// 12px above the source.
$source = '<style>
.row{display:flex;align-items:center;gap:16px;line-height:24px;font-size:16px}
.lnk{display:inline-flex;align-items:center;min-height:48px;padding:0 4px}
</style>
<header><nav aria-label="Main navigation" class="row"><a class="lnk" href="/shop/">Shop</a><a class="lnk" href="/story/">Our Story</a><a class="lnk" href="/events/">Events</a></nav></header>';

$result = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
// Materialize Core's render: the block's className lands on both the <nav>
// and its container, and each link's className on its <li>.
$markup = (string) preg_replace_callback('/<!-- wp:navigation (\{.*?\}) -->/', static function (array $m): string {
    $class = (string) (json_decode($m[1], true)['className'] ?? '');
    return '<nav class="wp-block-navigation is-layout-flex ' . $class . '"><ul class="wp-block-navigation__container ' . $class . ' wp-block-navigation">';
}, $result['serialized_blocks']);
$markup = str_replace('<!-- /wp:navigation -->', '</ul></nav>', $markup);
$markup = (string) preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $m): string {
    $attrs = json_decode($m[1], true);
    return '<li class="wp-block-navigation-item wp-block-navigation-link ' . ($attrs['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="' . $attrs['url'] . '"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a></li>';
}, $markup);
if (!str_contains($markup, 'lnk')) {
    throw new RuntimeException('The links must convert to navigation links carrying their class: ' . $result['serialized_blocks']);
}

// Core's navigation and flex-layout rules for this surface.
$core = '.is-layout-flex{display:flex;flex-wrap:wrap;align-items:center}'
    . '.wp-block-navigation{position:relative;--navigation-layout-direction:row;--navigation-layout-wrap:wrap;--navigation-layout-justify:flex-start;--navigation-layout-align:center}'
    . '.wp-block-navigation ul{margin-bottom:0;margin-left:0;margin-top:0;padding-left:0}.wp-block-navigation ul,.wp-block-navigation ul li{list-style:none}'
    . '.wp-block-navigation .wp-block-navigation-item{align-items:center;display:flex;position:relative}'
    . '.wp-block-navigation .wp-block-navigation-item__content{display:block}'
    . '.wp-block-navigation,.wp-block-navigation__container{align-items:var(--navigation-layout-align,initial);display:flex;flex-direction:var(--navigation-layout-direction,initial);flex-wrap:var(--navigation-layout-wrap,wrap);justify-content:var(--navigation-layout-justify,initial)}';

$dir = sys_get_temp_dir() . '/navigation-item-host-label-' . bin2hex(random_bytes(6));
mkdir($dir);
$chrome = HeadlessChrome::find(true);
// Each label's offset from the top of the nav, and from its link's start.
$measure = static function (string $html) use ($dir, $chrome): string {
    $file = $dir . '/' . bin2hex(random_bytes(4)) . '.html';
    file_put_contents($file, '<!doctype html><html><head><style>body{margin:0}</style></head><body>' . $html . '<script>const nav=document.querySelector("nav").getBoundingClientRect();'
        . 'const label=e=>{const g=document.createRange();g.selectNodeContents(e);const b=g.getBoundingClientRect();return Math.round(b.top-nav.top)+","+Math.round(b.left-nav.left)};'
        . 'document.body.dataset.geometry=[Math.round(nav.height),...[...document.querySelectorAll("nav a")].map(label)].join("|")</script></body></html>');
    $output = (string) shell_exec(HeadlessChrome::command($chrome)
        . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
        . ' --window-size=800,400 --dump-dom --virtual-time-budget=1000 '
        . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    if (!preg_match('/data-geometry="([^"]*)"/', $output, $match)) {
        throw new RuntimeException('The navigation label geometry was not measured: ' . $output);
    }
    return $match[1];
};
try {
    $expected = $measure($source);
    $actual = $measure('<style>' . $core . '</style><style>' . $css . '</style>' . $markup);
    if (!preg_match('/^48\|1\d,/', $expected)) {
        throw new RuntimeException('The source must center each label in a 48px link: ' . $expected);
    }
    if ($expected !== $actual) {
        throw new RuntimeException('Each link item must center its label as the source link did (nav height|label top,left): expected ' . $expected . ', got ' . $actual);
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "navigation-item-host-link-label-alignment: ok\n";
