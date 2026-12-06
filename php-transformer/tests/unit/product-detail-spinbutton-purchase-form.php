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
<header><a href="/">Acme</a></header>
<main><h1>Featured</h1><div class="grid"><div class="card"><a href="/product/draw-from-concealment/14"><img src="/media/a.png" alt="Draw From Concealment"></a><p><a href="/product/draw-from-concealment/14">Draw From Concealment</a></p><p class="price">$200.00</p></div></div></main>
<footer><p>© Acme</p></footer></body></html>';
$schema = '<script type="application/ld+json">{"@context":"http://schema.org/","@type":"WebPage","mainEntity":{"@type":"Product","@id":"https://acme.example/product/draw-from-concealment/14#product","name":"Draw From Concealment","image":["/media/a.png"],"description":"An advanced course.","offers":{"@type":"Offer","priceCurrency":"USD","price":200,"availability":"http://schema.org/InStock"}}}</script>';
$detail = static fn (string $head): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Draw From Concealment | Acme</title>
' . $head . '</head><body>
<header><a href="/">Acme</a></header>
<main><div class="product"><img src="/media/a.png" alt="Draw From Concealment">
<form class="product-meta"><section><h1>Draw From Concealment</h1><h3><span>$200.00</span></h3>
<div name="quantity" aria-label="Quantity"><div role="group"><button type="button" disabled aria-label="Decrement">-</button><span tabindex="0" role="spinbutton" aria-valuemin="1" aria-valuenow="1">1</span><button type="button" aria-label="Increment">+</button></div></div></section>
<section><button type="button" class="cart-button"><span>Add to Cart</span> <span>$200.00</span></button></section></form>
<p>An advanced course.</p></div></main>
<footer><p>© Acme</p></footer></body></html>';
$detailPath = 'product/draw-from-concealment/14/index.html';
$compile = static fn (string $head): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $index, $detailPath => $detail($head))))->toArray();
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

$result = $compile($schema);
$detailRows = array_values(array_filter($entities($result, 'products'), static fn (array $row): bool => $detailPath === ($row['source_path'] ?? null)));
$assert(1 === count($detailRows), 'The declared product owns the detail page.');
$roles = array_map(static fn (array $binding): ?string => $binding['source_path'] === $detailPath ? ($binding['role'] ?? null) : null, $detailRows[0]['bindings'] ?? array());
$assert(in_array('commerce_add_to_cart_form', $roles, true), 'The spinbutton purchase form binds to the product as its add-to-cart form.');
$assert('blocks-engine/whole-page-candidate/v1' === ($detailRows[0]['whole_page_candidate'] ?? null), 'The product claims its detail page.');
$assert(1 === count($pageCandidates($result, $detailPath)), 'The detail page has exactly one whole-page candidate.');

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
