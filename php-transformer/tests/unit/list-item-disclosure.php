<?php
declare(strict_types=1);

// A collapsible section that is the content of a list item (a toggle button
// and the collapsed panel beside it) becomes one core/details inside the item.
// The item keeps its own classes, id and box, and nothing repeats them. A list
// the accordion recognizer owns stays one accordion.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $markup) use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$markup}\n");
};

$css = '<style>li{margin:0;padding:0}.sections{padding:0}.section{border-bottom:1px solid #333;padding:16px 0;list-style:none}.toggle{display:flex;width:100%;padding:0;border:0;background:transparent}.title{flex:1}.copy{padding-top:16px}</style>';
$icon = '<div class="icon"><svg viewBox="0 0 15 15" width="15" height="15"><path d="M6 5L6 0 5 0 5 5z"/></svg></div>';
$pair = static fn (string $id, string $title, bool $open = false): string => '<button type="button" class="toggle" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '" ' . CaptureEvidence::COMPONENT_DISCLOSURE . '="0"><h2 class="title">' . $title . '</h2>' . $icon . '</button>'
    . '<div id="' . $id . '" style="' . ($open ? 'height:auto' : 'height:0;overflow:hidden') . '" aria-hidden="' . ($open ? 'false' : 'true') . '"><div style="' . ($open ? '' : 'display:none') . '"><div class="copy"><p>Text of ' . $title . '</p></div></div></div>';
$item = static fn (string $content, string $attributes = ''): string => '<li class="section" id="section-one"' . $attributes . '>' . $content . '</li>';
$page = static fn (string $items): string => '<!doctype html><html><head>' . $css . '</head><body><main><h1>Product</h1><ul class="sections">' . $items . '</ul></main></body></html>';
$plain = '<li class="section"><div><h3>Care</h3><p>Wash cold.</p></div></li>';

$cases = array(
    'lone item' => $item($pair('panel-a', 'Delivery information')),
    'beside a plain item' => $plain . $item($pair('panel-a', 'Delivery information')),
    'with content around it' => $item('<p>Before</p>' . $pair('panel-a', 'Delivery information') . '<p>After</p>'),
    // The list's member wrapper lowers its items on the second path.
    'in a member wrapper' => '<div>' . $item($pair('panel-a', 'Delivery information')) . '</div>',
);
// A rule that would keep the panel's wrapper hidden in the open details.
$hiddenWrapper = '/\.be-inline-geometry-[a-f0-9]+\{[^}]*display:\s*none/';
foreach ($cases as $case => $items) {
    $result = (new HtmlTransformer())->transform($page($items))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $assert(1 === substr_count($markup, '<!-- wp:details'), "{$case}: the toggle and its panel are one core/details", $markup);
    $assert(1 === preg_match('/<ul class="wp-block-group sections[ "]/', $markup), "{$case}: the list stays a list", $markup);
    $assert(1 === preg_match('/<li id="section-one" class="wp-block-group section[ "][^>]*style="[^"]*border-bottom-width:1px[^"]*padding-top:16px/', $markup), "{$case}: the item keeps its id, class and box", $markup);
    $assert(1 === substr_count($markup, 'id="section-one"'), "{$case}: the item's id is saved once", $markup);
    $assert(1 === preg_match('/<details class="wp-block-details blocks-engine-disclosure-summary-[a-f0-9]+">/', $markup), "{$case}: the closed details does not repeat the item's class or box", $markup);
    $assert(1 === preg_match('/<summary><span class="toggle[ "][^>]*><h2 class="title">Delivery information<\/h2><div class="icon"><svg/', $markup), "{$case}: the summary keeps the heading and icon", $markup);
    $assert(1 === substr_count($markup, 'Text of Delivery information') && 1 === preg_match('/<\/summary>.*Text of Delivery information.*<\/details>/s', $markup), "{$case}: the panel text is inside the details, once", $markup);
    $assert(0 === preg_match($hiddenWrapper, (string) json_encode($result)), "{$case}: the opened panel shows its text", $markup);
    $assert(!str_contains($markup, '<button') && !str_contains($markup, '<!-- wp:html'), "{$case}: no dead toggle is left", $markup);
    $assert('pass' === $result['source_reports']['wp_block_validity']['status'] && array() === $result['fallbacks'], "{$case}: the blocks are valid", $markup);
    if ('with content around it' === $case) $assert(1 === preg_match('/Before.*<details.*<\/details>.*After/s', $markup), "{$case}: the content keeps its place", $markup);
}

