<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) throw new RuntimeException($message . "\nexpected " . json_encode($expected) . "\nactual   " . json_encode($actual));
};
$compile = static function (string $purchase, string $css): array {
    $html = '<head><script type="application/ld+json">{"@type":"Product","name":"Field Tee","description":"A soft everyday tee.","offers":{"@type":"Offer","price":27.99,"priceCurrency":"USD"}}</script>'
        . '<style>' . $css . '</style></head><main><div><h1>Field Tee</h1><div class="price">$27.99</div><p>A soft everyday tee. Relaxed fit.</p>' . $purchase . '</div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/field-tee.html', 'files' => array('products/field-tee.html' => $html)))->toArray();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) return $declaration['payload']['entities'][0];
    }
    throw new RuntimeException('The page declares no product.');
};
$minus = '<button type="button" aria-label="Decrease quantity">-</button>';
$plus = '<button type="button" aria-label="Increase quantity">+</button>';
$readout = $minus . '<span>1</span>' . $plus;
$region = static fn (string $caption, string $step): string => '<div class="buy"><div class="row">' . $caption . '<div class="step">' . $step . '</div></div><button type="button" class="cart">Add to Cart</button></div>';
$caption = '<span class="caption">Quantity</span>';
$css = '.caption{font-size:.875rem;color:#777}.step{display:flex;border:1px solid #333}';
$row = '.row{display:flex;align-items:center;gap:.75rem}';
$muted = array('color' => '#777', 'font_size' => '.875rem');
$beside = array('align_items' => 'center', 'display' => 'flex', 'gap' => '.75rem');
$mobile = array('kind' => 'media', 'query' => '(max-width:600px)');
$input = '<input type="number" name="quantity" value="1">';
$form = '<form method="post" action="/cart/add"><div class="amount">' . $input . '</div><div class="submit"><button type="submit" class="cart">Add to cart</button></div></form>';

// Each case: markup, CSS, then the caption's styles, its rows, the stacked members' styles and the new conditional facts.
$cases = array(
    'a caption beside the stepper' => array($region($caption, $readout), $css . $row . '.cart{margin-top:8px}', $muted, array($beside), array(array(), array(), array(), array('margin_top' => '8px')), array()),
    'a parent that spaces its stack' => array($region($caption, $readout), $css . $row . '.buy>*+*{margin-top:.5rem}', $muted, array($beside), array(array(), array(), array(), array('margin_top' => '8px')), array()),
    'a margin below the row' => array($region($caption, $readout), $css . $row . '.row{margin-bottom:8px}', $muted, array($beside), array_merge(array_fill(0, 3, array('margin_bottom' => '8px')), array(array())), array()),
    'a grid row' => array($region($caption, $readout), $css . '.row{display:grid;grid-template-columns:auto 1fr;column-gap:12px}', $muted, array(array('column_gap' => '12px', 'display' => 'grid', 'grid_template_columns' => 'auto 1fr')), array_fill(0, 4, array()), array()),
    'an inline line' => array($region($caption, $readout), $css . '.step{display:inline-flex}', $muted, array(array('flow' => 'inline')), array_fill(0, 4, array()), array()),
    'a row and a space that change on mobile' => array($region($caption, $readout), $css . $row . '.cart{margin-top:8px}@media (max-width:600px){.row{flex-direction:column}.cart{margin-top:16px}}', $muted, array($beside), array(array(), array(), array(), array('margin_top' => '8px')), array(array('label_row', 1, $mobile, array('flex_direction' => 'column')), array('control_row_item', 3, $mobile, array('margin_top' => '16px')))),
    'a row from a breakpoint up' => array($region($caption, $readout), $css . '@media (max-width:600px){.row{display:flex;gap:4px}}', $muted, array(array()), array_fill(0, 4, array()), array(array('label_row', 1, $mobile, array('display' => 'flex', 'gap' => '4px')))),
    'a caption above the stepper' => array($region($caption, $readout), $css, $muted, array(), array_fill(0, 4, array()), array()),
    'a column' => array($region($caption, $readout), $css . '.row{display:flex;flex-direction:column;gap:4px}', $muted, array(), array_fill(0, 4, array()), array()),
    'a one-column grid' => array($region($caption, $readout), $css . '.row{display:grid;gap:4px}', $muted, array(), array_fill(0, 4, array()), array()),
    'a visually hidden caption' => array($region($caption, $readout), $css . $row . '.caption{position:absolute}', $muted + array('position' => 'absolute'), array(), array_fill(0, 4, array()), array()),
    // Current behavior: nothing recognized as a caption adds no label evidence.
    'no caption' => array($region('', $readout), $css . $row, null, array(), array_fill(0, 4, array()), array()),
    'a heading' => array($region('<h2 class="caption">Quantity</h2>', $readout), $css . $row, null, array(), array_fill(0, 4, array()), array()),
    'a native number input' => array($region($caption, $minus . $input . $plus), $css . $row, null, array(), array_fill(0, 4, array()), array()),
    'a purchase form' => array($form, '.amount{margin-bottom:8px}', null, array(), array(array('margin_bottom' => '8px'), array()), array()),
);
foreach ($cases as $case => [$markup, $styles, $label, $rows, $members, $conditional]) {
    $graph = $compile($markup, $styles)['presentation_graph'] ?? array();
    FormPresentationGraphBuilder::assertValid($graph);
    $labels = array_column($graph['controls'], 'label', 'index');
    $assertSame($label, $labels[1]['styles'] ?? null, "$case: the caption's own styles.");
    $assertSame($rows, array_map(static fn (array $fact): array => $fact['styles'] + array_intersect_key($fact, array('flow' => true)), $graph['label_rows'] ?? array()), "$case: the row the caption shares.");
    $assertSame($rows ? array(1) : array(), array_column($graph['label_rows'] ?? array(), 'index'), "$case: a label row names its control.");
    $stacked = array_values(array_filter($graph['control_rows'] ?? array(), static fn (array $fact): bool => 'stacked' === ($fact['flow'] ?? null)));
    $assertSame(array($members), array_map(static fn (array $fact): array => array_column($fact['members'], 'styles'), $stacked), "$case: the space between stacked controls.");
    $variants = array_values(array_filter($graph['variants'], static fn (array $variant): bool => in_array($variant['role'], array('label_row', 'control_row_item'), true)));
    $assertSame($conditional, array_map(static fn (array $variant): array => array($variant['role'], $variant['member_index'] ?? $variant['index'], $variant['condition'], $variant['style_patch']), $variants), "$case: conditional facts.");
}

