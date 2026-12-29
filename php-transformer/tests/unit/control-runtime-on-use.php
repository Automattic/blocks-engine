<?php
declare(strict_types=1);

/**
 * The scripts that replay captured control state and choice groups load on the
 * pages that render such a control, not on every page of the site.
 *
 * Runs the theme's emitted functions.php once per page.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$hooks = $registered = $enqueued = array();
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][$priority][] = array($callback, $arguments); }
function add_action(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { add_filter($hook, $callback, $priority, $arguments); }
function remove_action(): bool { return false; }
function remove_filter(): bool { return false; }
function wp_register_script(string $handle): void { $GLOBALS['registered'][$handle] = ''; }
function wp_add_inline_script(string $handle, string $script): void { $GLOBALS['registered'][$handle] .= $script; }
function wp_enqueue_script(string $handle): void { $GLOBALS['enqueued'][$handle] = true; }
function esc_attr($text): string { return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function apply_filters(string $hook, $value) { return $value; }
function esc_html($text): string { return esc_attr($text); }
function wp_strip_all_tags($text): string { return strip_tags($text); }
function wp_json_encode($data, int $flags = 0): string|false { return json_encode($data, $flags); }
function is_singular(): bool { return false; }
function wp_enqueue_style(): void {}
function get_theme_file_uri(): string { return ''; }
function wp_register_style(): void {}
function wp_add_inline_style(): void {}
function wp_kses_post($text): string { return $text; }

$state = static fn (array $state): string => ' data-blocks-engine-capture-native-control-state="' . esc_attr(json_encode(array('version' => 1) + $state)) . '"';
$option = static fn (bool $selected, bool $default): array => array('selected' => $selected, 'defaultSelected' => $default);
$select = '<select name="plan"' . $state(array('kind' => 'select', 'options' => array($option(false, true), $option(true, false)))) . '><option selected>Basic</option><option>Plus</option></select>';
$textarea = '<textarea name="notes"' . $state(array('kind' => 'textarea', 'value' => 'Typed', 'defaultValue' => 'Draft')) . '>Draft</textarea>';
$sizes = static function (?int $selected): string {
    $buttons = '';
    foreach (array('Small', 'Large') as $index => $label) $buttons .= '<button type="button" aria-pressed="' . ($index === $selected ? 'true' : 'false') . '" data-blocks-engine-capture-choice-index="' . $index . '">' . $label . '</button>';
    return '<div' . (null === $selected ? ' data-blocks-engine-capture-choice-group="0"' : '') . ' role="group" aria-label="Size">' . $buttons . '</div>';
};
$choiceRuntime = '<script data-blocks-engine-capture-choice-runtime="true">' . str_replace('var configs=[];', 'var configs=' . str_replace('<', '\u003c', json_encode(array(array('transitions' => array('0' => $sizes(0), '1' => $sizes(1)))), JSON_UNESCAPED_SLASHES)) . ';', trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-choice-runtime.js'))) . '</script>';

$cases = array(
    'index.html' => array('', '<p>Nothing to choose here.</p>', false, false),
    'plan.html' => array('', $select, true, false),
    'notes.html' => array('', $textarea, true, false),
    'order.html' => array($choiceRuntime, $sizes(null), false, true),
);
$files = array();
foreach ($cases as $path => [$head, $body]) $files[$path] = "<!doctype html><html><head><title>{$path}</title>{$head}</head><body><main><h1>{$path}</h1>{$body}</main></body></html>";
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
eval('?>' . array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data']);

$render = static function (array $blocks) use (&$render): string {
    $html = '';
    foreach ($blocks as $block) {
        $inner = $block['innerBlocks'] ?? array();
        $content = '';
        foreach ($block['innerContent'] ?? array() as $chunk) $content .= is_string($chunk) ? $chunk : $render(array(array_shift($inner)));
        $filters = $GLOBALS['hooks']['render_block_' . ($block['blockName'] ?? '')] ?? array();
        ksort($filters);
        foreach ($filters as $callbacks) foreach ($callbacks as [$callback, $arguments]) $content = $callback(...array_slice(array($content, $block), 0, $arguments));
        $html .= $content;
    }
    return $html;
};
$failures = array();
foreach (array_column($plan['pages'], null, 'source_path') as $path => $page) {
    $registered = $enqueued = array();
    $html = $render((new Runtime())->parseBlocks($page['canonical_block_markup']));
    foreach ($hooks['wp_enqueue_scripts'] as $callbacks) foreach ($callbacks as [$callback]) $callback();
    $scripts = implode("\n", array_intersect_key($registered, $enqueued));
    [, , $state, $choice] = $cases[$path];
    foreach (array(
        'control state' => array($state, 'data-blocks-engine-control-state=', "kind==='select'"),
        'choice group' => array($choice, 'data-blocks-engine-choice-group=', 'data-blocks-engine-choice-config'),
    ) as $name => [$expected, $attribute, $behavior]) {
        if ($expected !== str_contains($html, $attribute)) $failures[] = "{$path}: {$name} control " . ($expected ? 'missing from' : 'found in') . ' the rendered page';
        if ($expected && !str_contains($scripts, $behavior)) $failures[] = "{$path}: the {$name} script does not load";
    }
    if (!$state && !$choice && '' !== $scripts) $failures[] = "{$path}: " . strlen($scripts) . ' bytes of control scripts load without a control';
    if (!$choice && str_contains($scripts, 'data-blocks-engine-choice-config')) $failures[] = "{$path}: the choice group script loads without a choice group";
}
if ($failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo 'OK: control-runtime-on-use passed (' . count($cases) . " pages)\n";
