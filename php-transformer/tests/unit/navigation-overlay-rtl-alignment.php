<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// `flex-end` is the left edge on a right-to-left page, so an open menu whose
// source aligns right needs `flex-start` there.
$row = '<button type="button" class="open" aria-label="Menu" aria-controls="m" aria-expanded="false"><i>=</i></button><div class="brand"><a href="/">Brand name</a></div><div class="menu" id="m"><nav aria-label="Main"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></div>';
$css = '.row{display:flex;justify-content:space-between}.open{display:none}.menu ul{display:flex}@media(max-width:1024px){.open{display:block}.menu{position:fixed;inset:80px 0 0 0;visibility:hidden;background:#292930;%s}.menu.is-open{visibility:visible}.menu ul{display:block}}';
$column = 'display:flex;flex-direction:column;align-items:';

// Direction, panel CSS, expected cross-axis and text alignment.
$cases = array(
    array('dir="ltr"', 'text-align:right', 'flex-end', 'right'),
    array('dir="ltr"', 'text-align:left', 'flex-start', 'left'),
    array('dir="rtl"', 'text-align:right', 'flex-start', 'right'),
    array('dir="rtl"', 'text-align:left', 'flex-end', 'left'),
    array('dir="rtl"', 'text-align:start', 'flex-start', 'right'),
    array('dir="rtl"', $column . 'flex-end', 'flex-end', 'left'),
    array('dir="rtl"', 'text-align:center', 'center', 'center'),
    array('lang="ar"', 'text-align:right}body{direction:rtl', 'flex-start', 'right'),
);

$failures = array();
foreach ( $cases as [$direction, $panel, $items, $text] ) {
    $html = '<!doctype html><html ' . $direction . '><head><style>' . sprintf($css, $panel) . '</style></head><body><header><div class="row">' . $row . '</div></header><script>document.querySelector(".open").addEventListener("click",()=>document.querySelector(".menu").classList.toggle("is-open"))</script></body></html>';
    $result = json_encode((new HtmlTransformer())->transform($html)->toArray(), JSON_UNESCAPED_SLASHES);
    $expected = '.wp-block-navigation__submenu-container{align-items:' . $items . '!important;text-align:' . $text . '!important}';
    if ( ! str_contains($result, $expected) ) {
        preg_match('/submenu-container\{align-items:[^}]*\}/', $result, $found);
        $failures[] = $direction . ' ' . $panel . ': expected ' . $expected . ', got ' . ($found[0] ?? 'none');
    }
}

foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
if ( array() !== $failures ) {
    exit(1);
}
echo "navigation overlay rtl alignment passed\n";
