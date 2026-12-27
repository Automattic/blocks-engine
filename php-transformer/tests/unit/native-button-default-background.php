<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$fixture = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/native-button-default-background-fixture.php')), true, 512, JSON_THROW_ON_ERROR);
$assert = static function (bool $condition, string $message) use ($fixture): void {
	if ( ! $condition ) {
		fwrite(STDERR, "FAIL: {$message}\nGenerated CSS:\n{$fixture['css']}\n");
		exit(1);
	}
};
$buttons = array();
$collectButtons = static function (array $blocks) use (&$collectButtons, &$buttons): void {
	foreach ($blocks as $block) {
		if ('core/button' === ($block['blockName'] ?? '')) $buttons[] = $block;
		$collectButtons($block['innerBlocks'] ?? array());
	}
};
$collectButtons($fixture['blocks']);
$assert('core/button' === ($buttons[0]['blockName'] ?? ''), 'brand anchor is promoted to canonical core/button');
$assert(str_contains($buttons[0]['attrs']['className'] ?? '', 'blocks-engine-native-button-alignment-start'), 'brand anchor uses the native alignment fallback');
$assert(1 === preg_match('/blocks-engine-native-button-(?!alignment-)[^"\s]+/', $fixture['candidate'], $guardMarker), 'transparent fallback emits a unique per-control marker');
$assert(str_contains($fixture['css'], '.' . $guardMarker[0] . '.' . $guardMarker[0] . '>.wp-block-button__link:not([style*="background"])') && str_contains($fixture['css'], 'background-color:transparent!important'), 'transparent reset is attached only to the brand control marker');
$assert(str_contains($fixture['css'], '.responsive:not(:where(') && str_contains($fixture['css'], ':hover{background-color:rgb(0,170,0)}') && str_contains($fixture['css'], '@media(max-width:600px)'), 'responsive source hover and breakpoint fills stay in projected stylesheet rules');
// A fill stated only for high-contrast mode leaves the button unfilled in every
// other: core's dark default must not show there.
$highContrast = (new HtmlTransformer())->transform('<a class="cta-button" href="/x">Follow</a>', array('static_css' => '.cta-button{display:inline-block;padding:12px 24px;border-radius:4px;color:#111}@media (forced-colors:active){.cta-button{background:buttonface!important}}'))->toArray();
$assert(1 === preg_match('/@media \(forced-colors:none\)\{[^{}]*\.wp-block-button__link[^{}]*\{background-color:transparent!important\}/', implode("\n", array_column($highContrast['assets'], 'content'))), 'a high-contrast fill keeps the transparent fallback in normal colors');
$nativeButton = array_values(array_filter($buttons, static fn (array $block): bool => 'button' === ($block['attrs']['tagName'] ?? '')))[0] ?? array();
$assert(array() !== $nativeButton, 'source <button> lowers to a button-tag core/button');
$assert(! isset($nativeButton['attrs']['style']['border']['radius']), 'user-agent painted button is not given an author corner radius');
$assert(1 === preg_match('/(blocks-engine-control-[0-9a-f]+-\d+)/', (string) ($nativeButton['attrs']['className'] ?? ''), $nativeMarker), 'source <button> carries its control marker');
// Each chrome family the author leaves unstated stays the browser's: an
// authored radius or border keeps the `buttonface` fill and the other families.
// A family reverts through any class the button carries: its marker, or the
// class every button keeping that family shares.
$revertedFamilies = static function (array $attrs) use ($fixture): array {
	$reverted = array();
	foreach (array('background-color', 'border-style', 'border-width', 'border-color', 'border-radius') as $property) {
		foreach (preg_split('/\s+/', (string) ($attrs['className'] ?? '')) as $class) {
			if ('' !== $class && 1 === preg_match('/\.' . preg_quote($class, '/') . '\.' . preg_quote($class, '/') . '>\.wp-block-button__link[^{]*\{[^}]*' . preg_quote($property, '/') . ':revert!important/', $fixture['css'])) {
				$reverted[] = $property;
				break;
			}
		}
	}
	return $reverted;
};
$nativeButtons = array_column(array_filter(array_column($buttons, 'attrs'), static fn (array $attrs): bool => 'button' === ($attrs['tagName'] ?? '')), null, 'text');
foreach (array(
	'Copy link' => array('background-color', 'border-style', 'border-width', 'border-color', 'border-radius'),
	'Register' => array('background-color', 'border-style', 'border-width', 'border-color'),
	'Get started' => array('background-color'),
	'Send' => array('background-color', 'border-radius'),
) as $label => $families) {
	$assert($families === $revertedFamilies($nativeButtons[$label] ?? array()), "{$label} reverts only the expected user-agent chrome on its saved button");
}
// The border revert reads nothing of the button, so the buttons keeping the
// user-agent border share one copy of it rather than one per button.
$assert(1 === substr_count($fixture['css'], 'border-style:revert!important') && 1 === substr_count($fixture['css'], 'border-color:revert!important'), 'buttons keeping the user-agent border share one border revert');
$assert(! str_contains((string) ($nativeButtons['Get started']['className'] ?? ''), 'is-style-outline'), 'button showing the user-agent fill is not an outline button');
// Providers materialize the form's graph rather than the standalone core/button.
$form = (new HtmlTransformer())->transform(
	'<form method="post" action="/contact"><input name="email" type="email">'
	. '<input type="button" class="contact-form-button contact-form-button-submit" value="Send">'
	. '<button type="submit">Submit</button><button class="filled">Filled</button>'
	. '<button class="responsive-fill">Responsive fill</button><button class="custom">Custom</button>'
	. '<button class="interactive">Interactive</button><button class="responsive-custom">Responsive custom</button>'
	. '<button class="reset">Reset</button></form>',
	array('static_css' => 'button,html input[type="button"],input[type="reset"],input[type="submit"]{-webkit-appearance:button}'
		. '.contact-form-button { color:#9a988b; border:2px outset #000 }'
		. '.filled { background:transparent } @media (max-width:600px) { .responsive-fill { background-color:red } .responsive-custom { -webkit-appearance:NoNe !important } }'
		. '.custom { appearance:none } .interactive:hover { background-color:red } .reset { all:unset }'
		. '.responsive-custom, .reset { color:#123456 }')
)->toArray()['fallbacks'][0];
$rows = array_column($form['presentation_graph']['controls'], 'control', 'index');
$styles = static fn (int $index): array => $rows[$index]['styles'] ?? array();
$assert('buttonface' === ($styles(1)['background_color'] ?? null), 'form input button carries the UA ButtonFace fill');
$assert('buttonface' === ($styles(2)['background_color'] ?? null), 'form button submit carries the UA ButtonFace fill');
$assert(array('background_color' => 'buttonface', 'border' => '2px outset #000', 'border_radius' => '0px', 'color' => '#9a988b') === $styles(1), 'form input button keeps its authored border and text color, adding only its unauthored chrome');
$assert(array('background_color', 'border_color', 'border_radius', 'border_style', 'border_width', 'color') === array_keys($styles(2)), 'plain form submit carries only the standalone guard properties');
// A provider saves the control as a <button> on the front end but as a
// RichText <div> in the editor. `revert` resolves to the saved element's own
// UA rule, so a reverted border is none in the editor (4px shorter than the
// front end) and a reverted color inherits: the graph states the UA paint.
$assert(array('background_color' => 'buttonface', 'border_color' => 'buttonborder', 'border_radius' => '0px', 'border_style' => 'outset', 'border_width' => '2px', 'color' => 'buttontext') === $styles(2), 'plain form submit states the UA button paint as element-independent values');

