<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Every text element states its own family and size, so theme.json states the
// prevailing text and captured documents keep the unseen 10px body base. The
// base must render, and a root value edited in Global Styles must replace it.

$edited = array();
$hooks = array();
$inline = '';
function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][$hook][] = $callback; }
function wp_get_global_styles(array $path = array(), array $context = array()): mixed
{
    $key = implode('.', $path);
    return 'base' === ($context['origin'] ?? '') ? 'theme' : ($GLOBALS['edited'][$key] ?? 'theme');
}
function wp_get_typography_font_size_value(array $preset): string { return $preset['size']; }
function wp_register_style(mixed ...$arguments): void {}
function wp_enqueue_style(mixed ...$arguments): void {}
function wp_add_inline_style(string $handle, string $css): void { $GLOBALS['inline'] .= $css; }

$page = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><main><h1 class="title">' . $title . '</h1><p class="copy">Fresh bread is baked here every single morning. <a class="more" href="/x">Order a loaf</a></p><p class="copy">Loaves cool on the rack for an hour before the shop opens its doors to the street.</p><p>Since 1998</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'style.css' => 'body{margin:0;font-family:Arial,sans-serif;font-size:10px}.title{font-family:Verdana,sans-serif;font-size:56px}.copy{font-family:Georgia,serif;font-size:16px;line-height:1.5}.more{color:#7a2e1d}',
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
    'notes/index.html' => $page('Notes'),
)))->sourceReports['wordpress_site_plan'];
$writes = array_column($plan['writes'], null, 'target_path');
$settings = json_decode($writes['theme.json']['payload']['data'], true)['settings']['typography'];
$presets = '';
foreach ($settings['fontFamilies'] ?? array() as $preset) $presets .= '--wp--preset--font-family--' . $preset['slug'] . ':' . $preset['fontFamily'] . ';';
foreach ($settings['fontSizes'] ?? array() as $preset) $presets .= '--wp--preset--font-size--' . $preset['slug'] . ':' . $preset['size'] . ';';
$serif = array_column(array_filter($settings['fontFamilies'], static fn(array $preset): bool => str_starts_with($preset['fontFamily'], 'Georgia')), 'slug')[0];
$sheets = '';
foreach ($plan['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? 'both') && in_array('index.html', array_column($asset['scopes'], 'source_path'), true)) $sheets .= $asset['content'] . "\n";
}

// Run the theme's own hook, where it has one.
if (preg_match("/^add_action\\( 'enqueue_block_assets', static function \\(\\): void \\{\n(?:(?!^\\} \\);).*\n)*?.*blocks-engine-edited-root-text(?:.*\n)*?\\} \\);/m", $writes['functions.php']['payload']['data'], $match)) eval($match[0]);

$chrome = HeadlessChrome::find(true);
$render = static function (array $values) use (&$edited, &$hooks, &$inline, $presets, $sheets, $chrome): string {
    $edited = $values;
    $inline = '';
    foreach ($hooks['enqueue_block_assets'] ?? array() as $hook) $hook();
    // Core prints the root and link rules at these selectors.
    $values = preg_replace('/^var:preset\|([\w-]+)\|([\w-]+)$/', 'var(--wp--preset--$1--$2)', $values);
    $global = ':root :where(body){font-family:' . ($values['typography.fontFamily'] ?? 'Georgia,serif') . ';font-size:' . ($values['typography.fontSize'] ?? '16px') . ';line-height:1.5}'
        . ':root :where(a:where(:not(.wp-element-button))){color:' . ($values['elements.link.color.text'] ?? '#7a2e1d') . '}';
    $html = '<!doctype html><style>:root{' . $presets . '}</style><style>' . $sheets . '</style><style>' . $inline . '</style><style>' . $global . '</style><body><a href="/new">New</a><script>'
        . 'const s=getComputedStyle(document.body);document.body.dataset.root=[s.fontFamily,s.fontSize,getComputedStyle(document.querySelector("a")).color].join("|")</script>';
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('data:text/html,' . rawurlencode($html)) . ' 2>/dev/null');
    return preg_match('/data-root="([^"]*)"/', $output, $root) ? str_replace(', ', ',', $root[1]) : $output;
};
$expect = static function (string $case, string $expected, string $actual): void {
    if (!str_starts_with($actual, $expected)) throw new RuntimeException("$case: expected $expected, got $actual");
};
$expect('an edited root font replaces the captured base alone', 'monospace|10px|', $render(array('typography.fontFamily' => 'monospace')));
$expect('edited size and link colour are followed too', 'Arial,sans-serif|20px|rgb(186,218,85)', $render(array('typography.fontSize' => '20px', 'elements.link.color.text' => '#bada55')));
$expect('an edited preset is followed', 'Georgia,serif|10px|', $render(array('typography.fontFamily' => 'var:preset|font-family|' . $serif)));
$expect('captured documents render the source base until it is edited', 'Arial,sans-serif|10px|', $render(array()));

echo "Prevailing text live restyle contract passed.\n";
