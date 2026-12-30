<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

// #7249: Cornerstone's quantity stepper has inline controls, not flex/grid items.
$html = <<<'HTML'
<style>.form-increment .button{margin:0;padding:3px 5px}.form-input--incrementTotal{width:32px}</style>
<form method="post" action="/cart.php" data-cart-item-add>
  <input type="hidden" name="product_id" value="1">
  <div class="form-field form-field--increments">
    <div class="form-increment" data-quantity-change>
      <button class="button button--icon" data-action="dec"><span class="is-srOnly">Decrease Quantity:</span>−</button>
      <input class="form-input form-input--incrementTotal" name="qty[]" type="tel" value="1" min="1" pattern="[0-9]*">
      <button class="button button--icon" data-action="inc"><span class="is-srOnly">Increase Quantity:</span>+</button>
    </div>
  </div>
  <input type="submit" class="button button--primary" value="Add to Cart">
</form>
HTML;
$document = new DOMDocument();
$document->loadHTML($html);
$graph = (new FormPresentationGraphBuilder())->build(
    $document->getElementsByTagName('form')->item(0),
    array(),
    $document->getElementsByTagName('style')->item(0)->textContent
);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$assert('generic/computed-form-presentation/v3' === $graph['schema'], 'Inline row upgrades the v1 graph to v3.');
$assert(1 === count($graph['control_rows'] ?? array()), 'Only the nearest shared container records a row.');
$row = $graph['control_rows'][0];
$assert('inline' === ($row['flow'] ?? null), 'The row records inline flow.');
$assert(array(0, 1, 2) === array_column($row['members'], 'index'), 'The three controls are adjacent members in source order.');
$container = $document->getElementsByTagName('div')->item(1);
$assert(SourceDom::elementSelector($container) === $row['source_selector'], 'The row identifies the shared form-increment container.');
$children = array();
foreach ($container->childNodes as $child) {
    if ($child instanceof DOMElement) $children[] = $child;
}
$assert(array_map(SourceDom::elementSelector(...), $children) === array_column($row['members'], 'source_selector'), 'Members identify the three adjacent children in source order.');
FormPresentationGraphBuilder::assertValid($graph);

// A line break the source shows between two members ends the shared line.
$one = '<label><input type="radio" name="a" value="1"> One</label>';
$two = '<label><input type="radio" name="a" value="2"> Two</label>';
$shapes = array(
    'a break' => array("{$one}<br>{$two}", 'stacked'),
    'a wrapped break' => array("{$one}<span><br></span>{$two}", 'stacked'),
    'a break before the first member' => array("Pick<br>{$one} {$two}", 'inline'),
    'a break after the last member' => array("{$one} {$two}<br>", 'inline'),
    'a hidden break' => array("{$one}<br hidden>{$two}", 'inline'),
    'an inline undisplayed break' => array("{$one}<br style=\"display:none\">{$two}", 'inline'),
    'an undisplayed break' => array("{$one}<br class=\"off\">{$two}", 'inline'),
    'two controls in one member' => array("<span><input name=\"b\"><input name=\"c\"></span>{$one}<br>", 'inline'),
);
// So does a block box between two choices, but only between them and only in the flow.
$choice = static fn (string $value, string $after = '', string $attributes = ''): string => "<label{$attributes}><input type=\"radio\" name=\"a\" value=\"{$value}\"> {$value}{$after}</label>";
$shapes += array(
    'a description after each choice' => array($choice('1') . '<div>Soon</div>' . $choice('2') . '<div>Later</div>', 'stacked'),
    'a paragraph between' => array($choice('1') . '<p>Soon</p>' . $choice('2'), 'stacked'),
    'small text set as a block' => array($choice('1') . '<small class="block">Soon</small>' . $choice('2'), 'stacked'),
    'a block inside inline labels' => array($choice('1', '<div>Soon</div>') . $choice('2', '<div>Later</div>'), 'stacked'),
    'a break inside inline labels' => array($choice('1', '<br>Soon') . $choice('2', '<br>Later'), 'stacked'),
    'inputs set as blocks' => array(str_replace('<input', '<input class="block"', $choice('1') . $choice('2')), 'stacked'),
    'a block that is not displayed' => array($choice('1') . '<div class="off">Soon</div>' . $choice('2'), 'inline'),
    'a block out of the flow' => array($choice('1') . '<div style="position:absolute">Soon</div>' . $choice('2'), 'inline'),
    'a block inside inline-block labels' => array($choice('1', '<div>Soon</div>', ' class="box"') . $choice('2', '<div>Later</div>', ' class="box"'), 'inline'),
    'a block set inline' => array($choice('1') . '<div style="display:inline">or</div>' . $choice('2'), 'inline'),
    'inline text between' => array($choice('1') . '<em>or</em>' . $choice('2'), 'inline'),
    'a block after the last choice' => array($choice('1') . $choice('2') . '<div>Pick one</div>', 'inline'),
    'a block between two text fields' => array('<input name="b"><div>Or</div><input name="c">', 'inline'),
);
foreach ($shapes as $shape => list($content, $flow)) {
    $document = new DOMDocument();
    $document->loadHTML('<form action="/s"><div>' . $content . '</div></form>');
    $graph = (new FormPresentationGraphBuilder())->build($document->getElementsByTagName('form')->item(0), array(), '.off{display:none}.block{display:block}.box{display:inline-block}');
    $rows = array_filter($graph['control_rows'] ?? array(), static fn (array $row): bool => str_ends_with($row['source_selector'], 'div:nth-of-type(1)'));
    $assert(array($flow) === array_values(array_column($rows, 'flow')), "The flow follows {$shape}: {$flow}.");
}
echo "form presentation inline control row passed\n";
