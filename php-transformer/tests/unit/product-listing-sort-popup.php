<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$orders = array('recommended' => 'Empfohlen', 'newest' => 'Neueste', 'price_ascending' => 'Preis (aufsteigend)', 'price_descending' => 'Preis (absteigend)', 'name_ascending' => 'Name (A-Z)', 'name_descending' => 'Name (Z-A)');
$menu = static function (array $options): string {
    $items = '';
    foreach ($options as $value => $label) $items .= '<div role="menuitem" id="menu_1_option-' . $value . '" tabindex="-1"><span>' . $label . '</span></div>';
    return '<button type="button" class="arrange" aria-haspopup="true" aria-expanded="false" aria-controls="arrange-panel"><span>Sortieren:</span><span class="choice">' . reset($options) . '</span><svg width="24" height="24" viewBox="0 0 24 24"><path d="M4 8l8 8 8-8"/></svg></button><div id="arrange-panel" role="dialog" hidden><div role="menu">' . $items . '</div></div>';
};
$radios = static function (array $options): string {
    $items = '';
    foreach ($options as $value => $label) $items .= '<label><input type="radio" name="by" value="' . $value . '"' . ('' === $items ? ' checked' : '') . '>' . $label . '</label>';
    return '<button type="button" class="arrange" aria-haspopup="dialog" aria-controls="arrange-panel">Sortieren</button><div id="arrange-panel" role="dialog" aria-modal="true" hidden><h2>Sortieren</h2><fieldset>' . $items . '</fieldset><button type="button" aria-label="Schließen">x</button></div>';
};
$card = static fn (string $name, string $offer): string => '<article><a href="/products/' . $name . '"><img src="' . $name . '.jpg" alt="' . $name . '"></a><h2><a href="/products/' . $name . '">' . $name . '</a></h2>' . $offer . '</article>';
$grid = static fn (string $offer): string => '<div class="products" style="display:grid;gap:20px">' . $card('Alpha', $offer) . $card('Beta', $offer) . $card('Gamma', $offer) . '</div>';
$compile = static function (string $control, string $grid): array {
    $html = '<!doctype html><html><head><title>Shop</title><style>.arrange{display:flex;border:1px solid #333}</style></head><body><a href="/cart/">Cart</a><main><h1>Shop</h1><section><div class="bar">' . $control . '</div>' . $grid . '</section></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'shop.html', 'files' => array('shop.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $listings = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('product_listings' === ($declaration['type'] ?? null)) $listings = $declaration['payload']['entities'];
    }
    return array('listings' => $listings, 'markup' => (string) ($plan['pages'][0]['canonical_block_markup'] ?? $result['serialized_blocks'] ?? ''));
};

$price = '<p>$20.00</p><form method="post" action="/cart/add"><input type="hidden" name="id" value="1"><button>Add to cart</button></form>';
// A capture marks both ends of a popup it saw open; without interaction
// proof the dialog projection releases the button from its panel.
$captured = str_replace(
    array('aria-controls="arrange-panel"', '<div id="arrange-panel"'),
    array('aria-controls="data-blocks-engine-capture-dialog-arrange" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-arrange" data-blocks-engine-capture-dialog-ancestor-unverified="panel-slot-unproven"', '<div id="data-blocks-engine-capture-dialog-arrange" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-arrange"'),
    $menu($orders)
) . '<script data-blocks-engine-capture-disclosure-runtime>' . trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js')) . '</script>';
foreach (array('menu' => $menu($orders), 'radio panel' => $radios($orders), 'captured menu' => $captured) as $kind => $control) {
    $result = $compile($control, $grid($price));
    $sort = array_values(array_filter($result['listings'][0]['controls'] ?? array(), static fn (array $control): bool => 'sort' === $control['kind']))[0] ?? array();
    $assert(array('default', 'newest', 'price_asc', 'price_desc', 'name_asc', 'name_desc') === array_column($sort['options'] ?? array(), 'order'), "The {$kind} orders the listing: " . json_encode($result['listings']));
    $assert(array_values($orders) === array_column($sort['options'], 'label'), "The {$kind} keeps its option names.");
    $anchors = array_column(array_filter($result['listings'][0]['bindings'], static fn (array $binding): bool => 'sort' === ($binding['control'] ?? null)), 'search_block_markup');
    $assert(1 === count($anchors) && 1 === substr_count($anchors[0], '<select') && 1 === substr_count($result['markup'], $anchors[0]), "The {$kind} binds one native select.");
    $assert(! str_contains($result['markup'], 'arrange-panel') && 1 === substr_count($result['markup'], '<select'), "The {$kind} leaves no popup behind.");
    $assert(str_contains($result['markup'], 'Sortieren') && str_contains($result['markup'], 'arrange'), "The {$kind} keeps its caption and box.");
}

