<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$card = static fn (string $name): string => '<article class="card"><a href="/' . strtolower($name) . '"><img src="' . strtolower($name) . '.jpg" alt="' . $name . '"></a><h2><a href="/' . strtolower($name) . '">' . $name . '</a></h2><p>$20.00</p><div class="qty"><input type="text" id="qty' . $name . '" value="1"></div><a href="#" class="btn">Add to cart</a></article>';
$compile = static function (string $extra, string $after = '') use ($card): array {
    $page = '<!doctype html><html><head><title>Catalog</title></head><body><a href="/cart/">Cart</a><main><h1>Catalog</h1><form id="listing-form" action="/list" method="post">'
        . '<div class="layout"><aside><h2>Browse</h2><p>All ranges</p></aside><div class="results">' . $extra
        . '<div class="bar"><button>Grid</button><button>List</button><div>3 items</div></div><div class="grid" style="display:grid">' . $card('Alpha') . $card('Beta') . $card('Gamma') . '</div></div></div></form>' . $after . '</main></body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'catalog.html', 'files' => array('catalog.html' => $page)))->toArray();
};
$entities = static function (array $result, string $type): array {
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ($type === ($declaration['type'] ?? null)) return $declaration['payload']['entities'] ?? array();
    }
    return array();
};
$declined = static fn (array $result): array => array_values(array_filter($result['diagnostics'] ?? array(), static fn (array $row): bool => 'form_encloses_product_grid' === ($row['failed_check'] ?? $row['context']['failed_check'] ?? null)));

// A postback form around the whole listing holds no fields but the cards' own.
$result = $compile('');
$assert('failed' !== $result['status'] && !isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'Wrapped listing composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? $result['status']));
$grids = $entities($result, 'product_grids');
$assert(1 === count($grids) && 3 === count($grids[0]['items']), 'The wrapped grid is declared with its products.');
$assert(1 === count($entities($result, 'product_listings')), 'The wrapped listing is declared.');
$assert(array() === $entities($result, 'forms'), 'A form whose only fields are the cards\' own is not a second provider region: ' . json_encode(array_column($entities($result, 'forms'), 'selector')));
$assert(array() === $declined($result), 'A form with no field of its own loses nothing.');

// A field of the form's own cannot make it replaceable while the grid is inside it.
$result = $compile('<input type="search" aria-label="Search" placeholder="Search">');
$assert(1 === count($entities($result, 'product_grids')), 'The grid survives a mixed wrapping form.');
$assert(array() === $entities($result, 'forms'), 'A form enclosing a declared grid never claims the same range.');
$assert(1 === count($declined($result)), 'The declined mixed form is named: ' . json_encode(array_column($result['diagnostics'] ?? array(), 'code')));

// A form preserved whole has no separately replaceable grid, so it stays declared.
$result = $compile('<label for="note">Reference</label><input id="note" name="reference" type="text">');
$assert(array() === $entities($result, 'product_grids') && 1 === count($entities($result, 'forms')), 'Only a declared grid takes the region from the form.');

// A form beside the listing is independent.
$result = $compile('', '<form id="contact" action="/contact" method="post"><label for="email">Email</label><input id="email" name="email" type="email"><textarea name="message" aria-label="Message"></textarea><button>Send</button></form>');
$assert(1 === count($entities($result, 'forms')), 'A sibling contact form is still declared.');

echo "product-listing-wrapping-form: ok\n";