// A button with an authored fill and no text colour keeps the browser's: the
// theme's button colour is made for the theme's own fill.
$filled = (new HtmlTransformer())->transform(
	'<form><input name="q"><button class="pale">Add</button><button class="pale ink">Send</button><button class="pale reset">Reset</button></form>',
	array('static_css' => '.pale{background:#eee}.ink{color:#123}.reset{all:unset}')
)->toArray();
$colors = array_map(static fn (array $row): ?string => $row['control']['styles']['color'] ?? null, array_column($filled['fallbacks'][0]['presentation_graph']['controls'], null, 'index'));
$assert(array('buttontext', '#123', null) === array_slice(array_values($colors), -3), 'only a filled button that states no text colour names the browser default: ' . json_encode($colors));
foreach ($rows as $index => $row) {
	foreach ($row['styles'] ?? array() as $property => $value) {
		$assert(! in_array(strtolower(trim((string) $value)), array('revert', 'revert-layer'), true), "control {$index} {$property} does not revert to the saved element's user-agent rule");
	}
}
$assert(! isset($styles(0)['background_color']), 'data-entry input does not get button chrome');
$assert(array('background' => 'transparent', 'color' => 'buttontext') === $styles(3), 'authored transparent shorthand suppresses UA chrome other than the text colour');
$assert(array('color' => 'buttontext') === $styles(4), 'responsive author fill suppresses base UA chrome other than the text colour');
$assert(array('appearance' => 'none', 'color' => 'buttontext') === $styles(5), 'appearance reset suppresses UA chrome other than the text colour');
$assert(array() === $styles(6), 'authored hover fill stays with the interaction stylesheet');
$assert(isset($rows[7]) && ! isset($styles(7)['background_color']), 'mixed-case prefixed appearance reset at a breakpoint suppresses base UA chrome');
$assert(isset($rows[8]) && ! isset($styles(8)['background_color']), 'authored all shorthand suppresses UA chrome');
fwrite(STDOUT, "native button default background tests: passed\n");
