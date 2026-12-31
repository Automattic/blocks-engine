<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder;

$html = '<form method="post"><div class="fields"><div><label for="name">Name</label><input id="name" name="name"></div><div><label for="email">Email</label><input id="email" name="email" type="email"></div></div><button type="submit">Send</button></form>';
$baseCss = 'form, .fields, .fields > div { display:flex; gap:12px; color:#123456; } label { font-size:14px; } input { padding:8px; }';
$css = $baseCss;
for ($i = 0; $i < 500; ++$i) $css .= ':host(.unrelated-' . $i . ') { color:red; }';
$result = (new HtmlTransformer())->transform($html, array('static_css' => $css))->toArray();
$graph = $result['fallbacks'][0]['layout_graph'];
if (count($graph['diagnostics']) > 9 || !in_array('unsupported_selectors:500', $graph['diagnostics'], true)) throw new RuntimeException('Stylesheet diagnostics must contain one count and at most eight samples.');
FormLayoutGraphBuilder::assertValid($graph);
$strip = static function (array $value) use (&$strip): array {
    unset($value['diagnostics'], $value['unsupported_rules'], $value['metrics']);
    foreach ($value as &$item) if (is_array($item)) $item = $strip($item);
    return $value;
};
$hash = hash('sha256', json_encode($strip($result), JSON_THROW_ON_ERROR));
// Includes native Groups, single-page selector compaction and the generated
// layout-shell editor script (its anchors cancel canvas navigation, its
// inner-blocks carrier is marked) and carrier rule in the artifact report.
// Also includes the shared helpers in the input and button scripts, and the
// native submit's UA chrome in the presentation graph (stated as paint values,
// not reverts), the input script's size attribute, and what each wrapper
// holds besides controls. The hash covers the layout graph limits. Labels carry
// the marker class that rewritten `label` rules select.
if ('a9b40f2dc048b267fb79e692dcb68ff3c2922caa9f3e8c56030cc4401766c269' !== $hash) throw new RuntimeException('Non-diagnostic output must retain form intent and the control-row presentation baseline: ' . $hash);
$invalid = $graph;
$invalid['diagnostics'][] = 'unsupported_selector::host(.extra)';
try {
    FormLayoutGraphBuilder::assertValid($invalid);
    throw new RuntimeException('Validator must reject more than eight samples.');
} catch (InvalidArgumentException) {
}
echo "form layout stylesheet diagnostic budget passed\n";
