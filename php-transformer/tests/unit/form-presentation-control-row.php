<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$document = new DOMDocument();
$document->loadHTML('<form><div class="purchase"><div class="quantity"><input type="number" name="quantity"></div><div class="submit"><button type="submit">Buy</button></div></div></form>');
$css = '
.purchase { display:flex; align-items:start; width:100%; gap:11px; column-gap:11px; grid-template-columns:1fr }
.quantity { flex:3 1 0; min-width:0 }
.submit { flex:10 1 0 }
@media (max-width:600px) {
    .purchase { flex-wrap:wrap }
    .quantity { flex:1 1 90px }
    .submit { flex-grow:2 }
}';
$graph = (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array(), $css);
$row = $graph['control_rows'][0] ?? array();
// Row-only properties describe the row fact, never shared element presentation consumed by layout graphs.
$element = (new FormPresentationGraphBuilder())->buildElement($document->getElementsByTagName('div')->item(0), array(), $css);
$variants = array_values(array_filter($graph['variants'], static fn (array $variant): bool => in_array($variant['role'], array('control_row', 'control_row_item'), true)));
$assert = static function (bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
};
$assert('generic/computed-form-presentation/v3' === $graph['schema'], 'row facts select the versioned schema');
$assert('11px' === ($row['styles']['gap'] ?? null) && 'flex' === ($row['styles']['display'] ?? null), 'shared row retains display and gap');
$assert('3' === ($row['members'][0]['styles']['flex_grow'] ?? null) && '10' === ($row['members'][1]['styles']['flex_grow'] ?? null), 'member wrappers retain the source proportions');
$assert('0' === ($row['members'][0]['styles']['min_width'] ?? null) && isset($row['source_selector'], $row['members'][0]['source_selector']), 'row and item selectors identify source elements');
$assert(3 === count($variants) && 'wrap' === ($variants[0]['style_patch']['flex_wrap'] ?? null) && '90px' === ($variants[1]['style_patch']['flex_basis'] ?? null) && '2' === ($variants[2]['style_patch']['flex_grow'] ?? null), 'one media condition carries container and member patches');
$assert(!empty($row['provenance']) && !empty($row['members'][0]['provenance']) && !empty($variants[0]['condition']) && !empty($variants[0]['provenance']), 'base and conditional facts retain provenance');
$assert(!isset($element['styles']['column_gap']) && !isset($element['styles']['grid_template_columns']) && '11px' === ($row['styles']['column_gap'] ?? null), 'row-only properties stay out of element presentation');
FormPresentationGraphBuilder::assertValid($graph);
foreach (array('unknown_key', 'wrong_property', 'unknown_member', 'unknown_row', 'unknown_precedence', 'missing_layout') as $mutation) {
    $invalid = $graph;
    if ('unknown_key' === $mutation) $invalid['control_rows'][0]['extra'] = true;
    if ('wrong_property' === $mutation) $invalid['control_rows'][0]['members'][0]['styles']['color'] = 'red';
    if ('unknown_member' === $mutation) $invalid['variants'][count($invalid['variants']) - 1]['member_index'] = 127;
    if ('unknown_row' === $mutation) $invalid['variants'][count($invalid['variants']) - 1]['index'] = 127;
    if ('unknown_precedence' === $mutation) $invalid['variants'][count($invalid['variants']) - 1]['precedence']['flex-grow']['extra'] = true;
    if ('missing_layout' === $mutation) {
        $invalid['control_rows'][0]['styles'] = array();
        $invalid['control_rows'][0]['provenance'] = array();
    }
    try {
        FormPresentationGraphBuilder::assertValid($invalid);
        $assert(false, 'strict validation rejects ' . $mutation);
    } catch (InvalidArgumentException) {
        // Expected: row facts have closed keys, property vocabularies and variant ownership.
    }
}
// Block flow: a block-level member breaks the shared line, so the nearest ancestor records a stacked row.
$flow = static function (string $html, string $css = ''): array {
    $document = new DOMDocument();
    $document->loadHTML($html);
    return (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array(), $css);
};
$stacked = $flow('<form><div class="product"><div class="inventory"><label>Quantity</label><input type="number" name="quantity"></div><div class="buy"><button type="submit" class="add">Add</button></div></div></form>', '.add { display:inline-block }');
$assert(array('stacked') === array_column($stacked['control_rows'] ?? array(), 'flow') && 2 === count($stacked['control_rows'][0]['members']), 'block-level members record one stacked row at the nearest ancestor');
FormPresentationGraphBuilder::assertValid($stacked);
$invalid = $stacked;
$invalid['control_rows'][0]['flow'] = 'row';
try {
    FormPresentationGraphBuilder::assertValid($invalid);
    $assert(false, 'strict validation rejects an unknown flow');
} catch (InvalidArgumentException) {
    // Expected: flow is a closed vocabulary.
}
// A purchase form's provider puts quantity and button on one line, so the form's own block flow is a fact there.
$purchase = '<form action="/cart/add" method="post"><div class="amount"><input type="text" name="quantity" value="1"></div><div class="buy"><button type="submit">Add to cart</button></div></form>';
$owned = $flow($purchase, '.amount { display:flex }');
$assert(array('stacked') === array_column($owned['control_rows'] ?? array(), 'flow') && array(0, 1) === array_column($owned['control_rows'][0]['members'], 'index'), 'a purchase form records its own stacked flow');
FormPresentationGraphBuilder::assertValid($owned);
foreach (array(
    'a floated quantity shares the button line' => array($purchase, '.amount { float:left }'),
    'a quantity floated at one breakpoint is not stacked' => array($purchase, '@media (min-width:768px) { .amount { float:left } }'),
    'inline boxes share one line' => array($purchase, '.amount, .buy { display:inline-block }'),
    'a contact form keeps its default stacking unreported' => array('<form action="/contact" method="post"><div><input type="email" name="email"></div><div><button type="submit">Send</button></div></form>', ''),
) as $message => $case) {
    $assert(!in_array('stacked', array_column($flow(...$case)['control_rows'] ?? array(), 'flow'), true), $message);
}
// The provider drops the wrappers between stacked purchase controls, so the row states the space they made.
$spaced = '<form action="/cart/add" method="post"><div class="amount"><input type="text" name="quantity" value="1"></div><div class="line"><input type="hidden" name="id" value="7"><div class="buy"><span></span><button type="submit">Add to cart</button></div></div></form>';
$margins = '.amount { margin-bottom:10px } .buy { margin:.625rem 0 20px } button { display:block; width:100% }';
$space = static function (array $graph) use ($assert): array {
    $assert(array('stacked') === array_column($graph['control_rows'] ?? array(), 'flow'), 'the spaced purchase form stays stacked');
    FormPresentationGraphBuilder::assertValid($graph);
    $sides = array_flip(array('margin_top', 'margin_bottom'));
    $result = array();
    foreach ($graph['control_rows'][0]['members'] as $position => $member) $result[$position] = array_intersect_key($member['styles'], $sides);
    foreach ($graph['variants'] as $variant) {
        $patch = array_intersect_key($variant['style_patch'], $sides);
        if ('control_row_item' === $variant['role'] && $patch) $result[$variant['member_index'] . '@' . $variant['condition']['query']] = $patch;
    }
    return $result;
};
foreach (array(
    'a flex wrapper keeps both margins apart' => array($spaced, $margins . '.line { display:flex }', array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'))),
    'nested block margins collapse into one space' => array($spaced, $margins . '.buy { margin-top:16px }', array(array('margin_bottom' => '16px'), array('margin_bottom' => '20px'))),
    'padding keeps a nested margin from collapsing' => array($spaced, $margins . '.line { padding-top:1px }', array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'))),
    'content between the controls keeps their margins apart' => array(str_replace('<div class="line">', '<p>In stock</p><div class="line">', $spaced), $margins, array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'))),
    'content above the button owns the wrapper edge' => array(str_replace('<span></span>', '<p>Ships today</p>', $spaced), $margins . '.line { display:flex } button { margin-top:9px }', array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'))),
    'a breakpoint restates the space it changes' => array($spaced, $margins . '.line { display:flex } @media (min-width:600px) { .amount { margin-bottom:20px } } @media (min-width:900px) { .buy { margin-bottom:5px } }', array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'), '0@(min-width:600px)' => array('margin_bottom' => '20px'), '1@(min-width:900px)' => array('margin_bottom' => '5px'))),
    'nested breakpoints on two wrappers add up' => array($spaced, $margins . '.line { display:flex } @media (min-width:900px) { .buy { margin-bottom:30px } } @media (min-width:600px) { .line { margin-bottom:5px } }', array(array('margin_bottom' => '10px'), array('margin_bottom' => '20px', 'margin_top' => '10px'), '1@(min-width:600px)' => array('margin_bottom' => '25px'), '1@(min-width:900px)' => array('margin_bottom' => '35px'))),
    'an unresolvable margin is not reported' => array($spaced, '.amount { margin-bottom:5% } .buy { margin-bottom:20px }', array(array(), array('margin_bottom' => '20px'))),
) as $message => $case) {
    $actual = $space($flow($case[0], $case[1]));
    $assert(array_filter($case[2]) === array_filter($actual), $message . ': ' . json_encode($actual));
}
// One form shared by captured devices takes other classes, and other space, on each of them.
$shared = '<form><div class="amount wide" data-blocks-engine-capture-device-class="{&quot;desktop&quot;:&quot;amount wide&quot;,&quot;mobile&quot;:&quot;amount narrow&quot;}"><input type="number" name="quantity"></div><div class="buy"><button type="submit">Add to cart</button></div></form>';
foreach (array('form' => $shared, 'formless region' => str_replace(array('<form>', '</form>'), array('<section>', '</section>'), $shared)) as $case => $html) {
    $document = new DOMDocument();
    $document->loadHTML($html);
    $graph = (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form' === $case ? 'form' : 'section')->item(0), array(), '.wide { margin-bottom:32px } .narrow { margin-bottom:24px } .buy { margin-bottom:12px }');
    $members = $graph['control_rows'][0]['members'] ?? array();
    $assert('32px' === ($members[0]['styles']['margin_bottom'] ?? null), "{$case}: the resting space is the desktop's");
    $assert(array('mobile' => array('margin_bottom' => '24px')) === ($members[0]['devices'] ?? null), "{$case}: a phone keeps its own space: " . json_encode($members));
    $assert(!isset($members[1]['devices']), "{$case}: space every device shares is stated once");
    FormPresentationGraphBuilder::assertValid($graph);
    $graph['control_rows'][0]['members'][0]['devices']['mobile']['color'] = 'red';
    try {
        FormPresentationGraphBuilder::assertValid($graph);
        $assert(false, "{$case}: a device states nothing but space");
    } catch (InvalidArgumentException) {
    }
}
// Any other form keeps its wrappers' space to its own provider.
$contact = $flow('<form action="/contact" method="post"><div class="fields"><div class="buy"><input type="email" name="email"></div><div><button type="submit">Send</button></div></div></form>', $margins);
$assert(array('stacked') === array_column($contact['control_rows'] ?? array(), 'flow') && !isset($contact['control_rows'][0]['members'][0]['styles']['margin_bottom']), 'a contact form reports no control spacing');
echo "form presentation control row passed\n";
