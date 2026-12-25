<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A purchase form can write its quantity's minus and plus buttons as links
// with no destination. They change the number from script, so they are controls
// of the form. Any other link beside a field stays a link.
$purchaseForm = static function (string $row): array {
    $schema = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Blue Lamp","offers":{"@type":"Offer","price":"20.00","priceCurrency":"USD"}}</script>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files'      => array( 'index.html' => '<!doctype html><html><head><title>Blue Lamp</title>' . $schema . '<style>.row{display:flex}.step{width:44px}form>button{display:block}</style></head><body><main><h1>Blue Lamp</h1><p>$20.00</p><form method="post" action="/cart/add"><div class="row">' . $row . '</div><button type="submit">Add to cart</button></form></main></body></html>' ),
    ))->toArray();
    foreach ( $result['fallbacks'] ?? array() as $fallback ) {
        if ( 'commerce_add_to_cart' === ($fallback['form_intent'] ?? '') && isset($fallback['presentation_graph']) ) {
            return $fallback;
        }
    }

    return array();
};
$controls = static fn (array $form): array => array_map(
    static fn (array $control): string => ($control['tag'] ?? '') . ':' . ($control['type'] ?? ''),
    $form['controls'] ?? array()
);

$icon = '<svg viewBox="0 0 8 8"><path d="M0 4h8"/></svg>';
$link = static fn (string $content, string $attributes = ''): string => '<a class="step"' . $attributes . '>' . $content . '</a>';
$field = '<input type="text" name="Quantity" value="1">';
$stepper = array( 'a:button', 'input:text', 'a:button', 'button:submit' );
$plain = array( 'input:text', 'button:submit' );
$cases = array(
    'icon links without an address' => array( $link($icon) . $field . $link($icon), $stepper ),
    'sign links to #'               => array( $link('−', ' href="#"') . $field . $link('+', ' href="#"'), $stepper ),
    'links with a destination'      => array( $link($icon, ' href="/less"') . $field . $link($icon, ' href="/more"'), $plain ),
    'one link'                      => array( $field . $link($icon), $plain ),
    'worded links'                  => array( $link('Size guide') . $field . $link('Delivery'), $plain ),
    'links that open a panel'       => array( $link($icon, ' aria-expanded="false"') . $field . $link($icon, ' aria-expanded="false"'), $plain ),
    'empty links'                   => array( $link('') . $field . $link(''), $plain ),
    'another field'                 => array( $link($icon) . '<input type="text" name="engraving">' . $link($icon) . '<input type="hidden" name="quantity" value="1">', array( 'input:text', 'button:submit' ) ),
);
foreach ( $cases as $name => list($row, $expected) ) {
    $actual = $controls($purchaseForm($row));
    if ( $expected !== $actual ) {
        fwrite(STDERR, "FAIL {$name}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
}

// The row describes all three members, so a shop can rebuild the control.
$graph = $purchaseForm($cases['icon links without an address'][0])['presentation_graph'];
$members = array_column($graph['control_rows'][0]['members'] ?? array(), 'index');
if ( array( 0, 1, 2 ) !== $members || '44px' !== ($graph['controls'][0]['control']['styles']['width'] ?? null) ) {
    fwrite(STDERR, 'FAIL stepper row: ' . json_encode($graph['control_rows'] ?? null) . "\n");
    exit(1);
}

// The form still puts that row above its button.
$stacked = array_values(array_filter($graph['control_rows'], static fn (array $row): bool => 'stacked' === ($row['flow'] ?? null)));
if ( 1 !== count($stacked) || array( 0, 1, 2, 3 ) !== array_column($stacked[0]['members'], 'index') ) {
    fwrite(STDERR, 'FAIL stacked button: ' . json_encode($graph['control_rows']) . "\n");
    exit(1);
}

echo "Quantity step links contract passed.\n";