// Cards drawn with inline artwork are recognized before the page's styles are analyzed.
$artwork = preg_replace('/<img src="[^"]*" alt="([^"]*)">/', '<svg width="200" height="200" viewBox="0 0 24 24" role="img" aria-label="$1"><path fill="currentColor" d="M2 2h20v20H2z"/></svg>', $grid('<p>$20.00</p>'));
$result = $compile($menu($orders), $artwork);
$assert(in_array('sort', array_column($result['listings'][0]['controls'] ?? array(), 'kind'), true), 'A listing of cards with inline artwork is sorted.');

// A listing page without its own cart buttons is a listing because the site's
// product pages sell; a staged page compile must know that too.
$page = static fn (string $body): string => '<!doctype html><html><head><title>Shop</title></head><body><main>' . $body . '</main></body></html>';
$buy = '<h1>Alpha</h1><p>$20.00</p><form method="post" action="/cart/add"><input type="hidden" name="id" value="1"><button>Add to cart</button></form>';
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $page('<h1>Home</h1><p>Welcome.</p>')),
    array('path' => 'shop/index.html', 'content' => $page('<h1>Shop</h1><section><div class="bar">' . $menu($orders) . '</div>' . $grid('<p>$20.00</p>') . '</section>')),
    array('path' => 'products/alpha/index.html', 'content' => $page($buy)),
));
$sorts = static function (array $result): array {
    $kinds = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('product_listings' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] as $listing) $kinds[$listing['source_path']] = array_column($listing['controls'], 'kind');
    }
    return $kinds;
};
$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($artifact);
$pages = array_map(static fn (array $file): array => $compiler->compilePreparedPages($shared, array($compiler->preparePage($artifact, $shared, $file['path'])))[$file['path']], $artifact['files']);
$assert(array('shop/index.html' => array('sort')) === $sorts((new ArtifactCompiler())->compile($artifact)->toArray()), 'The whole compile sorts the listing page.');
$assert(array('shop/index.html' => array('sort')) === $sorts($compiler->compose($shared, $pages)->toArray()), 'The staged compile sorts the listing page.');

