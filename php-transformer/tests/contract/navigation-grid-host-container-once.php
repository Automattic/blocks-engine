<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A footer menu whose own class makes it a centered two-column link grid.
// Core copies the block's className onto the inner container list, so the
// source grid matches both the <nav> and the <ul>. The links must be laid out
// once: the container holds the source grid and fills the nav, so it renders
// the source's grid width, tracks and item widths (#7980: 276px of 127px items
// with the reporter's fonts; measured against the source here, since the width
// follows the installed font).
$source = '<style>
.wrap{width:348px}
.top{display:grid;gap:24px}
.links{grid-column:1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));justify-self:center;gap:0 22px;max-width:100%}
.links a{display:flex;min-height:44px;font-size:14px}
</style>
<footer><div class="wrap"><div class="top">
  <p>Indoor digital advertising.</p>
  <nav class="links" aria-label="Footer navigation"><a href="/a/">Advertise with us</a><a href="/b/">Host a screen</a><a href="/c/">Get in touch</a><a href="/privacy/">Privacy notice</a></nav>
</div></div></footer>';
// Navigation is dynamic: materialize Core's render, which puts the block's
// className on both the wrapper and the container (get_inner_blocks_html()).
// get_block_wrapper_attributes() also gives the container the block's
// generated `wp-block-navigation` class, after the className (#7988).
$materialize = static function (string $source): array {
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
    $markup = (string) preg_replace_callback('/<!-- wp:navigation (\{.*?\}) -->/', static function (array $m): string {
        $class = (string) (json_decode($m[1], true)['className'] ?? '');
        return '<nav class="wp-block-navigation is-layout-flex ' . $class . '"><ul class="wp-block-navigation__container ' . $class . ' wp-block-navigation">';
    }, $result['serialized_blocks']);
    $markup = str_replace('<!-- /wp:navigation -->', '</ul></nav>', $markup);
    $markup = (string) preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $m): string {
        $attrs = json_decode($m[1], true);
        return '<li class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="' . $attrs['url'] . '"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a></li>';
    }, $markup);
    return array($css, $markup);
};
[$css, $markup] = $materialize($source);

// The reduced footer of #7992: each source link is a grid item that fills
// its track and centers its own label. Core makes the <li> the grid item and
// lays the link out as a flex item inside it; the link must still fill the
// cell, so every label starts where the source's does.
$centeredSource = '<style>
.links{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 22px;width:276px}
.links a{display:flex;justify-content:center;align-items:center;text-align:center;min-height:44px;font-size:14px}
</style>
<footer><nav class="links" aria-label="Footer navigation">
  <a href="/advertise">Advertise with VCS</a><a href="/host">Host a screen</a>
  <a href="/contact">Get in touch</a><a href="/privacy">Privacy notice</a>
</nav></footer>';
[$centeredCss, $centeredMarkup] = $materialize($centeredSource);

// A content list elsewhere on the page shares the menu's grid class. The menu
// was not built from it, so its links are still laid out once.
$peerSource = str_replace('<footer>', '<ul class="links notes"><li>Wool</li><li>Felt</li></ul><footer>', $source);
[$peerCss, $peerMarkup] = $materialize($peerSource);

// Core's navigation and flex-layout rules for this surface.
$core = '.is-layout-flex{display:flex;flex-wrap:wrap;align-items:center}'
    . '.wp-block-navigation{position:relative;--navigation-layout-direction:row;--navigation-layout-wrap:wrap;--navigation-layout-justify:flex-start;--navigation-layout-align:center}'
    . '.wp-block-navigation ul{margin-bottom:0;margin-left:0;margin-top:0;padding-left:0}.wp-block-navigation ul,.wp-block-navigation ul li{list-style:none}'
    . '.wp-block-navigation .wp-block-navigation-item{align-items:center;display:flex;position:relative}'
    . '.wp-block-navigation .wp-block-navigation-item__content{display:block}'
    . '.wp-block-navigation,.wp-block-navigation__container{align-items:var(--navigation-layout-align,initial);display:flex;flex-direction:var(--navigation-layout-direction,initial);flex-wrap:var(--navigation-layout-wrap,wrap);justify-content:var(--navigation-layout-justify,initial)}';

$dir = sys_get_temp_dir() . '/navigation-grid-host-' . bin2hex(random_bytes(6));
mkdir($dir);
$chrome = HeadlessChrome::find(true);
$measure = static function (string $html, string $listSelector) use ($dir, $chrome): string {
    $file = $dir . '/' . bin2hex(random_bytes(4)) . '.html';
    file_put_contents($file, $html . '<script>const r=e=>Math.round(e.getBoundingClientRect().width*2)/2;const list=document.querySelector(' . json_encode($listSelector) . ');'
        . 'const nav=list.closest("nav");const x=list.getBoundingClientRect().left;'
        . 'const label=a=>{const g=document.createRange();g.selectNodeContents(a);return Math.round(g.getBoundingClientRect().left-x)};'
        . 'document.body.dataset.geometry=[r(nav),r(list),getComputedStyle(list).gridTemplateColumns,...[...list.children].map(r),...[...list.querySelectorAll("a")].map(label)].join("|")</script>');
    $output = (string) shell_exec(HeadlessChrome::command($chrome)
        . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
        . ' --window-size=390,800 --dump-dom --virtual-time-budget=1000 '
        . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    if (!preg_match('/data-geometry="([^"]*)"/', $output, $match)) {
        throw new RuntimeException('The navigation grid geometry was not measured: ' . $output);
    }
    return $match[1];
};
try {
    // nav width | links grid width | its tracks | item widths
    $expected = $measure('<!doctype html><html><head><style>body{margin:0}</style></head><body>' . $source, 'nav.links');
    $actual = $measure('<!doctype html><html><head><style>body{margin:0}' . $core . '</style><style>' . $css . '</style></head><body>' . $markup, 'ul.wp-block-navigation__container');
    if (!preg_match('/^([\d.]+)\|\1\|[\d.]+px [\d.]+px\|/', $expected)) {
        throw new RuntimeException('The source must render one centered two-column grid: ' . $expected);
    }
    if ($expected !== $actual) {
        throw new RuntimeException('The links grid must be laid out once (nav|grid|tracks|items|labels): expected ' . $expected . ', got ' . $actual);
    }
    $expected = $measure('<!doctype html><html><head><style>body{margin:0}</style></head><body>' . $peerSource, 'nav.links');
    $actual = $measure('<!doctype html><html><head><style>body{margin:0}' . $core . '</style><style>' . $peerCss . '</style></head><body>' . $peerMarkup, 'ul.wp-block-navigation__container');
    if ($expected !== $actual) {
        throw new RuntimeException('A content list sharing the grid class must not double the menu grid (nav|grid|tracks|items|labels): expected ' . $expected . ', got ' . $actual);
    }
    $expected = $measure('<!doctype html><html><head><style>body{margin:0}</style></head><body>' . $centeredSource, 'nav.links');
    $actual = $measure('<!doctype html><html><head><style>body{margin:0}' . $core . '</style><style>' . $centeredCss . '</style></head><body>' . $centeredMarkup, 'ul.wp-block-navigation__container');
    if (!preg_match('/^276\|276\|127px 127px\|/', $expected)) {
        throw new RuntimeException('The centered source must render two 127px tracks: ' . $expected);
    }
    if ($expected !== $actual) {
        throw new RuntimeException('Each link must fill its cell and center its label (nav|grid|tracks|items|labels): expected ' . $expected . ', got ' . $actual);
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "navigation-grid-host-container-once: ok\n";
