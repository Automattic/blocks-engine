<?php
declare(strict_types=1);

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
$nativeButton = array_values(array_filter($buttons, static fn (array $block): bool => 'button' === ($block['attrs']['tagName'] ?? '')))[0] ?? array();
$assert(array() !== $nativeButton, 'source <button> lowers to a button-tag core/button');
$assert(! isset($nativeButton['attrs']['style']['border']['radius']), 'user-agent painted button is not given an author corner radius');
$assert(1 === preg_match('/(blocks-engine-control-[0-9a-f]+-\d+)/', (string) ($nativeButton['attrs']['className'] ?? ''), $nativeMarker), 'source <button> carries its control marker');
// Each chrome family the author leaves unstated stays the browser's: an
// authored radius or border keeps the `buttonface` fill and the other families.
// A family reverts through any class the button carries: its marker, or the
// class every button keeping that family shares.
$revertedFamilies = static function (array $block) use ($fixture): array {
	$reverted = array();
	foreach (array('background-color', 'border-style', 'border-width', 'border-color', 'border-radius') as $property) {
		foreach (preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) as $class) {
			if ('' !== $class && 1 === preg_match('/\.' . preg_quote($class, '/') . '\.' . preg_quote($class, '/') . '>\.wp-block-button__link[^{]*\{[^}]*' . preg_quote($property, '/') . ':revert!important/', $fixture['css'])) {
				$reverted[] = $property;
				break;
			}
		}
	}
	return $reverted;
};
$assert(array('background-color', 'border-style', 'border-width', 'border-color', 'border-radius') === $revertedFamilies($nativeButton), 'user-agent painted button reverts every chrome family to the browser chrome');
$nativeButtons = array_values(array_filter($buttons, static fn (array $block): bool => 'button' === ($block['attrs']['tagName'] ?? '')));
$assert(array('background-color', 'border-style', 'border-width', 'border-color') === $revertedFamilies($nativeButtons[1] ?? array()), 'button with only an authored radius keeps the user-agent fill and border');
$assert(array('background-color') === $revertedFamilies($nativeButtons[2] ?? array()), 'button with an authored border keeps the user-agent fill');
// The border revert reads nothing of the button, so the buttons keeping the
// user-agent border share one copy of it rather than one per button.
$assert(1 === substr_count($fixture['css'], 'border-style:revert!important') && 1 === substr_count($fixture['css'], 'border-color:revert!important'), 'buttons keeping the user-agent border share one border revert');
$assert(! str_contains((string) ($nativeButtons[2]['attrs']['className'] ?? ''), 'is-style-outline'), 'button showing the user-agent fill is not an outline button');
fwrite(STDOUT, "native button default background tests: passed\n");
