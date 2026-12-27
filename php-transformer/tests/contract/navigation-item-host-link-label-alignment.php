<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A flex row of links, each link a
// 48px-tall inline-flex box that centers its own label. Core puts the link's
// classes on its <li>, so the <li> is the link's box and centers the anchor.
// Stretching the anchor across that <li> would pin its label to the top,
// 12px above the source.
$source = '<style>
.row{display:flex;align-items:center;gap:16px;line-height:24px;font-size:16px}
.lnk{display:inline-flex;align-items:center;min-height:48px;padding:0 4px}
</style>
<header><nav aria-label="Main navigation" class="row"><a class="lnk" href="/shop/">Shop</a><a class="lnk" href="/story/">Our Story</a><a class="lnk" href="/events/">Events</a></nav></header>';

$render = static function (array $result): string {
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
    // Materialize Core's render: the block's className lands on both the <nav>
    // and its container, and each link's className on its <li>.
    $markup = (string) preg_replace_callback('/<!-- wp:navigation (\{.*?\}) -->/', static function (array $m): string {
        $attrs = json_decode($m[1], true);
        $class = (string) ($attrs['className'] ?? '');
        $justify = isset($attrs['layout']['justifyContent']) ? ' items-justified-' . $attrs['layout']['justifyContent'] : '';
        $gap = isset($attrs['style']['spacing']['blockGap']) ? ' style="gap:' . $attrs['style']['spacing']['blockGap'] . '"' : '';
        return '<nav class="wp-block-navigation is-layout-flex ' . $class . $justify . '"' . $gap . '><ul class="wp-block-navigation__container ' . $class . $justify . ' wp-block-navigation">';
    }, $result['serialized_blocks']);
    $markup = str_replace('<!-- /wp:navigation -->', '</ul></nav>', $markup);
    $markup = (string) preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $m): string {
        $attrs = json_decode($m[1], true);
        return '<li class="wp-block-navigation-item wp-block-navigation-link ' . ($attrs['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="' . $attrs['url'] . '"><span class="wp-block-navigation-item__label">' . $attrs['label'] . '</span></a></li>';
    }, $markup);
    return '<style>' . $css . '</style>' . $markup;
};
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = $render($result);
if (!str_contains($markup, 'wp-block-navigation-link lnk')) {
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
$measure = static function (string $html, bool $horizontal = false) use ($dir, $chrome): string {
    $file = $dir . '/' . bin2hex(random_bytes(4)) . '.html';
    file_put_contents($file, '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0}</style></head><body>' . $html . '<script>const nav=document.querySelector("nav").getBoundingClientRect();'
        . 'const label=e=>{const g=document.createRange();g.selectNodeContents(e);const b=g.getBoundingClientRect();return Math.round(b.top-nav.top)+","+Math.round(b.left-nav.left)};'
        . ($horizontal
            ? 'const edges=b=>[b.left,b.right].map(x=>Math.round(x-nav.left)).join(",");const link=a=>{const range=document.createRange();range.selectNodeContents(a);return edges(a.getBoundingClientRect())+":"+edges(range.getBoundingClientRect())};'
                . 'document.body.dataset.geometry=[Math.round(nav.width),...[...document.querySelectorAll("nav a")].map(link)].join("|")'
            : 'document.body.dataset.geometry=[Math.round(nav.height),...[...document.querySelectorAll("nav a")].map(label)].join("|")')
        . '</script></body></html>');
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
    $actual = $measure('<style>' . $core . '</style>' . $markup);
    if (!preg_match('/^48\|1\d,/', $expected)) {
        throw new RuntimeException('The source must center each label in a 48px link: ' . $expected);
    }
    if ($expected !== $actual) {
        throw new RuntimeException('Each link item must center its label as the source link did (nav height|label top,left): expected ' . $expected . ', got ' . $actual);
    }
    $pager = '<style>body{margin:0;font:18px/1.6 serif}.pager{width:700px;margin:0 auto}'
        . '.pager .newer,.pager .older{display:inline-block;width:50%;box-sizing:border-box;vertical-align:top}'
        . '.pager .older{text-align:right;padding-left:18px}.pager a{display:block}</style>'
        . '<main><nav class="pager"><div class="newer"><a href="/a/"><span class="label">Previous</span><span>A short title</span></a></div>'
        . '<div class="older"><a href="/b/"><span class="label">Next</span><span>Success Story – New Hope in Old Places</span></a></div></nav></main>';
    $single = '<style>body{margin:0;font:18px/1.6 serif}.cell{text-align:right}.pager{width:700px;margin:0 auto}.pager a{display:block}</style>'
        . '<main><div class="cell"><nav class="pager"><a href="/b/">Next</a></nav></div></main>';
    $coreStyle = '<style>' . $core . file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css') . ':where(.is-layout-flex){gap:24px}</style>';
    foreach (array(
        'two-cell pager' => array($pager, 2, '/^700\|0,350:0,\d+\|368,700:\d+,700$/'),
        'right-aligned block link' => array($single, 1, '/^700\|0,700:\d+,700$/'),
        'centered block link in a wrapped cell' => array(str_replace(
            array('.cell{text-align:right}', '<div class="cell"><nav class="pager"><a href="/b/">Next</a></nav></div>'),
            array('.cell{text-align:center}', '<nav class="pager"><div class="cell"><a href="/b/">Next</a></div></nav>'),
            $single
        ), 1, '/^700\|0,700:3\d\d,3\d\d$/'),
        'right-aligned inline-block link' => array(str_replace('display:block', 'display:inline-block', $single), 1, '/^700\|\d+,700:\d+,700$/'),
    ) as $case => [$html, $count, $geometry]) {
        $result = (new HtmlTransformer())->transform($html)->toArray();
        if (1 !== substr_count($result['serialized_blocks'], '<!-- wp:navigation ') || $count !== substr_count($result['serialized_blocks'], '<!-- wp:navigation-link ')) {
            throw new RuntimeException($case . ': expected editable navigation links');
        }
        if ('right-aligned inline-block link' === $case) {
            // Snapshot the trunk markup and CSS, including inherited justification.
            $bytes = serialize(array($result['serialized_blocks'], array_column($result['assets'], 'content')));
            if ('6b9cef8fc7130af063a22aa2653a54b975ed34c6b7211dafbc7e8b1eb3d221fc' !== hash('sha256', $bytes)) {
                throw new RuntimeException('Inherited inline-block packing changed');
            }
        }
        $expected = $measure($html, true);
        $actual = $measure($coreStyle . $render($result), true);
        if (1 !== preg_match($geometry, $expected) || $expected !== $actual) {
            throw new RuntimeException($case . ' (nav width|link edges:text edges): source ' . $expected . ', import ' . $actual);
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "navigation-item-host-link-label-alignment: ok\n";