$result = (new HtmlTransformer())->transform($page($item($pair('panel-a', 'Delivery')) . $item($pair('panel-b', 'Returns'))))->toArray();
$markup = (string) $result['serialized_blocks'];
$assert(2 === substr_count($markup, '<!-- wp:accordion-item') && !str_contains($markup, '<!-- wp:details'), 'a list of sections stays one accordion', $markup);
$assert(1 === substr_count($markup, 'Text of Delivery') && 1 === substr_count($markup, 'Text of Returns'), 'accordion text is saved once', $markup);
$assert(0 === preg_match($hiddenWrapper, (string) json_encode($result)), 'an opened accordion panel shows its text', $markup);

$markup = (string) (new HtmlTransformer())->transform($page($item($pair('panel-a', 'Delivery'), ' style="display:flex;flex-direction:column"')))->toArray()['serialized_blocks'];
$assert(!str_contains($markup, '<!-- wp:details') && 1 === substr_count($markup, 'Text of Delivery'), 'an item that lays out its own children keeps them', $markup);

// The captured page and its interaction record.
$url = 'https://example.test/product/';
$state = static fn (string $id): array => array('id' => $id, 'html' => $pair('panel-a', 'Delivery information', 'open' === $id));
$report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'pages' => array(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_V2_SCHEMA, 'sourceUrl' => $url, 'components' => array(array(
    'kind' => 'disclosure', 'status' => 'captured', 'initial' => 'closed',
    'selector' => 'body > main > ul > li > button', 'panel' => 'body > main > ul > li > div',
    'container' => array('add' => array('undefined'), 'remove' => array()),
    'states' => array($state('closed'), $state('open')),
)))));
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => $page($item($pair('panel-a', 'Delivery information'))),
    'capture-receipt.json' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => $url, 'path' => 'website/index.html')))),
    'interaction-states.json' => (string) json_encode($report),
)))->toArray();
$markup = implode('', array_map(static fn (array $entry): string => (string) ($entry['canonical_block_markup'] ?? $entry['block_markup'] ?? ''), $compiled['source_reports']['wordpress_site_plan']['pages'] ?? array()));
$assert(1 === substr_count($markup, '<!-- wp:details') && 1 === substr_count($markup, 'Text of Delivery information'), 'the captured section compiles to one core/details', $markup);
$assert(1 === preg_match('/<details class="wp-block-details blocks-engine-disclosure-summary-[a-f0-9]+">/', $markup), 'the compiled details takes no rule of the item', $markup);

$assert(0 === preg_match('/inline-geometry[a-z0-9-]*\{[^}]*display:\s*none/', (string) json_encode($compiled['source_reports']['wordpress_site_plan']['writes'] ?? array())), 'the compiled panel shows its text once open', $markup);

// The same section outside a list opens too. A part hidden beside other content is not the panel's closed state.
$result = (new HtmlTransformer())->transform('<!doctype html><html><head>' . $css . '</head><body><main><h1>Product</h1><div class="section">' . $pair('panel-a', 'Delivery information') . '</div></main></body></html>')->toArray();
$assert(1 === substr_count((string) $result['serialized_blocks'], '<!-- wp:details') && 0 === preg_match($hiddenWrapper, (string) json_encode($result)), 'a section outside a list shows its text once open', (string) $result['serialized_blocks']);
$beside = str_replace('<div class="copy">', '<div class="copy"><p>First</p><div class="extra" style="display:none"><p>Kept hidden</p></div>', $pair('panel-a', 'Delivery information'));
$result = (new HtmlTransformer())->transform($page($item($beside)))->toArray();
$assert(!str_contains((string) $result['serialized_blocks'], 'Kept hidden') || 1 === preg_match($hiddenWrapper, (string) json_encode($result)), 'a part hidden inside the panel stays hidden', (string) $result['serialized_blocks']);

if (0 < $failures) exit(1);
fwrite(STDOUT, "list item disclosure tests: passed\n");
