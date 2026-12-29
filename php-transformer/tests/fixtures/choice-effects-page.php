<?php
declare(strict_types=1);

/**
 * Compiles a form whose two choices reveal a field and relabel its button, and
 * renders the page with WordPress and the compiled theme's own functions.php.
 * Usage: WORDPRESS_ROOT=<core> php choice-effects-page.php <button attributes> [<new resting label>]
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedChoiceGroupScript;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$modes = static function (int $selected, string $marker = ''): string {
    $buttons = '';
    foreach (array('Visit', 'Deliver') as $index => $label) $buttons .= '<button type="button" class="mode' . ($index === $selected ? ' on' : '') . '" data-blocks-engine-capture-choice-index="' . $index . '">' . $label . '</button>';
    return '<div class="modes"' . $marker . '>' . $buttons . '</div>';
};
$effect = static fn(array $values): string => " data-blocks-engine-capture-choice-effect='" . json_encode(array('group' => 0) + $values) . "'";
$control = static fn(string $type): string => " data-blocks-engine-capture-native-control-state='" . json_encode(array('version' => 1, 'kind' => 'input', 'type' => $type, 'value' => '', 'defaultValue' => '', 'checked' => false, 'defaultChecked' => false, 'indeterminate' => false)) . "'";
$configs = json_encode(array(array('transitions' => array('0' => $modes(0), '1' => $modes(1)))), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
$html = '<html><head><style>.on{color:red}.booking label{display:block}[hidden]{display:none!important}.send{padding:8px;background:#123;color:#fff}</style>'
    . '<script data-blocks-engine-capture-choice-runtime="true">' . str_replace('var configs=[];', 'var configs=' . $configs . ';', trim((string) file_get_contents(__DIR__ . '/capture-choice-runtime.js'))) . '</script></head>'
    . '<body><main><h1>Book</h1><form class="booking">' . $modes(0, ' data-blocks-engine-capture-choice-group="0"')
    . '<label class="address" hidden' . $effect(array('hidden' => array(true, false))) . '>Address<input name="address"' . $control('text') . '></label>'
    . '<label>Phone<input type="tel" name="phone"' . $control('tel') . '></label>'
    . '<p class="hint" hidden' . $effect(array('hidden' => array(true, false))) . '>We deliver on weekdays.</p>'
    . '<button type="submit" class="send"' . ($argv[1] ?? '') . $effect(array('text' => array('Book', 'Send it'))) . '>Book</button>'
    . '</form></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('site' => array('name' => 'Booking', 'slug' => 'booking'), 'entrypoint' => 'website/index.html', 'files' => array(array('path' => 'website/index.html', 'content' => $html))))->toArray();
$writes = array_column($result['source_reports']['wordpress_site_plan']['writes'], null, 'target_path');

define('ABSPATH', rtrim((string) getenv('WORDPRESS_ROOT'), '/') . '/');
define('WPINC', 'wp-includes');
error_reporting(E_ALL & ~E_DEPRECATED);
foreach (array('compat-utf8', 'compat', 'utf8', 'load', 'plugin', 'functions', 'formatting', 'kses', 'html-api/class-wp-html-attribute-token', 'html-api/class-wp-html-span', 'html-api/class-wp-html-text-replacement', 'html-api/class-wp-html-decoder', 'html-api/class-wp-html-tag-processor') as $file) require_once ABSPATH . WPINC . '/' . $file . '.php';
add_filter('pre_option_blog_charset', static fn(): string => 'UTF-8');
function wp_enqueue_script(): void {}
$functions = tempnam(sys_get_temp_dir(), 'choice-effects');
file_put_contents($functions, $writes['functions.php']['payload']['data']);
require $functions;
unlink($functions);

$render = static function (array $block) use (&$render): string {
    $content = '';
    $child = 0;
    foreach ($block['innerContent'] as $chunk) $content .= $chunk ?? $render($block['innerBlocks'][$child++]);
    return (string) apply_filters('render_block', apply_filters('render_block_' . $block['blockName'], $content, $block), $block);
};
$markup = $result['serialized_blocks'];
// An editor renames the resting label.
if (isset($argv[2])) $markup = str_replace('>Book</button>', '>' . $argv[2] . '</button>', $markup);
$blocks = array_filter((new Runtime())->parseBlocks($markup), static fn(array $block): bool => null !== $block['blockName']);
echo '<style>' . implode('', array_map(static fn(array $write): string => str_ends_with($write['target_path'], '.css') ? (string) ($write['payload']['data'] ?? '') : '', $writes)) . '</style>' . implode('', array_map($render, $blocks));
echo '<script>' . CapturedChoiceGroupScript::viewScript() . '</script>';
