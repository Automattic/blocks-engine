<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$schema = '<head><script type="application/ld+json">{"@type":"Product","name":"Lamp","url":"https://example.org/product.html","offers":{"price":"40.00","priceCurrency":"USD"}}</script></head>';
$button = '<button type="button" data-add-cart="lamp">Ajouter</button>';
$detail = static fn (string $action): string => $schema . '<main><div style="display:grid"><div>Gallery</div><section><h1>Lamp</h1><p>$40.00</p>' . $action . '</section></div></main>';
foreach (array($button, '<div>' . $button . '</div>') as $action) {
    $html = $detail($action);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'product.html', 'files' => array('product.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    if (empty($plan['pages'][0]['whole_page_candidates'])) {
        throw new RuntimeException('Expected a product page handoff for ' . $action);
    }
}

$card = '<article data-id="item-1"><h2><a href="/product.html">Lamp</a></h2><p>$40.00</p><button data-add-cart="item-1">Ajouter</button></article>';
$other = str_replace(array('item-1', 'product.html', 'Lamp'), array('item-2', 'other.html', 'Chair'), $card);
$catalog = '<main><div style="display:grid">' . $card . $other . '</div></main>';
foreach (array(
    'same product' => array('product.html', 'item-1', 1),
    'copied schema' => array('other.html', 'item-2', 0),
    'stale action' => array('product.html', 'item-2', 0),
    'unknown action' => array('product.html', 'unknown', 0),
) as $case => [$path, $key, $expected]) {
    $page = str_replace('data-add-cart="lamp"', 'data-add-cart="' . $key . '"', $detail($button));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $catalog, $path => $page)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? throw new RuntimeException('Expected the catalog to compile.');
    $count = 0;
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        foreach ($declaration['payload']['entities'] ?? array() as $entity) {
            foreach ($entity['bindings'] ?? array() as $binding) {
                if ('commerce_add_to_cart_form' === $binding['role']) ++$count;
            }
        }
    }
    if ($expected !== $count) throw new RuntimeException("$case expected $expected purchase bindings, got $count");
}
echo "product-page-cart-action: ok\n";