// A desktop shows the choice in its button, a phone a word that opens radios.
// Both order the one listing, so they share one select and its options.
$device = static fn (string $marker, string $class, string $control): string => '<div class="' . $class . '" data-blocks-engine-capture-device-' . $marker . '="phone">' . $control . '</div>';
$gate = '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="phone"] [data-blocks-engine-capture-device-hide~="phone"]{display:none!important}</style>';
$phoneButton = str_replace(array('arrange-panel', 'class="arrange"', 'Sortieren</button>'), array('phone-panel', 'class="word"', '<b>Tri</b></button>'), $radios($orders));
$resting = '<div role="dialog" inert class="resting">' . implode('', array_map(static fn (string $label): string => '<label><input type="radio" name="resting">' . $label . '</label>', $orders)) . '</div>';
$pair = $device('hide', 'wide', '<div class="slot">' . $menu($orders) . '</div>');
$shared = $compile($gate . $pair . $device('only', 'narrow', $phoneButton . $resting), $grid($price));
$assert(1 === substr_count($shared['markup'], '<select') && 1 === substr_count($shared['markup'], '>Empfohlen</option>'), 'Both buttons share one select: ' . $shared['markup']);
$assert(! str_contains($shared['markup'], 'resting') && ! str_contains($shared['markup'], 'type="radio"'), 'The panel out of reach does not repeat the options.');
$attributes = static function (string $class) use ($shared): array {
    preg_match_all('/<!-- wp:[\\w\\/-]+ (\\{.*?\\}) \\/?-->/', $shared['markup'], $blocks);
    foreach ($blocks[1] as $json) {
        $attrs = json_decode($json, true);
        if (in_array($class, explode(' ', (string) ($attrs['className'] ?? '')), true)) return ($attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array()) + array('className' => $attrs['className']);
    }
    return array();
};
$box = $attributes('arrange');
$assert('word' === (json_decode($box['data-blocks-engine-capture-device-class'] ?? '', true)['phone'] ?? null) && str_contains(json_decode($box['data-blocks-engine-capture-device-inline'] ?? '', true)['phone'] ?? '', 'position:relative'), 'The phone sees its own button: ' . json_encode($box));
$assert('narrow' === (json_decode($attributes('wide')['data-blocks-engine-capture-device-class'] ?? '', true)['phone'] ?? null), 'The phone sees its own region.');
$assert('display:contents' === (json_decode($attributes('slot')['data-blocks-engine-capture-device-inline'] ?? '', true)['phone'] ?? null), 'A wrapper only the desktop has gives no box on the phone.');
$assert(1 === preg_match('/<select[^>]*>/', $shared['markup']) && str_contains($shared['markup'], 'opacity:0'), 'On the phone the select lies unseen over the word.');
$assert(1 === count(array_filter($shared['listings'][0]['controls'], static fn (array $control): bool => 'sort' === $control['kind'])), 'The listing has one sort control.');
// Each device calls the control by the words it shows: both captions stand in
// one box, and what a device hides is no part of the name it gives the control.
$assert(1 === preg_match('/<select[^>]* aria-labelledby="([^"]+)"/', $shared['markup'], $named) && ! preg_match('/<select[^>]* aria-label="/', $shared['markup']), 'Each device names the select by its own caption: ' . $shared['markup']);
$assert(1 === substr_count($shared['markup'], ' id="' . $named[1] . '"') && 1 === preg_match('/<div id="' . preg_quote($named[1], '/') . '"[^>]*class="[^"]*\\barrange\\b/', $shared['markup']), 'The name is read from the box of the button: ' . $shared['markup']);
$same = $compile($gate . $pair . $device('only', 'narrow', str_replace('Tri', 'Sortieren', $phoneButton)), $grid($price));
$assert(1 === substr_count($same['markup'], '<select') && str_contains($same['markup'], ' aria-label="Sortieren"') && ! str_contains($same['markup'], 'aria-labelledby'), 'Devices with one name for it keep that name.');
$spoken = $compile($gate . $pair . $device('only', 'narrow', str_replace('class="word"', 'class="word" aria-label="Reihenfolge"', $phoneButton)), $grid($price));
$assert(1 === substr_count($spoken['markup'], '<select') && ! str_contains($spoken['markup'], 'aria-labelledby'), 'A name no device shows as text is not read from the page.');
// The unseen select has a place on the phone: what holds it there is a box as
// large as the button, not an element without one.
$assert('position:absolute;inset:0' === (json_decode($attributes('choice')['data-blocks-engine-capture-device-inline'] ?? '', true)['phone'] ?? null), 'The select lies in a box on the phone: ' . json_encode($attributes('choice')));
// The desktop's caption is painted by a box the phone has no use for: there it
// holds a hidden caption and the unseen select. Its colour stays the block's
// own setting, as it is without a phone button.
$tinted = '<style>.slot{color:#112233}.arrange .inner{display:flex;color:rgb(var(--ink,64,54,47))}</style>';
$row = $device('hide', 'wide', '<div class="slot">' . str_replace(array('<span>Sortieren:</span>', '<svg'), array('<div class="inner"><span>Sortieren:</span>', '</div><svg'), $menu($orders)) . '</div>');
$ownColor = static function (string $markup, string $class): ?string {
    preg_match_all('/<!-- wp:[\\w\\/-]+ (\\{.*?\\}) \\/?-->/', $markup, $blocks);
    foreach ($blocks[1] as $json) {
        $attrs = json_decode($json, true);
        if (in_array($class, explode(' ', (string) ($attrs['className'] ?? '')), true)) return preg_replace('/^var:preset\|color\|/', '', $attrs['style']['color']['text'] ?? $attrs['textColor'] ?? '') ?: null;
    }
    return null;
};
$alone = $compile($gate . $tinted . $row, $grid($price));
$both = $compile($gate . $tinted . $row . $device('only', 'narrow', $phoneButton . $resting), $grid($price));
$assert(1 === substr_count($both['markup'], '<select'), 'The tinted button is shared too.');
$assert(null !== $ownColor($alone['markup'], 'inner') && $ownColor($alone['markup'], 'inner') === $ownColor($both['markup'], 'inner'), 'The shared caption keeps its colour setting: ' . json_encode(array($ownColor($alone['markup'], 'inner'), $ownColor($both['markup'], 'inner'))));
// A box whose text the phone does show has two colours, so neither is its own.
$seen = static fn (string $text): string => $gate . '<style>.shell .tint{color:rgb(var(--ink,64,54,47))}</style><div class="shell"><div class="tint" data-blocks-engine-capture-device-class="' . htmlspecialchars('{"phone":"","desktop":"tint"}') . '" data-blocks-engine-capture-device-inline="' . htmlspecialchars('{"phone":"display:contents"}') . '"><p>Ask us</p>' . $text . '</div></div>';
$assert(null === $ownColor($compile($seen('<p>Any time</p>'), $grid($price))['markup'], 'tint'), 'A colour the phone replaces on visible text stays with the stylesheet.');
// Other choices, or more than the button in the phone's region: two controls.
$fewer = $device('only', 'narrow', str_replace(array('arrange-panel', 'class="arrange"'), array('phone-panel', 'class="word"'), $radios(array_slice($orders, 0, 4, true))));
$assert(2 === substr_count($compile($gate . $pair . $fewer, $grid($price))['markup'], '<select'), 'Devices with different choices keep a control each.');
$assert(2 === substr_count($compile($gate . $pair . $device('only', 'narrow', $phoneButton . '<p>Filter</p>'), $grid($price))['markup'], '<select'), 'Other content beside the phone button keeps its region.');

// Nothing to order: the same popup over articles stays a popup, and so does a
// popup over products that chooses something else.
$articles = $compile($menu($orders), $grid('<p>Read the whole story.</p>'));
$assert(array() === $articles['listings'] && ! str_contains($articles['markup'], '<select'), 'A sort popup without products stays as it was.');
$views = $compile($menu(array('compact' => 'Kompakt', 'large' => 'Gross', 'list' => 'Liste')), $grid($price));
$assert(! str_contains($views['markup'], '<select'), 'A popup that chooses a view is not a sort control.');
echo "product-listing-sort-popup: ok\n";
