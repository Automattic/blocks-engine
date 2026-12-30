<?php
declare(strict_types=1);

// A scroll-state Group renders with the attributes Core gave it. The editor's
// colour, typography and spacing controls arrive as Core's block-support
// classes and inline style on the Group's opening tag, so the scroll-state
// render filter must keep them: rebuilding the tag from the className
// attribute alone dropped them, and a header's own colour or padding set in
// the editor never reached the front end.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ScrollStateRuntime;

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(string $hook, callable $callback): void {}
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$blocks_engine_group_tag = static fn ($tag): bool => in_array($tag, array('div', 'header', 'footer', 'main', 'section', 'article', 'aside', 'nav'), true);
eval(ScrollStateRuntime::bootstrap());
$filter = $GLOBALS['filters']['render_block_core/group'][0];

$config = '{"thresholdPx":50,"addClasses":[],"removeClasses":[],"styleTargets":[]}';
$block = array('attrs' => array(
    'className' => 'ember-navigation sticky',
    'tagName' => 'header',
    'textColor' => 'contrast',
    'metadata' => array('blocksEngineScrollState' => array('tagName' => 'header', 'config' => $config)),
));
$core = '<header id="top" class="wp-block-group ember-navigation sticky has-text-color has-contrast-color is-layout-flex wp-container-core-group-is-layout-1" style="color:#0b1c10;padding-top:23px;font-size:37px"><p>Brand</p></header>';
$rendered = $filter($core, $block);

$assert(1 === preg_match('~^<header\s[^>]*>~', $rendered, $opening), 'the scroll-state Group keeps its header element: ' . $rendered);
$assert(str_contains($opening[0], 'style="color:#0b1c10;padding-top:23px;font-size:37px"'), 'the block-support inline style set in the editor reaches the front end: ' . $opening[0]);
$assert(str_contains($opening[0], 'class="wp-block-group ember-navigation sticky has-text-color has-contrast-color is-layout-flex wp-container-core-group-is-layout-1"'), 'Core block, colour-preset and layout classes stay on the Group: ' . $opening[0]);
$assert(str_contains($opening[0], 'id="top"'), 'the anchor stays on the Group');
$assert(1 === substr_count($rendered, 'data-blocks-engine-scroll-state="true"') && str_contains($opening[0], 'data-blocks-engine-scroll-state-config="' . esc_attr($config) . '"'), 'the scroll-state hooks are added once');
$assert(str_ends_with($rendered, '<p>Brand</p></header>'), 'the Group content is unchanged');

// Hooks already on the rendered tag are replaced, not duplicated.
$again = $filter($rendered, $block);
$assert(1 === substr_count($again, 'data-blocks-engine-scroll-state="true"') && 1 === substr_count($again, 'data-blocks-engine-scroll-state-config='), 'a second pass keeps one set of scroll-state hooks: ' . $again);

// The shell's tag still decides the element when Core rendered a div.
$div = $filter('<div class="wp-block-group hdr has-background" style="background-color:#111"><p>Brand</p></div>', $block);
$assert(str_starts_with($div, '<header class="wp-block-group hdr has-background" style="background-color:#111" data-blocks-engine-scroll-state="true"') && str_ends_with($div, '</header>'), 'the captured shell tag replaces the rendered tag with its attributes kept: ' . $div);

echo "Scroll-state render keeps block supports passed\n";
