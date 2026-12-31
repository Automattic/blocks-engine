<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$tabs = static function (
    string $prefix,
    string $tag,
    bool $hidden,
    bool $boxed,
    bool $declared = false,
    bool $reverse = false,
    string $secondTarget = 'cake',
    bool $wrapped = true
): string {
    $list = '<div role="tablist"' . ($hidden ? ' hidden' : '') . '>'
        . '<button type="button" role="tab" aria-selected="false" aria-controls="' . $prefix . '-tea">Tea</button>'
        . '<button type="button" role="tab" aria-selected="true" aria-controls="' . $prefix . '-' . $secondTarget . '">Cake</button>'
        . '</div>';
    $open = '<' . $tag . ' class="card"' . ($declared ? ' role="tabpanel"' : '');
    $tea = $open . ' id="' . $prefix . '-tea"><p>About Tea.</p></' . $tag . '>';
    $cake = $open . ' id="' . $prefix . '-cake"><p>About Cake.</p></' . $tag . '>';
    $panels = $reverse ? $cake . $tea : $tea . $cake;

    $set = $list . ($boxed ? '<div class="cards">' . $panels . '</div>' : $panels);

    return $wrapped ? '<div class="menu">' . $set . '</div>' : $set;
};

$cases = array();
foreach ( array( 'section', 'div', 'article' ) as $tag ) {
    foreach ( array( false, true ) as $hidden ) {
        foreach ( array( false, true ) as $boxed ) {
            $name = $tag . ($hidden ? ', hidden row' : ', visible row') . ($boxed ? ', boxed' : ', unboxed');
            $cases[$name] = array( $tabs('menu', $tag, $hidden, $boxed), array( 'menu' ) );
        }
    }
}
$drinks = $tabs('drinks', 'section', false, false, wrapped: false);
$desserts = $tabs('desserts', 'article', true, false, wrapped: false);
$declaredDrinks = $tabs('drinks', 'section', false, false, true, wrapped: false);
$declaredDesserts = $tabs('desserts', 'article', true, false, true, true, wrapped: false);
$drinksWithNote = str_replace('</div>', '</div><p>Find the menu below.</p>', $drinks);

$cases += array(
    'issue reproduction: script reveals the row and marks three panels' => array(
        <<<'HTML'
        <h1>Menu</h1>
        <div class="menu"><div role="tablist" hidden><button type="button" role="tab" aria-selected="true" aria-controls="p0">Tea</button><button type="button" role="tab" aria-selected="false" aria-controls="p1">Cake</button><button type="button" role="tab" aria-selected="false" aria-controls="p2">Juice</button></div>
        <section id="p0" class="card"><h2>Tea</h2><p>About Tea.</p></section><section id="p1" class="card"><h2>Cake</h2><p>About Cake.</p></section><section id="p2" class="card"><h2>Juice</h2><p>About Juice.</p></section></div>
        <script>
        const l=document.querySelector('[role=tablist]');l.hidden=false;const t=[...l.children];
        const pick=x=>t.forEach(o=>{o.setAttribute('aria-selected',o===x);const p=document.getElementById(o.getAttribute('aria-controls'));p.setAttribute('role','tabpanel');p.hidden=o!==x});
        t.forEach(x=>x.onclick=()=>pick(x));pick(t[0]);
        </script>
        HTML,
        array( 'menu' ),
        array( 'p0' => 'Tea', 'p1' => 'Cake', 'p2' => 'Juice' ),
        0,
    ),
    'panels in a different order from the buttons' => array( $tabs('menu', 'section', false, false, false, true), array( 'menu' ) ),
    'two independent sets on the same page' => array( $tabs('drinks', 'section', true, false) . $tabs('desserts', 'article', false, true), array( 'drinks', 'desserts' ) ),
    'two adjacent unwrapped sets under one parent' => array(
        str_replace('aria-controls="drinks-tea"', 'aria-controls=" drinks-tea "', $drinks) . "\n" . $desserts,
        array( 'drinks', 'desserts' ),
    ),
    'two unwrapped sets with declared panels in a flow container' => array(
        '<style>section .card { color: red }</style><section><h2>Menu</h2>'
            . $declaredDrinks . $declaredDesserts . '<p>End of menu.</p></section>',
        array( 'drinks', 'desserts' ),
    ),
    'one unwrapped set with content between the row and panels' => array(
        $drinksWithNote,
        array( 'drinks' ),
        null,
        1,
        'blocks-engine-tabs-content-between',
    ),
    'shared parent with a gap in one set' => array(
        $drinksWithNote . $desserts,
        array( 'drinks' ),
        null,
        1,
        'blocks-engine-tabs-content-between',
    ),
    'shared parent with interleaved rows and panels' => array(
        str_replace('</div>', '</div>' . $declaredDesserts, $declaredDrinks),
        array(),
    ),
    'shared parent with a selector that needs the original children' => array(
        '<style>main > .card { color: red }</style>' . $declaredDrinks . $declaredDesserts,
        array( 'drinks' ),
    ),
    'shared layout container' => array(
        '<style>section.menu-grid { display: grid }</style><section class="menu-grid">' . $declaredDrinks . $declaredDesserts . '</section>',
        array( 'drinks' ),
    ),
    'already-declared panels' => array( $tabs('menu', 'section', true, true, true), array( 'menu' ) ),
    'an unresolved target' => array( $tabs('menu', 'section', false, false, false, false, 'missing'), array() ),
    'both tabs name the same panel' => array( $tabs('menu', 'section', false, false, false, false, 'tea'), array() ),
    'a menu opener' => array(
        '<button type="button" aria-controls="nav" aria-expanded="false">Menu</button><nav id="nav"><a href="/home">Home</a></nav>',
        array(),
    ),
    'an answer opener' => array(
        '<button type="button" aria-controls="answer" aria-expanded="false">What is on the menu?</button><div id="answer"><p>Tea and cake.</p></div>',
        array(),
    ),
);

