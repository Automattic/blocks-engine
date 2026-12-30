<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Core's open button renders inside the navigation, which keeps the panel's
// place in the document. Below the collapse boundary `order` gives the button
// the dropped toggle's place among its flex siblings.
$toggle = '<button type="button" class="open" aria-label="Menu" aria-controls="m" aria-expanded="false"><i>=</i></button>';
$brand = '<div class="brand"><a href="/">Brand name</a></div>';
$cart = '<div class="cart"><a href="/cart">Cart</a></div>';
$search = '<button type="button" class="search">S</button>';
$list = '<nav aria-label="Main"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav>';
$panel = '<div class="menu" id="m">' . $list . '</div>';
$panelWithCta = '<div class="menu" id="m">' . $list . '<a class="cta" href="/call">Call</a></div>';

$hidden = '.menu{position:fixed;inset:80px 0 0 0;visibility:hidden;opacity:0}.menu.is-open{visibility:visible;opacity:1}';
$offscreen = '.menu{position:fixed;inset:80px 0 0 0;transform:translateX(-100%)}.menu.is-open{transform:none}';
$undisplayed = '.menu{display:none}.menu.is-open{display:block}';

$host = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation.HOST';
$group = '.wp-block-group:has(> ' . $host . ':only-child)';
$sharedGroup = '.wp-block-group:has(> ' . $host . ')';
$outerGroup = '.wp-block-group:has(> .wp-block-group:only-child > ' . $host . ':only-child)';
$follows = '{reading-flow:flex-visual}';

// Row content, collapsed CSS, rules expected below the boundary (none: the
// open button is in place already, so nothing may be emitted).
$cases = array(
    'toggle before the brand, hidden fixed panel after it' => array($toggle . $brand . $panel . $search, $hidden, array($host . ',' . $group . '{order:-1!important}', $group . '{display:contents!important}', $follows)),
    'panel closed with display:none' => array($toggle . $brand . $panel . $search, $undisplayed, array($group . '{order:-1!important}')),
    'panel parked outside the viewport' => array($toggle . $brand . $panel . $search, $offscreen, array($group . '{order:-1!important}', $group . '{display:contents!important}')),
    'fixed panel with content beside the menu' => array($toggle . $brand . $panelWithCta . $search, $hidden, array($sharedGroup . '{order:-1!important}', $sharedGroup . '{display:contents!important}', $sharedGroup . '>:not(' . $host . '):not(:has(' . $host . ')){display:none!important}')),
    'panel inside a group that is the flex item' => array($toggle . $brand . '<div class="wrap">' . $panel . '</div>' . $search, $hidden, array($host . ',' . $group . ',' . $outerGroup . '{order:-1!important}')),
    'toggle after everything' => array($brand . $panel . $cart . $toggle, $hidden, array($group . '{order:1!important}')),
    'toggle between siblings, panel after them' => array($brand . $toggle . $cart . $panel . $search, $hidden, array($group . '{order:-1!important}', ':has(~ * + ' . $host . ')', ':has(~ * + .wp-block-group > ' . $host . ':only-child)')),
    'toggle between siblings, panel before them' => array($brand . $panel . $cart . $toggle . $search, $hidden, array($group . '{order:1!important}', $group . ' + * ~ *')),
    'authored order on a sibling that stays in front' => array($search . $toggle . $brand . $panel, $hidden . '.search{order:-3}', array($group . '{order:-1!important}')),

    'toggle follows the brand' => array($brand . $toggle . $panel . $search, $hidden, array()),
    'toggle directly after the panel' => array($brand . $panel . $toggle . $search, $hidden, array()),
    'only out-of-flow content between toggle and panel' => array($brand . $toggle . '<a class="skip" href="#x">Skip</a>' . $panel . $search, $hidden . '.skip{position:absolute;left:-9999px}', array()),
    'authored order already puts the brand first' => array($toggle . $brand . $panel . $search, $hidden . '.brand{order:-1}', array()),
    'authored toggle order is carried as before' => array($brand . $toggle . $panel . $search, $hidden . '.open{order:-1}', array()),
    'row that is not flex' => array($toggle . $brand . $panel . $search, $hidden . '.row{display:block}', array()),
);

$failures = array();
foreach ( $cases as $name => [$row, $collapsed, $expected] ) {
    $rules = array();
    foreach ( array('ltr', 'rtl') as $direction ) {
        $label = $name . ' (' . $direction . ')';
        $html = '<!doctype html><html dir="' . $direction . '"><head><style>.row{display:flex;justify-content:space-between;align-items:center}.open{display:none;width:45px;height:45px}.menu ul{display:flex}'
            . '@media(max-width:1024px){.open{display:block}' . $collapsed . '}</style></head><body><header><div class="row">' . $row . '</div></header>'
            . '<script>document.querySelector(".open").addEventListener("click",()=>document.querySelector(".menu").classList.toggle("is-open"))</script></body></html>';
        $result = (new HtmlTransformer())->transform($html, array())->toArray();
        $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));
        $markup = (string) ($result['serialized_blocks'] ?? '');
        if ( 1 !== preg_match('/<!-- wp:navigation [^\n]*?(blocks-engine-native-navigation-toggle-[a-f0-9]{12})/', $markup, $marker) ) {
            $failures[] = $label . ': the toggle must be replaced by a native navigation';
            continue;
        }
        if ( 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? null) ) {
            $failures[] = $label . ': the header must stay editor-valid';
        }
        $css = str_replace($marker[1], 'HOST', $css);
        // The generated rules for this host, by the media block that holds them.
        preg_match_all('/@media\(([^{]*)\)\{((?:[^{}]*\{[^{}]*\})*)\}/', $css, $blocks, PREG_SET_ORDER);
        $below = '';
        foreach ( $blocks as $block ) {
            if ( 'max-width:1024px' === $block[1] && str_contains($block[2], $host) ) {
                $below .= $block[2];
            }
        }
        $rules[$direction] = $below;
        foreach ( $expected as $rule ) {
            if ( ! str_contains($below, $rule) ) {
                $failures[] = $label . ': expected below the boundary: ' . $rule;
            }
        }
        $emitted = str_contains($below, ':only-child') || str_contains($below, 'reading-flow') || 1 === preg_match('/:has\([^{}]*\{order:/', $below);
        if ( array() === $expected && $emitted ) {
            $failures[] = $label . ': nothing may be emitted for a row that is already right';
        }
        if ( str_contains(str_replace($below, '', $css), 'reading-flow') || 1 === preg_match('/HOST[^{}]*\{[^{}]*\border:/', str_replace($below, '', $css)) ) {
            $failures[] = $label . ': the row must not be reordered above the boundary';
        }
    }
    if ( ($rules['ltr'] ?? '') !== ($rules['rtl'] ?? '') ) {
        $failures[] = $name . ': the place is logical, so both directions take the same rules';
    }
}

foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
if ( array() !== $failures ) {
    exit(1);
}
echo "navigation toggle row order passed\n";
