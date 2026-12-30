<?php
declare(strict_types=1);

// Filter choices, a heading and the cards share one row inside this form, so no
// subtree holds only its controls. It must still lower to native blocks: raw HTML
// hides the grid from the shop and hands the whole listing to a form provider.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$card = static fn (string $name): string => '<article class="card"><a href="/' . strtolower($name) . '"><img src="' . strtolower($name) . '.jpg" alt="' . $name . '"></a><h2><a href="/' . strtolower($name) . '">' . $name . '</a></h2><p>$20.00</p><div class="qty"><input id="qty' . $name . '" value="1"></div><a href="#" class="btn">Add to cart</a></article>';
$choices = '<div class="choice"><input type="checkbox" id="range-1" name="range" value="1"><label for="range-1">Indoor</label></div><div class="choice"><input type="checkbox" id="range-2" name="range" value="2"><label for="range-2">Outdoor</label></div>';
$compile = static function (string $filters) use ($card): array {
    $page = '<!doctype html><html><head><title>Catalog</title></head><body><a href="/cart/">Cart</a><main><form id="listing-form" action="/list" method="post">'
        . '<div class="layout"><div class="intro"><h1>Catalog</h1><p>3 items</p></div><div class="filters"><h2>Filter</h2>' . $filters . '</div><div class="results"><div class="grid" style="display:grid">'
        . $card('Alpha') . $card('Beta') . $card('Gamma') . '</div></div></div></form></main></body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'catalog.html', 'files' => array('catalog.html' => $page)))->toArray();
};
$plan = static fn (array $result): array => $result['source_reports']['wordpress_site_plan'] ?? array();
$entities = static function (array $result, string $type) use ($plan): array {
    foreach ($plan($result)['runtime_declarations'] ?? array() as $declaration) {
        if ($type === ($declaration['type'] ?? null)) return $declaration['payload']['entities'] ?? array();
    }
    return array();
};

$result = $compile($choices);
$markup = $plan($result)['pages'][0]['canonical_block_markup'] ?? '';
$assert('' !== $markup && ! str_contains($markup, '<!-- wp:html'), 'The filtered listing is native blocks, not raw HTML.');
$assert(str_contains($markup, 'Indoor') && str_contains($markup, 'Outdoor') && 2 === preg_match_all('/<input[^>]*type="checkbox"/', $markup), 'Each filter choice is kept once.');
$grids = $entities($result, 'product_grids');
$assert(1 === count($grids) && 3 === count($grids[0]['items']), 'The filtered grid is declared with its products.');
$assert(array() === $entities($result, 'forms'), 'The listing is not offered to a form provider.');

// A free-text field of the form's own is data the site owner receives.
$result = $compile('<label for="note">Reference</label><input id="note" name="reference" type="text">' . $choices);
$assert(array() === $entities($result, 'product_grids') && 1 === count($entities($result, 'forms')), 'A form with its own text field stays with the form provider.');

echo "product-listing-filter-form: ok\n";
