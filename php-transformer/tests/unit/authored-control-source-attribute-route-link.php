<?php
declare(strict_types=1);

/**
 * An authored control's link lives in a link-bearing block attribute.
 *
 * A captured dialog trigger that is an `<a href>` converts to an authored
 * button. The materializer resolves each plan route to its final WordPress
 * permalink in the saved markup and in the attribute keys the site plan names
 * as link-bearing (`href`, `url`, `action`). When the button kept its link in
 * a `sourceAttributes` name/value pair instead, only the saved markup moved
 * (`/cart` became `/cart/`), save() rebuilt the stale link from the pair, and
 * Gutenberg reported the block invalid. Here the plan's routes are resolved
 * the way the materializer resolves them, and the generated save() must still
 * rebuild exactly the stored markup. A link that names no artifact page is
 * neutralized in both places too.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
	if ($condition) return;
	++$failures;
	fwrite(STDERR, "FAIL: {$message}\n" . ('' !== $context ? substr($context, 0, 1600) . "\n" : ''));
};

// The reduced page from the import loop: a captured dialog trigger anchor.
$page = static fn (string $href): string => '<!DOCTYPE html><html><head></head><body><a role="button" href="' . $href . '" data-blocks-engine-capture-dialog-trigger="dialog-0" aria-controls="dialog-0"></a></body></html>';

/** @return array{0: ?array, 1: string, 2: string, 3: string} attributes, saved markup, block markup, editor script */
$control = static function (string $href) use ($page): array {
	$result = (new ArtifactCompiler())->compile(array(
		'entrypoint' => 'website/index.html',
		'files' => array(
			'website/index.html' => $page($href),
			'website/cart/index.html' => '<main><h1>Cart</h1></main>',
		),
	))->toArray();
	$script = '';
	foreach ($result['source_reports']['companion_plugin_payload']['blocks'] ?? array() as $block) {
		if ('authored-button' === ($block['name'] ?? null)) $script = (string) ($block['assets']['index.js'] ?? '');
	}
	foreach ($result['source_reports']['wordpress_site_plan']['pages'] ?? array() as $plan) {
		if ('website/index.html' !== ($plan['source_path'] ?? null)) continue;
		$markup = (string) ($plan['canonical_block_markup'] ?? '');
		if (!preg_match('~<!-- wp:custom/authored-button (\{.*?\}) -->(.*?)<!-- /wp:custom/authored-button -->~s', $markup, $match)) return array(null, '', $markup, $script);
		return array(json_decode($match[1], true), $match[2], $match[0], $script);
	}
	return array(null, '', '', $script);
};

// The materializer's route resolution: every plan route becomes its WordPress
// permalink in saved markup links and in link-bearing JSON attribute keys.
$materialize = static fn (string $markup): string => (string) preg_replace('~((?:\bhref=|"href":)")(/[a-z0-9-]+)(")~i', '$1$2/$3', $markup);

$save = static function (string $script, array $attributes): string {
	$program = 'let settings;'
		. 'const RawHTML = () => null;'
		. 'const createElement = (type, props, ...children) => ({ type, props: props || {}, children });'
		. 'globalThis.window = { wp: { blocks: { registerBlockType: (name, value) => { settings = value; } }, blockEditor: { useBlockProps: (props) => props, InspectorControls: () => null }, element: { createElement, Fragment: () => null, RawHTML }, components: {} } };'
		. $script
		. ';const attributes = ' . json_encode((object) $attributes, JSON_THROW_ON_ERROR) . ';'
		. 'for (const [name, schema] of Object.entries(settings.attributes || {})) if (!(name in attributes) && "default" in schema) attributes[name] = schema.default;'
		. 'const saved = settings.save({ attributes });'
		. 'process.stdout.write(saved.type === RawHTML ? String(saved.children[0]) : "");';
	$process = proc_open(array('node', '--input-type=module'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($process)) return '';
	fwrite($pipes[0], $program);
	fclose($pipes[0]);
	$output = (string) stream_get_contents($pipes[1]);
	$error = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	if (0 !== proc_close($process)) fwrite(STDERR, $error);
	return $output;
};

// A source document path resolves to the page route, and the resolved
// permalink still validates: save() rebuilds the stored markup.
[$attrs, $saved, $markup, $script] = $control('/cart/index.html');
$assert(is_array($attrs) && '' !== $script, 'the trigger converts to an authored button with an editor script', $markup);
$assert(1 === preg_match('~^<a\b[^>]*\shref="/cart"~', $saved), 'the saved control links to the cart route', $markup);
$assert('/cart' === ($attrs['href'] ?? null), 'the link is the control\'s href attribute', $markup);
$assert(!in_array('href', array_column($attrs['sourceAttributes'] ?? array(), 'name'), true), 'no source attribute pair carries the link', $markup);
$materialized = $materialize($markup);
preg_match('~<!-- wp:custom/authored-button (\{.*?\}) -->(.*?)<!-- /wp:custom/authored-button -->~s', $materialized, $match);
$assert(str_contains($match[2] ?? '', 'href="/cart/"'), 'the materialized control links to the cart permalink', $materialized);
$rebuilt = $save($script, json_decode($match[1] ?? '{}', true));
$assert(($match[2] ?? null) === $rebuilt, 'save() rebuilds the materialized control, so Gutenberg validates it', "stored: " . ($match[2] ?? '') . "\nsave(): " . $rebuilt);

// A document-relative link to no artifact page is neutralized in both places.
[$attrs, $saved, $markup] = $control('missing.html');
$assert(1 === preg_match('~^<a\b[^>]*\shref="#"~', $saved), 'the saved control neutralizes the unresolved link', $markup);
$assert('#' === ($attrs['href'] ?? null), 'the href attribute carries the same neutralized link', $markup);

// Only link-bearing keys are links. A hidden input named "action" keeps its
// submitted value, while the control's href beside it still resolves.
$links = new RouteLinks('https://example.test/', 'https://example.test', array('website/policies/index.html' => '/policies'), array(), null, array(), array());
$markup = $links->markup('<!-- wp:custom/authored-input {"name":"action","type":"hidden","value":"subscribe"} /--><!-- wp:custom/authored-button {"tagName":"a","href":"missing.html"} --><a href="missing.html">x</a><!-- /wp:custom/authored-button -->', 'website/policies/index.html');
$assert(str_contains($markup, '{"name":"action","type":"hidden","value":"subscribe"}'), 'a hidden input named action keeps its value', $markup);
$assert(!str_contains($markup, '"href":"missing.html"') && !str_contains($markup, 'href="missing.html"'), 'the control href still resolves', $markup);

if ($failures > 0) exit(1);
echo "Authored control route link passed\n";
