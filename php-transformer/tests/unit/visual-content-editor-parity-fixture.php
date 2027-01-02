<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => stream_get_contents(STDIN)),
))->toArray()['source_reports']['wordpress_site_plan'];
$resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'http://editor.test/theme'));
$files = array_column($resolved['writes'], 'payload', 'target_path');
$css = array('editor' => '', 'published' => '');
foreach (ThemeBootstrap::documentStylesheets($resolved, 'index.html') as $sheet) {
    $text = $files[$sheet['target_path']]['data'] . "\n";
    if ('' !== $sheet['media'] && 'all' !== $sheet['media']) {
        $text = '@media ' . $sheet['media'] . '{' . $text . '}';
    }
    if ('editor' !== $sheet['stylesheet_target']) $css['published'] .= $text;
    if ('frontend' !== $sheet['stylesheet_target']) $css['editor'] .= $text;
}
// Evaluate the generated settings registration, without running unrelated
// WordPress theme hooks. The style sent to BlockCanvas is the generated one.
$hooks = array();
function add_filter(string $name, callable|string $callback, int $priority = 10): void
{
    $GLOBALS['hooks'][$name][$priority][] = $callback;
}
function add_action(string $name, callable|string $callback, int $priority = 10): void {}
function remove_action(string $name, callable|string $callback, int $priority = 10): bool { return false; }
eval(substr($files['functions.php']['data'], strlen('<?php')));
foreach ($hooks['block_editor_settings_all'][20] ?? array() as $callback) {
    $settings = $callback(array(), null);
    $css['editor'] .= implode("\n", array_column($settings['styles'] ?? array(), 'css'));
}

$markup = $resolved['pages'][0]['resolved_block_markup'];
// The generated render hook replaces the kept Group's tag with its button.
$published = preg_replace('~<div class="wp-block-group (blocks-engine-kept-button[^"]*)">(<!-- wp:image .*?<!-- /wp:image -->)</div>~s', '<button class="$1" type="button">$2</button>', $markup);
echo json_encode(array('markup' => $markup, 'published' => $published, 'css' => $css), JSON_THROW_ON_ERROR);
