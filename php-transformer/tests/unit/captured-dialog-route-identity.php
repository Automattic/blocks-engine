<?php
declare(strict_types=1);

/**
 * The same captured dialog gets the same ids on every route.
 *
 * Its ids were hashed from markup that included the capture's node numbers,
 * which count each document's own nodes. And where several buttons open one
 * source `<dialog>`, the capture gives each a panel with a copy of it, and the
 * last copy took the source id instead of the header's. Either way, a header
 * with a dialog button differed between routes.
 *
 * Routes whose header buttons open different dialogs still share the header,
 * and each route's dialogs answer the shared buttons.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void { if (!$condition) $failures[] = $message; };

$dialog = static function (int $first, string $text, string $attributes = ''): string {
    $node = static fn(int $offset): string => ' ' . BoxTree::NODE_ATTRIBUTE . '="n' . ($first + $offset) . '"';
    return '<dialog id="booking" aria-label="Booking"' . $attributes . $node(0) . '><button type="button" aria-label="Close"' . $node(1) . '>x</button><h2' . $node(2) . '>' . $text . '</h2></dialog>';
};
$opener = static function (string $key, int $first, string $text) use ($dialog): string {
    $rest = array('html' => $dialog($first, $text), 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => true);
    $opened = array('html' => $dialog($first, $text, ' open=""'), 'style' => null, 'class' => 'data-blocks-engine-capture-dialog');
    return '<div class="opener"><button type="button" class="' . $key . '" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="dialog" data-blocks-engine-capture-dialog-panel-state="' . htmlspecialchars((string) json_encode($opened)) . '">Open ' . $key . '</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="' . htmlspecialchars((string) json_encode(array('resting' => $rest, 'opened' => $rest))) . '">' . $dialog($first, $text) . '</div></div>';
};
$state = static fn(string $key, string $html): array => array('status' => 'captured',
    'trigger' => array('selector' => '.' . $key, 'tag' => 'button', 'id' => '', 'label' => 'Open ' . $key, 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => '#booking', 'tag' => 'dialog', 'id' => 'booking', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $html, 'htmlBytes' => strlen($html), 'htmlTruncated' => false));
/** @param array<string,array{first:int,text:string,main:string,keys:list<string>,bar?:string}> $routes */
$plan = static function (array $routes) use ($opener, $dialog, $state): array {
    $files = $receipt = $pages = array();
    foreach ($routes as $route => $options) {
        ['first' => $first, 'text' => $text, 'main' => $main, 'keys' => $keys] = $options;
        $path = 'website/' . ltrim($route, '/') . 'index.html';
        $files[] = array('path' => $path, 'content' => '<!doctype html><html><head><title>Example</title></head><body><header class="bar"><a href="/">Example</a><a href="/about/">About</a>' . $opener('top', $first, $text) . ($options['bar'] ?? '') . '</header><main><h1>Page ' . $route . '</h1>' . $main . '</main><footer><p>Example, Main Street 1</p></footer></body></html>');
        $receipt[] = array('url' => 'https://example.test' . $route, 'path' => $path);
        $pages[] = array('sourceUrl' => 'https://example.test' . $route, 'components' => captured_components(array_map(static fn(string $key): array => $state($key, $dialog($first, $text, ' open=""')), $keys)));
    }
    $files[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => $receipt)));
    $files[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => $pages)));
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
};
/** The dialogs (trigger id => dialog id) and buttons (id => controlled id) each route serves. @return array<string,array{dialogs:array<string,string>,buttons:array<string,string>}> */
$served = static function (array $plan): array {
    $parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $expand = static function (string $markup) use (&$expand, $parts): string {
        return preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn(array $match): string => $expand($parts[json_decode($match[1], true)['slug']] ?? ''), $markup) ?? '';
    };
    $result = array();
    foreach ($plan['pages'] as $page) {
        $template = 'website/index.html' === $page['source_path'] ? ($templates['front-page'] ?? $templates['page']) : $templates['page'];
        $markup = $page['canonical_block_markup'] . $expand($template);
        $dialogs = $buttons = array();
        preg_match_all('/"blocksEngineDialog":\{"tagName":"dialog","attributes":(\{.*?\})/', $markup, $found);
        foreach ($found[1] as $attributes) { $attributes = json_decode($attributes, true); $dialogs[$attributes['data-blocks-engine-triggers']] = $attributes['id']; }
        preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $markup, $found);
        foreach ($found[1] as $attributes) {
            $attributes = json_decode($attributes, true);
            $controls = $attributes['metadata']['blocksEngineRuntimeAttributes']['aria-controls'] ?? '';
            if ('' !== $controls) $buttons[$attributes['anchor']] = $controls;
        }
        $result[$page['source_path']] = array('dialogs' => $dialogs, 'buttons' => $buttons);
    }
    return $result;
};
/** @return list<bool> Whether each header part holds the button. */
$headers = static fn(array $plan): array => array_map(static fn(array $part): bool => str_contains($part['canonical_block_markup'], 'Open top'), array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'])));
$bound = static function (string $case, array $served, array $counts) use ($assert): void {
    foreach ($served as $path => ['dialogs' => $dialogs, 'buttons' => $buttons]) {
        ksort($dialogs); ksort($buttons);
        $assert($counts[$path] === count($dialogs) && $dialogs === $buttons, "$case: every button on $path opens its own dialog: " . json_encode(array($dialogs, $buttons)));
        $assert(count($dialogs) === count(array_unique($dialogs)), "$case: dialog ids on $path are unique: " . json_encode($dialogs));
    }
};

$home = array('first' => 40, 'text' => 'Book a visit', 'main' => '<p>Home</p>', 'keys' => array('top'));
$about = array('first' => 10, 'text' => 'Book a visit', 'main' => '<p>About</p>', 'keys' => array('top'));
$both = array('website/index.html' => 1, 'website/about/index.html' => 1);

// Only the node numbers differ.
$numbered = $plan(array('/' => $home, '/about/' => $about));
$assert(array(true) === $headers($numbered), 'node numbers do not split the header: ' . json_encode($headers($numbered)));
$bound('numbers', $served($numbered), $both);

// Each route compiled alone names the button alike, so a dialog that a frame
// or page carries still answers the button in a shared header.
$alone = static fn(array $route): string => (string) array_key_first($served($plan(array('/' => $route)))['website/index.html']['dialogs']);
$assert('' !== $alone($home) && $alone($home) === $alone($about), 'node numbers leave the trigger id alone: ' . $alone($home) . ' and ' . $alone($about));

// The home page has a second button for the dialog.
$copied = $plan(array('/' => array('main' => $opener('more', 40, 'Book a visit'), 'keys' => array('top', 'more')) + $home, '/about/' => $about));
$assert(array(true) === $headers($copied), 'one header part holds the button on both routes: ' . json_encode($headers($copied)));
$bound('second button', $served($copied), array('website/index.html' => 2) + $both);

// Dialogs that say different things stay two dialogs.
$texts = static fn(array $plan): array => array_map(static fn(string $text): int => substr_count(implode('', array_column(array_merge($plan['pages'], $plan['templates'], $plan['template_parts']), 'canonical_block_markup')), '>' . $text . '</h2>'), array('Ask a question', 'Book a visit'));
$other = array('text' => 'Ask a question') + $home;
$different = $plan(array('/' => $other, '/about/' => $about));
$assert(array(1, 1) === $texts($different), 'each route keeps its own dialog: ' . json_encode($texts($different)));
$assert(array(true) === $headers($different), 'routes whose buttons are alike share the header: ' . json_encode($headers($different)));
$bound('different dialogs', $served($different), $both);
$second = static fn(string $text): array => array('bar' => $opener('second', 60, $text), 'keys' => array('top', 'second'));
$bound('two buttons with different dialogs', $served($plan(array('/' => $second('Hours') + $other, '/about/' => $second('Prices') + $about))), array('website/index.html' => 2, 'website/about/index.html' => 2));
$assert($alone($other) !== $alone($about), 'a dialog with other content has its own trigger id');

// A header that really differs stays a part of its own, or in its page.
$bar = $plan(array('/' => $home, '/about/' => array('bar' => '<p>Call us on weekdays</p>') + $about));
$shared = array_filter($bar['template_parts'], static fn(array $part): bool => 2 === count($part['provenance']['sources'] ?? array()) && str_contains($part['canonical_block_markup'], 'Call us on weekdays'));
$assert(array() === $shared, 'header text of one route is not served on the other');

// An element that stays in the page keeps the id.
$held = $served($plan(array('/' => array('main' => '<section id="booking"><p>Bookings</p></section>') + $home, '/about/' => $about)));
$assert(!in_array('booking', $held['website/index.html']['dialogs'], true), 'an id the page still holds is not taken: ' . json_encode($held));

if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "captured-dialog-route-identity: ok\n";
