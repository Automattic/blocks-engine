<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$schema = '<script type="application/ld+json">{"@type":"ProductGroup","name":"Desk Lamp","hasVariant":[{"@type":"Product","name":"S","offers":{"price":"40.00"},"additionalProperty":[{"name":"Size","value":"S"}]}]}</script>';
$teeSchema = '<script type="application/ld+json">{"@type":"Product","name":"Field Tee","description":"A soft everyday tee.","offers":{"@type":"AggregateOffer","lowPrice":27.99,"highPrice":27.99,"priceCurrency":"USD","offerCount":4}}</script>';
$purchase = '<div class="buy"><label><input type="radio" name="Size" value="S">S</label><button type="button">Add to cart</button></div>';
$details = '<h1>Field Tee</h1><div class="price">$27.99</div><p class="description">A soft everyday tee. Relaxed fit.</p>';
$fields = '<div class="variants"><fieldset><legend>Color:</legend><select name="color"><option>Mauve</option></select></fieldset><fieldset><legend>Size:</legend><select name="size"><option>S</option></select></fieldset></div><div class="quantity"><input type="number" value="1" min="1"></div><div class="add-wrapper"><div role="button" tabindex="0">Add To Cart</div></div>';
// A quantity stepper and its cart action, apart from the name and price.
$stepper = '<div class="purchase"><fieldset><legend>Quantity</legend><button type="button" aria-label="Decrement" disabled>-</button><input type="number" value="1" min="1"><button type="button" aria-label="Increment">+</button></fieldset><div><button type="button">Add to Cart</button></div><div><button type="button">Buy Now</button></div></div>';
$related = '<div style="display:grid"><article><h2>Tray</h2><p>$20.00</p>' . $purchase . '</article><article><h2>Vase</h2><p>$20.00</p>' . $purchase . '</article></div>';
foreach (array(
    'issue fixture' => array($schema, 'desk-lamp', $purchase, 1),
    'reduced details column' => array($teeSchema, 'field-tee', '<section class="product"><div class="gallery"><img src="https://example.com/tee.jpg" alt="Field Tee front"></div><div class="details">' . $details . $fields . '</div></section>', 1),
    'dedicated purchase wrapper' => array($teeSchema, 'field-tee', '<div>' . $details . '<div>' . $fields . '</div></div>', 1),
    'direct sibling controls' => array($teeSchema, 'field-tee', '<div>' . $details . '<select name="size"><option>S</option></select><input type="number" value="1"><div role="button">Add To Cart</div></div>', 1),
    'qualified lone button' => array($teeSchema, 'field-tee', '<div>' . $details . '<button data-action="add-to-cart">Add to cart</button></div>', 1),
    'details after controls' => array($teeSchema, 'field-tee', '<div>' . $fields . $details . '</div>', 1),
    'nested wrappers' => array($schema, 'desk-lamp', '<section><div>' . $purchase . '</div></section>', 1),
    'select options' => array($schema, 'desk-lamp', str_replace('<label><input type="radio" name="Size" value="S">S</label>', '<select name="Size"><option>S</option></select>', $purchase), 1),
    'repeated placements' => array($schema, 'desk-lamp', $purchase . $purchase, 2),
    'related cards' => array($schema, 'desk-lamp', $purchase . $related, 1),
    'no schema' => array('', 'desk-lamp', $purchase, 0),
    'ambiguous schema' => array($schema . '<script type="application/ld+json">{"@type":"Product","name":"Other","offers":{"price":"10.00"}}</script>', 'desk-lamp', $purchase, 0),
    'button alone' => array($schema, 'desk-lamp', '<div><button type="button">Add to cart</button></div>', 0),
    'no cart action' => array($schema, 'desk-lamp', str_replace('Add to cart', 'Save preferences', $purchase), 0),
    'real form' => array($schema, 'desk-lamp', '<form method="post">' . $purchase . '</form>', 1),
    'quantity stepper apart from name and price' => array($schema, 'desk-lamp', $stepper, 1),
    'quantity stepper with a translated cart action' => array($schema, 'desk-lamp', str_replace(array('Add to Cart', 'Buy Now'), array('Ajouter au panier', 'Acheter'), $stepper), 1),
    'quantity stepper with a verbless cart action' => array($schema, 'desk-lamp', str_replace(array('Add to Cart', 'Buy Now'), array('In den Warenkorb', 'Kaufen'), $stepper), 1),
    'quantity stepper beside a translated cart link' => array($schema, 'desk-lamp', str_replace(array('Add to Cart', 'Buy Now'), 'Voir le panier', $stepper), 0),
    'quantity stepper without schema' => array('', 'desk-lamp', $stepper, 0),
    'quantity stepper with ambiguous schema' => array($schema . '<script type="application/ld+json">{"@type":"Product","name":"Other","offers":{"price":"10.00"}}</script>', 'desk-lamp', $stepper, 0),
    'quantity stepper without cart action' => array($schema, 'desk-lamp', str_replace(array('Add to Cart', 'Buy Now'), 'Save preferences', $stepper), 0),
) as $case => [$jsonLd, $productSlug, $controls, $expected]) {
    $html = '<head>' . $jsonLd . '</head><main><h1>Desk Lamp</h1>' . $controls . '</main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/desk-lamp.html', 'files' => array('products/desk-lamp.html' => $html)))->toArray();
    $assert('failed' !== $result['status'], $case . ': page compiles.');
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $errors = array_filter($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'error' === ($diagnostic['severity'] ?? ''));
    $assert(array() === $errors, $case . ': no self-containment errors: ' . json_encode($errors));
    $rows = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) $rows = array_column($declaration['payload']['entities'], null, 'slug');
    }
    $bindings = array_values(array_filter($rows[$productSlug]['bindings'] ?? array(), static fn (array $binding): bool => 'commerce_add_to_cart_form' === ($binding['role'] ?? null)));
    $assert($expected === count($bindings), $case . ': expected ' . $expected . ' purchase bindings, got ' . count($bindings) . '.');
    $anchors = array();
    foreach ($bindings as $binding) {
        $assert('products/desk-lamp.html' === $binding['source_path'], $case . ': binding names its page.');
        $assert('' !== trim($binding['search_block_markup']), $case . ': nonempty anchor.');
        $assert(isset($binding['projected_anchor']), $case . ': canonical projection.');
        $anchors[] = $binding['projected_anchor'];
        if (in_array($case, array('reduced details column', 'dedicated purchase wrapper', 'direct sibling controls', 'qualified lone button', 'details after controls'), true)) {
            foreach (array('Field Tee', '$27.99', 'A soft everyday tee. Relaxed fit.') as $text) {
                $assert(!str_contains($binding['search_block_markup'], $text), $case . ': purchase anchor excludes ' . $text);
            }
            foreach ($plan['pages'] as $page) {
                if ('products/desk-lamp.html' !== $page['source_path']) continue;
                foreach (array(array('heading', 'Field Tee'), array('paragraph', '$27.99'), array('paragraph', 'A soft everyday tee. Relaxed fit.')) as [$block, $text]) {
                    $assert(1 === preg_match('/<!-- wp:' . $block . '\\b[^>]*-->[^<]*<[^>]+>' . preg_quote($text, '/') . '</', $page['canonical_block_markup']), $case . ': editable core ' . $block . ' survives.');
                }
                $assert(str_contains($page['canonical_block_markup'], '$27.99'), $case . ': price survives.');
            }
        }
        foreach ($plan['pages'] as $page) {
            if ('products/desk-lamp.html' === $page['source_path']) $assert(str_contains($page['canonical_block_markup'], $binding['search_block_markup']), $case . ': anchor occurs in canonical markup.');
        }
    }
    if (2 === $expected) $assert($anchors[0] !== $anchors[1], $case . ': distinct projected placements.');
    // A formless region has no submit semantics, so each purchase finding names
    // the one control that is its cart action, whatever its type attribute.
    $purchaseActions = array(
        'issue fixture' => 'Add to cart',
        'nested wrappers' => 'Add to cart',
        'qualified lone button' => 'Add to cart',
        'quantity stepper apart from name and price' => 'Add to Cart',
    );
    if (isset($purchaseActions[$case])) {
        $findings = array_values(array_filter($plan['quality']['fallbacks'] ?? array(), static fn (array $fallback): bool => 'commerce_add_to_cart_form' === ($fallback['binding']['role'] ?? null)));
        $assert(array() !== $findings, $case . ': purchase finding emitted.');
        foreach ($findings as $finding) {
            $marked = array_values(array_filter($finding['controls'] ?? array(), static fn (array $control): bool => true === ($control['purchase_action'] ?? null)));
            $assert(1 === count($marked), $case . ': exactly one control marked as the purchase action, got ' . count($marked) . '.');
            $assert($purchaseActions[$case] === ($marked[0]['text'] ?? null), $case . ': purchase action is the cart control, got ' . json_encode($marked[0]['text'] ?? null) . '.');
        }
    }
    foreach (array('tray', 'vase') as $slug) {
        $assert(!in_array('commerce_add_to_cart_form', array_column($rows[$slug]['bindings'] ?? array(), 'role'), true), $case . ': related cards retain card ownership.');
    }
}