// Outside a form, a fieldset's visible legend captions the quantity field that
// only an ARIA attribute names, above the stepper and with its required marker.
$fieldset = static fn (string $legend, string $more = ''): string => '<div class="buy"><div class="row"><fieldset><legend class="caption">' . $legend . '</legend><div class="step">'
    . $minus . '<input type="number" value="1" aria-label="Quantity" required>' . $plus . '</div>' . $more . '</fieldset></div><button type="button" class="cart">Add to Cart</button></div>';
$required = 'Quantity<span aria-hidden="true">*</span>';
foreach (array(
    'a visible legend' => array($fieldset($required), '', array('Quantity', null, '*'), $muted),
    'a hidden legend' => array($fieldset($required), '.caption{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}', array('Quantity', false, null), null),
    'a legend over two fields' => array($fieldset($required, '<select aria-label="Size"><option>S</option><option>M</option></select>'), '', array('Quantity', false, null), null),
) as $case => [$markup, $styles, $facts, $label]) {
    $entity = $compile($markup, $css . 'fieldset{display:flex;gap:4px}' . $styles);
    $quantity = array_values(array_filter($entity['controls'], static fn (array $control): bool => 'number' === ($control['type'] ?? null)))[0];
    $assertSame($facts, array($quantity['label'] ?? null, $quantity['label_visible'] ?? null, $quantity['required_text'] ?? null), "$case: the quantity's label facts.");
    $assertSame($label, array_column($entity['presentation_graph']['controls'], 'label', 'index')[$quantity['order']]['styles'] ?? null, "$case: the caption's styles.");
    $assertSame(array(), $entity['presentation_graph']['label_rows'] ?? array(), "$case: a legend shares no row.");
}

// The provider's form replaces the blocks it is anchored on. A box around the
// whole purchase keeps its own margin, and so stays outside that anchor.
foreach (array('.buy{margin-top:20px}' => false, '' => true, '.buy{margin-top:20px;display:flex}' => true) as $styles => $replaced) {
    $purchase = str_replace(array('<button type="button" class="cart">', 'Cart</button>'), array('<div class="action"><button type="button" class="cart">', 'Cart</button></div>'), $fieldset($required));
    $markup = $compile($purchase, $css . $styles)['bindings'][0]['search_block_markup'] ?? '';
    $assertSame(array($replaced, true, true), array(str_contains($markup, '"className":"buy'), str_contains($markup, 'caption'), str_contains($markup, 'Add to Cart')), "the anchor of a purchase box styled '$styles'.");
}

// A contact form's members keep their flex facts only: its margins stay with the layout graph.
$document = new DOMDocument();
$document->loadHTML('<form action="/contact" method="post"><div><div class="field"><input type="email" name="email"></div><div><button type="submit">Send</button></div></div></form>');
$graph = (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array(), '.field{margin-bottom:8px;width:50%}');
$assertSame(array(array('width' => '50%'), array()), array_column($graph['control_rows'][0]['members'] ?? array(), 'styles'), 'a contact form reports no member margins.');

// The new facts have closed keys, vocabularies and variant ownership.
[$markup, $styles] = $cases['a row and a space that change on mobile'];
$graph = $compile($markup, $styles)['presentation_graph'];
$rowVariant = array_search('label_row', array_column($graph['variants'], 'role'), true);
foreach (array(
    'an unknown key' => static function (array &$graph): void { $graph['label_rows'][0]['extra'] = true; },
    'an unknown property' => static function (array &$graph): void { $graph['label_rows'][0]['styles']['color'] = 'red'; },
    'an unknown flow' => static function (array &$graph): void { $graph['label_rows'][0]['flow'] = 'stacked'; },
    'a duplicate row' => static function (array &$graph): void { $graph['label_rows'][] = $graph['label_rows'][0]; },
    'no layout' => static function (array &$graph): void { $graph['label_rows'][0]['styles'] = $graph['label_rows'][0]['provenance'] = array(); },
    'a variant without its row' => static function (array &$graph) use ($rowVariant): void { $graph['variants'][$rowVariant]['index'] = 9; },
) as $case => $mutate) {
    $invalid = $graph;
    $mutate($invalid);
    try {
        FormPresentationGraphBuilder::assertValid($invalid);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException("Validation accepts $case.");
}
echo "purchase-stepper-caption-presentation: ok\n";
