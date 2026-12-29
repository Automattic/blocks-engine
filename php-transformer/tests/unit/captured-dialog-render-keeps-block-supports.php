<?php
declare(strict_types=1);

// A captured dialog's Group publishes as the dialog element. The editor's
// colour, typography and spacing controls arrive as Core's block-support
// classes and inline style on the Group's own opening tag, so the render
// filter must carry them to the element it publishes: it dropped that tag, and
// no setting made on the Group ever reached the front end.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CapturedDialogRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void { $GLOBALS['filters'][$hook] = $callback; }
function add_action(string $hook, callable $callback): void {}
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function __(string $text): string { return $text; }
function safecss_filter_attr(string $value): string { return $value; }

$assert = static function (string $expected, string $actual, string $message): void {
    if ($expected !== $actual) throw new RuntimeException("{$message}\nexpected: {$expected}\nactual:   {$actual}");
};
eval(RenderMetadataPolicy::source() . CapturedDialogRuntime::bootstrap());
$render = static fn (string $content, array $shell, array $attrs = array()): string => $GLOBALS['filters']['render_block_core/group']($content, array('attrs' => $attrs + array('metadata' => array('blocksEngineDialog' => $shell))));

$layout = 'wp-block-group is-layout-flow wp-block-group-is-layout-flow';
$own = 'has-accent-color has-text-color wp-elements-1a2b';
$style = 'color:#0b1c10;padding-top:23px;font-size:37px';
$modal = array('tagName' => 'dialog', 'attributes' => array('id' => 'booking', 'data-blocks-engine-triggers' => 'open-booking'));
$bindings = 'id="booking" data-blocks-engine-triggers="open-booking"';

// Core's own Group and default layout classes were never on the published
// dialog: an untouched import renders exactly as before.
$assert("<dialog {$bindings}><p>Hi</p></dialog>", $render("<div id=\"booking\" class=\"{$layout}\"><p>Hi</p></div>", $modal), 'an unedited modal is unchanged');
$assert("<dialog {$bindings} class=\"{$own}\" style=\"{$style}\"><p>Hi</p></dialog>", $render("<div id=\"booking\" class=\"{$layout} {$own}\" style=\"{$style}\"><p>Hi</p></div>", $modal), 'settings made on a modal Group reach the dialog');

// The captured class and style stay; the Group's setting follows, so it wins.
$styled = $modal;
$styled['attributes'] = array('class' => 'panel wide', 'style' => 'color:red;') + $modal['attributes'];
$assert("<dialog class=\"panel wide {$own}\" style=\"color:red;{$style}\" {$bindings}><p>Hi</p></dialog>", $render("<div class=\"wp-block-group panel wide {$own}\" style=\"{$style}\"><p>Hi</p></div>", $styled), 'a Group setting is merged after the captured style');
$assert("<dialog {$bindings} style=\"background-image:url(&quot;a.png&quot;)\"><p>Hi</p></dialog>", $render('<div class="wp-block-group" style="background-image:url(&quot;a.png&quot;)"><p>Hi</p></div>', $modal), 'a rendered value is escaped once');

// A layout the owner chose needs Core's layout classes.
$assert("<dialog {$bindings} class=\"is-layout-flex wp-container-7\"><p>Hi</p></dialog>", $render('<div class="wp-block-group is-layout-flex wp-container-7"><p>Hi</p></div>', $modal, array('layout' => array('type' => 'flex'))), 'a layout set on the Group reaches the dialog');

// A shell around an adopted panel renders no element: its settings go to the
// panel, whose own later declarations win as they would inside a wrapper.
$adopt = array('adopt' => true, 'attributes' => array('id' => 'menu-panel', 'data-blocks-engine-presentation' => 'dropdown'));
$assert('<nav class="wp-block-navigation menu" id="menu-panel" data-blocks-engine-presentation="dropdown">Links</nav>', $render("<div class=\"{$layout}\"><nav class=\"wp-block-navigation menu\">Links</nav></div>", $adopt), 'an unedited adopted panel is unchanged');
$assert("<nav class=\"wp-block-navigation menu {$own}\" style=\"{$style};color:blue\" id=\"menu-panel\" data-blocks-engine-presentation=\"dropdown\">Links</nav>", $render("<div class=\"{$layout} {$own}\" style=\"{$style}\"><nav class=\"wp-block-navigation menu\" style=\"color:blue\">Links</nav></div>", $adopt), 'settings made on a shell reach the panel it adopts');

// A panel that is itself the Group already keeps its own tag.
$assert("<div class=\"wp-block-group menu {$own}\" style=\"{$style}\" id=\"menu-panel\" data-blocks-engine-presentation=\"dropdown\">Links</div>", $render("<div class=\"wp-block-group menu {$own}\" style=\"{$style}\">Links</div>", $adopt + array('self' => true)), 'a self-adopting Group keeps its settings once');

echo "Captured dialog render keeps block supports passed\n";
