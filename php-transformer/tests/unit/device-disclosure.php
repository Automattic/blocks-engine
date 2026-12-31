<?php
declare(strict_types=1);

// A phone folds a list away behind a button; a desktop shows it in the open.
// The capture stores the list once: the phone's own wrappers have no box on a
// desktop, and the button is the phone's alone.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$assert = static function (bool $condition, string $message, string $detail): void {
    if (!$condition) throw new RuntimeException($message . "\n" . $detail);
};
$gate = '<style ' . CaptureEvidence::DEVICE_VISIBILITY . '>html[' . CaptureEvidence::SELECTED_DOCUMENT . '="phone"] [' . CaptureEvidence::DEVICE_HIDE . '~="phone"]{display:none!important}</style>';
$shell = static fn (string $class, string $style, string $attributes, string $content): string => '<div style="display:contents" ' . $attributes . ' ' . CaptureEvidence::DEVICE_CLASS . "='" . json_encode(array('desktop' => '', 'phone' => $class)) . "' " . CaptureEvidence::DEVICE_INLINE . "='" . json_encode(array('phone' => $style)) . "'>" . $content . '</div>';
$list = '<ul class="extras"><li>Bread by post</li></ul>';
$button = static fn (string $only): string => '<p class="more" ' . $only . '><button type="button" class="toggle" aria-label="expand" aria-expanded="false" aria-controls="extras">More</button></p>';
$compile = static function (string $content) use ($gate): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Plans</title>' . $gate . '<style>.extras{color:#333}.toggle{color:#111}</style></head><body><main><h1>Plans</h1><div class="plan">' . $content . '</div></main></body></html>')));
    $view = $plan->toWordPressSitePlanView()['wordpress_site_plan'];
    $files = '';
    foreach ($view['writes'] as $write) $files .= "\n" . (string) ($write['payload']['data'] ?? $write['canonical_payload'] ?? '');
    return array(implode('', array_column($view['pages'], 'canonical_block_markup')), $files, (string) (new BlockValidityValidator())->validateBlocks($plan->toArray()['blocks'])['status']);
};

$only = CaptureEvidence::DEVICE_ONLY . '="phone"';
[$markup, $files, $validity] = $compile($shell('fold', '', '', $shell('panel', 'height:0;overflow:hidden', 'id="extras"', $list) . $button($only)));
$assert('pass' === $validity && 1 === substr_count($markup, 'Bread by post'), 'The list is stored once in valid blocks.', $markup);
$assert(1 === preg_match('/<!-- wp:details (\{.*?\}) -->/', $markup, $match), 'The section is a core/details.', $markup);
$attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$assert(true === ($attrs['showContent'] ?? false) && 'phone' === ($attrs['metadata']['blocksEngineDeviceDisclosure'] ?? ''), 'It is stored open, as the default document shows it, and closes on the phone.', $match[1]);
$class = 'blocks-engine-device-disclosure-phone';
$assert(in_array($class, explode(' ', $attrs['className']), true), 'It names the device that has the toggle.', $match[1]);
$assert(1 === preg_match('/html:not\(\[' . CaptureEvidence::SELECTED_DOCUMENT . '\]\) \.' . $class . '\.wp-block-details[^{,>]+>summary/', $files) && !str_contains($files, 'html[' . CaptureEvidence::SELECTED_DOCUMENT . '="phone"] .' . $class), 'Only the other devices lose the toggle.', implode("\n", preg_grep("~device-disclosure~", preg_split("~(?<=\})~", $files))));

// The script behind the element opens or closes it for the selected device.
$filters = array();
function add_filter(string $hook, callable $callback): void { $GLOBALS['filters'][$hook] = $callback; }
function wp_get_inline_script_tag(string $script): string { return '<script>' . $script . "</script>\n"; }
eval(Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeviceDisclosureRuntime::source());
$assert(str_contains($files, "add_filter( 'render_block_core/details'"), 'The theme ships the runtime.', '');
$rendered = $GLOBALS['filters']['render_block_core/details']('<details open></details>', array('attrs' => $attrs));
$assert(str_contains($rendered, "||'desktop')!=='phone'"), 'The phone closes the section.', $rendered);
$assert('<details></details>' === $GLOBALS['filters']['render_block_core/details']('<details></details>', array('attrs' => array())), 'Another details block stays as saved.', '');

// A section that is the phone's as a whole stays an ordinary disclosure.
[$markup] = $compile('<div class="fold" ' . $only . '><div id="extras" class="panel" style="height:0;overflow:hidden">' . $list . '</div>' . $button('') . '</div>');
$assert(str_contains($markup, '<!-- wp:details') && !str_contains($markup, 'device-disclosure') && !str_contains($markup, '"showContent":true'), 'A section only the phone has is closed as saved.', $markup);
echo "Device disclosure: stored once, folded on the device that has the toggle.\n";