$collectTabs = static function (array $blocks) use (&$collectTabs): array {
    $found = array();
    foreach ( $blocks as $block ) {
        if ( 'core/tabs' === $block['blockName'] ) {
            $found[] = $block;
        }
        array_push($found, ...$collectTabs($block['innerBlocks']));
    }

    return $found;
};

$transformer = new HtmlTransformer();
$runtime = new Runtime();
$failures = array();
foreach ( $cases as $name => $case ) {
    [$html, $prefixes] = $case;
    $activeIndex = $case[3] ?? 1;
    $result = $transformer->transform('<!doctype html><html><body><main>' . $html . '</main></body></html>')->toArray();
    $sets = $collectTabs($runtime->parseBlocks($result['serialized_blocks']));
    if ( isset($case[4]) && ! str_contains($result['serialized_blocks'], $case[4]) ) {
        $failures[] = "$name: missing {$case[4]}";
    }
    if ( count($sets) !== count($prefixes) ) {
        $failures[] = "$name: expected " . count($prefixes) . ' core/tabs blocks; got ' . count($sets);
        continue;
    }
    foreach ( $prefixes as $index => $prefix ) {
        $set = $sets[$index];
        [$list, $panels] = array_pad($set['innerBlocks'], 2, array());
        $listHtml = $list['innerHTML'] ?? '';
        preg_match_all('/<button\b[^>]*\brole="tab"[^>]*>([^<]*)<\/button>/', $listHtml, $buttons);
        $expected = $case[2] ?? array( $prefix . '-tea' => 'Tea', $prefix . '-cake' => 'Cake' );
        if ( $activeIndex !== ($set['attrs']['activeTabIndex'] ?? 0)
            || array( 'core/tab-list', 'core/tab-panels' ) !== array_column($set['innerBlocks'], 'blockName')
            || array_values($expected) !== $buttons[1]
            || 1 !== preg_match('/<div\b[^>]*\brole="tablist"[^>]*>/', $listHtml, $opening)
            || preg_match('/\s(?:hidden\b|style="[^"]*display:\s*none)/', $opening[0])
            || array_key_exists('hidden', $list['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array())
        ) {
            $failures[] = "$name: $prefix should have a visible list with tab $activeIndex selected";
            continue;
        }
        $children = $panels['innerBlocks'];
        if ( array_fill(0, count($expected), 'core/tab-panel') !== array_column($children, 'blockName') ) {
            $failures[] = "$name: $prefix should have one panel per tab";
            continue;
        }
        $panelIndex = 0;
        foreach ( $expected as $id => $label ) {
            $panel = $children[$panelIndex++];
            if ( $id !== ($panel['attrs']['anchor'] ?? null)
                || $label !== ($panel['attrs']['label'] ?? null)
                || ! str_contains($runtime->serializeBlocks($panel['innerBlocks']), 'About ' . $label . '.')
                || substr_count($html, 'About ' . $label . '.') !== substr_count($result['serialized_blocks'], 'About ' . $label . '.')
            ) {
                $failures[] = "$name: $prefix should put $label content only in its named panel";
            }
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
printf("Passed %d aria-controls tab cases.\n", count($cases));