// A script-driven stepper shows its quantity as text between two buttons.
// The purchase finding describes it as the quantity control it stands for.
$readoutControls = static function (string $step) use ($teeSchema, $details, $assert): array {
    $html = '<head>' . $teeSchema . '<style>.step{display:flex;border:1px solid #333}</style></head><main><div>' . $details
        . '<div class="buy"><div class="row"><span>Quantity</span><div class="step">' . $step . '</div></div><button type="button">Add to Cart</button></div></div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/field-tee.html', 'files' => array('products/field-tee.html' => $html)))->toArray();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) return $declaration['payload']['entities'][0];
    }
    $assert(false, 'The stepper page declares its product.');
    return array();
};
$minus = '<button type="button" disabled aria-label="Decrease quantity">-</button>';
$plus = '<button type="button" aria-label="Increase quantity">+</button>';
$entity = $readoutControls($minus . '<span aria-label="Quantity to add">1</span>' . $plus);
$quantity = $entity['controls'][1] ?? array();
$assert(array('span', 'number', '1', 'Quantity') === array($quantity['tag'] ?? null, $quantity['type'] ?? null, $quantity['value'] ?? null, $quantity['label'] ?? null) && !isset($quantity['label_visible']), 'The readout is the quantity control, under its visible caption: ' . json_encode($entity['controls'] ?? null));
$row = $entity['presentation_graph']['control_rows'][0] ?? array();
$assert(array(0, 1, 2) === array_column($row['members'] ?? array(), 'index') && 'flex' === ($row['styles']['display'] ?? null), 'The stepper row holds both buttons and the readout: ' . json_encode($row));
$assert(true === ($entity['controls'][3]['purchase_action'] ?? null), 'The cart action stays marked after the readout joins the controls.');
foreach (array('a word' => $minus . '<span>one</span>' . $plus, 'no flanking button' => $minus . '<span>1</span>', 'a second value' => $minus . '<span>1</span>' . $plus . '<em>of 9</em>') as $case => $step) {
    $assert(!in_array('number', array_column($readoutControls($step)['controls'] ?? array(), 'type'), true), $case . ': no quantity control is invented.');
}
echo "product-page-formless-add-to-cart-binding: ok\n";
