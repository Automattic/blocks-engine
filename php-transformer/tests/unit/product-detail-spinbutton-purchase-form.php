<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #8035: a detail page whose Product declaration owns it hands off to the
// product when its form holds a spinbutton quantity and a button-type
// "Add to Cart", even with no form `action` and no submit control.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$index = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Acme</title></head><body>
<header><a href="/">Acme</a> <a href="/cart/">Cart</a></header>
<main><h1>Featured</h1><form method="get"><label for="sort">Sort by</label><select id="sort" name="sort_by"><option value="featured">Featured</option><option value="price-ascending">Price: low to high</option></select></form><div class="grid" style="display:grid"><article><a href="/product/draw-from-concealment/14"><img src="/media/a.png" alt="Draw From Concealment"></a><h2><a href="/product/draw-from-concealment/14">Draw From Concealment</a></h2><p>$200.00</p></article><article><a href="/product/nra-basic-pistol/9"><img src="/media/b.png" alt="NRA Basic Pistol"></a><h2><a href="/product/nra-basic-pistol/9">NRA Basic Pistol</a></h2><p>$250.00</p></article></div></main>
<footer><p>© Acme</p></footer></body></html>';
$schema = '<script type="application/ld+json">{"@context":"http://schema.org/","@type":"WebPage","mainEntity":{"@type":"Product","@id":"https://acme.example/product/draw-from-concealment/14#product","name":"Draw From Concealment","image":["/media/a.png"],"description":"An advanced course.","offers":{"@type":"Offer","priceCurrency":"USD","price":200,"availability":"http://schema.org/InStock"}}}</script>';
$cartAction = '<button type="button" class="cart-button"><span>Add to Cart</span> <span>$200.00</span></button>';
$detail = static fn (string $head, string $action = '', string $choices = '', string $price = '$200.00'): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Draw From Concealment | Acme</title><style>.options{min-height:24px}</style>
' . $head . '</head><body>
<header><a href="/">Acme</a></header>
<main><div class="product"><img src="/media/a.png" alt="Draw From Concealment">
<form class="product-meta"><section><h1>Draw From Concealment</h1><h3><span>' . $price . '</span></h3>
' . $choices . '<div name="quantity" aria-label="Quantity"><div role="group"><button type="button" disabled aria-label="Decrement">-</button><span tabindex="0" role="spinbutton" aria-valuemin="1" aria-valuenow="1">1</span><button type="button" aria-label="Increment">+</button></div></div></section>
<section class="options"><!----> <!----></section> <section>' . ('' === $action ? $cartAction : $action) . '</section></form>
<p>An advanced course.</p></div></main>
<footer><p>© Acme</p></footer></body></html>';
$detailPath = 'product/draw-from-concealment/14/index.html';
$compile = static fn (string $head, string $action = '', string $choices = '', string $price = '$200.00'): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $index, $detailPath => $detail($head, $action, $choices, $price))))->toArray();
$entities = static function (array $result, string $type): array {
    $found = array();
    foreach ($result['source_reports']['compiled_site']['runtime_declarations'] ?? array() as $declaration) {
        if ($type === ($declaration['type'] ?? null)) $found = array_merge($found, $declaration['payload']['entities'] ?? array());
    }
    return $found;
};
$pageCandidates = static function (array $result, string $path): array {
    foreach ($result['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) {
        if ($path === ($page['source_path'] ?? null)) return $page['whole_page_candidates'] ?? array();
    }
    return array();
};

// The declaring page owns one product however its declaration reaches the
// compiler: one JSON-LD block, the same product declared twice with `@id`s
// that differ only by query, or (SSI's staged path) JSON-LD that the inert
// script policy moved into `metadata.structured_data`, alongside a listing card
// and a caller catalog row naming the same route.
$route = '/product/draw-from-concealment/14';
$staged = static function (array $artifact): array {
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($artifact);
    $plans = array();
    foreach ($artifact['files'] as $file) {
        $plans[] = $compiler->compilePreparedPages($shared, array($compiler->preparePage($artifact, $shared, $file['path'])))[$file['path']];
    }
    return $compiler->compose($shared, $plans)->toArray();
};
$ssiArtifact = static function () use ($index, $schema, $detail, $detailPath, $route): array {
    $structured = array(array('type' => 'application/ld+json', 'data' => json_decode((string) preg_replace('~</?script[^>]*>~', '', $schema), true)));
    return array(
        'entrypoint' => 'index.html',
        'files'      => array(
            array('path' => 'index.html', 'mime_type' => 'text/html', 'content' => $index, 'metadata' => array('route_path' => '/')),
            array('path' => $detailPath, 'mime_type' => 'text/html', 'content' => $detail(''), 'metadata' => array('route_path' => $route, 'structured_data' => $structured)),
        ),
        'metadata'   => array('runtime_declarations' => array(array(
            'kind'        => 'entity_collection',
            'type'        => 'products',
            'source_path' => 'content-index.json',
            'payload'     => array('schema' => 'generic/products/v1', 'entities' => array(array('slug' => '14', 'name' => 'Draw From Concealment', 'regular_price' => '200.00', 'source_route' => $route), array('slug' => '9', 'name' => 'NRA Basic Pistol', 'regular_price' => '250.00', 'source_route' => '/product/nra-basic-pistol/9'))),
        ))),
    );
};
$duplicate = $schema . str_replace('/14#product', '/14?cs=true&cst=custom#product', $schema);
// #8056: an out-of-stock product keeps its disabled purchase action, and a
// variant product's form also holds a radio fieldset of amounts.
$outOfStock = '<button type="button" class="cart-button" disabled aria-disabled="true"><span>Out of stock</span> <span>$250.00</span></button>';
$amounts = '<fieldset><input type="radio" name="g" value="A"><label>$5.00</label> <input type="radio" name="g" value="B"><label>$25.00</label> <input type="radio" name="g" value="C"><label>$50.00</label> <input type="radio" name="g" value="D"><label>$100.00</label></fieldset>';
// #8056: a donation product's form offers fixed amounts (twice, under two
// radio names) and a custom amount, with no quantity and a "Donate" action.
$amount = static fn (string $group): string => '<fieldset>' . implode('', array_map(static fn (string $value, string $price): string => '<input name="' . $group . '" type="radio" value="' . $value . '"><label>' . $price . '</label>', array('A', 'B', 'C', 'D', 'E'), array('$5.00', '$10.00', '$20.00', '$50.00', '$100.00'))) . '<input name="' . $group . '" type="radio" value="F"><label><input name="' . $group . '" placeholder="0.00" type="number"><span>$0.00</span></label></fieldset>';
$donation = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Draw From Concealment | Acme</title>
' . str_replace('"@type":"Offer","priceCurrency":"USD","price":200', '"@type":"AggregateOffer","priceCurrency":"USD","lowPrice":5,"highPrice":100', $schema) . '</head><body>
<header><a href="/">Acme</a></header>
<main><div class="product"><img src="/media/a.png" alt="Draw From Concealment">
<form><section><h1>Draw From Concealment</h1><h3><span>$5.00 - $100.00</span></h3></section>
<section>' . $amount('g1') . $amount('g2') . '</section>
<section><button type="button"><span>Donate</span> <span>$5.00</span></button></section></form>
<p>An advanced course.</p></div></main>
<footer><p>© Acme</p></footer></body></html>';
$cases = array(
    'donation amounts'            => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $index, $detailPath => $donation)))->toArray(),
    'single declaration'          => $compile($schema),
    'out of stock'                => $compile(str_replace('InStock', 'OutOfStock', $schema), $outOfStock),
    'variant amounts'             => $compile(str_replace('"@type":"Offer","priceCurrency":"USD","price":200', '"@type":"AggregateOffer","priceCurrency":"USD","lowPrice":5,"highPrice":100', $schema), '', $amounts, '$5.00 - $100.00'),
    'duplicate declarations'      => $compile($duplicate),
    'staged SSI with catalog row' => $staged($ssiArtifact()),
);
foreach ($cases as $name => $result) {
    $products = $entities($result, 'products');
    $owners = array_values(array_filter($products, static fn (array $row): bool => $detailPath === ($row['source_path'] ?? null)));
    $routed = array_filter($products, static fn (array $row): bool => $route === ($row['source_route'] ?? null) || $detailPath === ($row['source_path'] ?? null));
    $assert(1 === count($owners) && 1 === count($routed), "$name: exactly one product owns the detail page.");
    $roles = array_map(static fn (array $binding): ?string => $binding['source_path'] === $detailPath ? ($binding['role'] ?? null) : null, $owners[0]['bindings'] ?? array());
    $assert(in_array('commerce_add_to_cart_form', $roles, true), "$name: the spinbutton purchase form binds to the product as its add-to-cart form.");
    // #8055: the binding replaces only the quantity and Add to Cart controls;
    // the title and price the Square form also holds stay native blocks.
    $search = '';
    foreach ($owners[0]['bindings'] ?? array() as $binding) {
        if ('commerce_add_to_cart_form' === ($binding['role'] ?? null) && $detailPath === ($binding['source_path'] ?? null)) $search = (string) ($binding['search_block_markup'] ?? '');
    }
    $markup = '';
    foreach ($result['source_reports']['wordpress_site_plan']['pages'] ?? array() as $page) {
        if ($detailPath === ($page['source_path'] ?? null)) $markup = (string) ($page['canonical_block_markup'] ?? '');
    }
    $assert('' !== $search && str_contains($markup, $search), "$name: the purchase binding anchors in the detail page markup.");
    $outside = str_replace($search, '', $markup);
    // A variant form's controls slot can't anchor yet (#8069).
    $variant = in_array($name, array('variant amounts', 'donation amounts'), true);
    if (!$variant) foreach (array('Draw From Concealment</h1>', '$200.00') as $kept) $assert(str_contains($outside, $kept), "$name: the detail page keeps " . json_encode($kept) . ' outside the purchase binding.');
    foreach ('donation amounts' === $name ? array('Donate') : array('role="spinbutton"', 'cart-button') as $control) $assert(str_contains($search, $control), "$name: the purchase binding covers " . json_encode($control) . '.');
    $assert('blocks-engine/whole-page-candidate/v1' === ($owners[0]['whole_page_candidate'] ?? null), "$name: the product claims its detail page.");
    $assert(1 === count($pageCandidates($result, $detailPath)), "$name: the detail page has exactly one whole-page candidate.");
    $assert(('out of stock' === $name ? 'outofstock' : 'instock') === ($owners[0]['stock_status'] ?? null), "$name: the product keeps its declared stock state.");
    // A variant form's fixed amounts become the variable product's variations,
    // each at its own price, once however many radio groups repeat them.
    if ($variant) {
        $variations = array_map(static fn (array $row): array => array(array_column($row['attributes'] ?? array(), 'value_label'), $row['regular_price'] ?? null), $owners[0]['variants'] ?? array());
        $expected = 'donation amounts' === $name
            ? array(array(array('$5.00'), '5.00'), array(array('$10.00'), '10.00'), array(array('$20.00'), '20.00'), array(array('$50.00'), '50.00'), array(array('$100.00'), '100.00'))
            : array(array(array('$5.00'), '5.00'), array(array('$25.00'), '25.00'), array(array('$50.00'), '50.00'), array(array('$100.00'), '100.00'));
        $assert($expected === $variations, "$name: the fixed amounts are the product's variations: " . json_encode($variations));
    }
    $dropped = array_filter($result['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'product_page_custom_amount_dropped' === ($diagnostic['code'] ?? null) && $detailPath === ($diagnostic['source_path'] ?? null));
    $assert(('donation amounts' === $name ? 1 : 0) === count($dropped), "$name: a custom amount the product cannot sell is reported as dropped.");
    // Every grid card names a product the collection declares, however the
    // catalog merge renamed it.
    $slugs = array_column($products, 'slug');
    foreach ($entities($result, 'product_grids') as $grid) {
        foreach ($grid['items'] ?? array() as $item) $assert(in_array($item['product'] ?? null, $slugs, true), "$name: grid card names declared product " . json_encode($item['product'] ?? null) . '.');
    }
}

// Without the page's Product declaration the same form sells nothing.
$plain = $compile('');
foreach ($entities($plain, 'products') as $row) {
    foreach ($row['bindings'] ?? array() as $binding) $assert('commerce_add_to_cart_form' !== ($binding['role'] ?? null), 'An undeclared page cannot bind a purchase form.');
    $assert(!isset($row['whole_page_candidate']), 'An undeclared page has no product handoff.');
}
foreach ($entities($plain, 'forms') as $form) {
    foreach ($form['bindings'] ?? array() as $binding) $assert('commerce_add_to_cart_form' !== ($binding['role'] ?? null), 'The undeclared form stays an ordinary form.');
}
$assert(array() === $pageCandidates($plain, $detailPath), 'An undeclared page has no whole-page candidate.');
echo "product-detail-spinbutton-purchase-form: ok\n";
