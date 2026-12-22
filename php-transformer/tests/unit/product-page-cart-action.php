<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$schema = '<head><script type="application/ld+json">{"@type":"Product","name":"Lamp","url":"https://example.org/product.html","offers":{"price":"40.00","priceCurrency":"USD"}}</script></head>';
$button = '<button type="button" data-add-cart="lamp">Ajouter</button>';
foreach (array($button, '<div>' . $button . '</div>') as $action) {
    $html = $schema . '<main><div style="display:grid"><div>Gallery</div><section><h1>Lamp</h1><p>$40.00</p>' . $action . '</section></div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'product.html', 'files' => array('product.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    if (empty($plan['pages'][0]['whole_page_candidates'])) {
        throw new RuntimeException('Expected a product page handoff for ' . $action);
    }
}
echo "product-page-cart-action: ok\n";
