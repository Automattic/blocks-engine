<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$image = static fn(string $path): array => array('path' => $path, 'kind' => 'image', 'mime_type' => 'image/png', 'content_base64' => base64_encode("\x89PNG\r\n\x1a\n" . $path));
$bootstrap = static function (string $main, array $files = array()) use ($assert): array {
    $html = '<!doctype html><html lang="en"><head><title>Shop</title></head><body><header><p>Example Shop</p></header><main>' . $main . '</main><footer><p>Example Shop</p></footer></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array_merge(array(array('path' => 'index.html', 'content' => $html)), $files)))->toArray();
    $assert('failed' !== ($result['status'] ?? 'failed'), 'The page compiles.');
    $plan = $result['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $writes = array_column($plan['writes'], null, 'target_path');
    return array($plan, (string) ($writes['functions.php']['payload']['data'] ?? ''));
};

// Shared chrome without images, page content with theme images: a consumer
// that publishes a theme template from the page's canonical markup (a store's
// product archive) keeps the page's asset tokens, so the bootstrap must carry
// the runtime resolver for them.
$cards = '';
foreach (array('Mug', 'Bowl') as $index => $name) {
    $cards .= '<li><h2>' . $name . '</h2><span class="price">' . (8 + $index) . '.50</span><img src="media/' . strtolower($name) . '.png" alt="' . $name . '" width="400" height="400"></li>';
}
[$plan, $functions] = $bootstrap('<link rel="stylesheet" href="site.css"><h1 class="hero">Shop</h1><ul>' . $cards . '</ul>', array($image('media/mug.png'), $image('media/bowl.png'), $image('media/hero.png'), array('path' => 'site.css', 'kind' => 'css', 'mime_type' => 'text/css', 'content' => '.hero{background:url(media/hero.png)}')));
$targets = array_column($plan['reference_tokens'], 'target_path', 'source_path');
$tokens = array_column($plan['reference_tokens'], 'token', 'source_path');
$assert(isset($tokens['media/mug.png']) && str_contains(implode('', array_column($plan['pages'], 'canonical_block_markup')), WordPressSitePlan::TOKEN_PREFIX . $tokens['media/mug.png'] . '}}'), 'The page keeps the photo as an asset token.');
$assert(str_contains($functions, '$blocks_engine_template_asset_tokens'), 'Page asset tokens publish the template-asset resolver.');
$assert(str_contains($functions, var_export(WordPressSitePlan::TOKEN_PREFIX . $tokens['media/mug.png'] . '}}', true) . ' => ' . var_export($targets['media/mug.png'], true)), 'The resolver maps the page photo token to its theme file.');
// Stylesheet-only references resolve when the stylesheet is written; mapping
// them would ship every plan asset in functions.php.
$assert(isset($tokens['media/hero.png']) && !str_contains($functions, $tokens['media/hero.png']), 'The resolver maps only tokens the documents reference.');

// A plan whose documents carry no asset token keeps a resolver-free bootstrap.
[, $functions] = $bootstrap('<h1>About</h1><p>Plain text.</p>');
$assert(!str_contains($functions, '$blocks_engine_template_asset_tokens'), 'A plan without asset tokens emits no template-asset resolver.');

// The generated resolver looks up only the assets its content uses.
$lookups = array();
function add_action(...$args): void {}
function add_filter(...$args): void {}
function remove_action(...$args): void {}
function wp_get_attachment_url(int $id): string|false { $GLOBALS['lookups'][] = $id; return 13 === $id ? false : 'https://example.test/uploads/' . $id . '.png'; }
function get_theme_file_uri(string $path): string { $GLOBALS['lookups'][] = $path; return 'https://example.test/theme/' . $path; }
$paths = array('mug' => 'assets/mug.png', 'bowl' => 'assets/bowl.png', 'gone' => 'assets/gone.png', 'sale' => 'assets/50% off+new.png');
$token = static fn(string $name): string => WordPressSitePlan::TOKEN_PREFIX . $name . '}}';
$all = implode(' ', array_map($token, array_keys($paths)));
$functions = ThemeBootstrap::functionsPhp(array(), tokens: array_map(static fn(string $name, string $path): array => array('token' => $name, 'target_path' => $path), array_keys($paths), $paths), templates: array(array('slug' => 'index', 'canonical_block_markup' => $all)));
$idLine = '$blocks_engine_template_attachment_ids = array();';
$assert(1 === substr_count($functions, $idLine), 'The bootstrap keeps the attachment ID line the importer rewrites.');
$ids = array($token('mug') => 11, $token('bowl') => 12, $token('gone') => 13);
eval(substr(str_replace($idLine, '$blocks_engine_template_attachment_ids = ' . var_export($ids, true) . ';', $functions), 5));
$full = array($token('mug') => 'https://example.test/uploads/11.png', $token('bowl') => 'https://example.test/uploads/12.png', $token('gone') => '', $token('sale') => 'https://example.test/theme/assets/50%25%20off%2Bnew.png');
foreach (array(
    'one attachment, used twice' => array('<img src="' . $token('mug') . '"><img src="' . $token('mug') . '">', array(11)),
    'no asset' => array('<p>Plain text.</p>', array()),
    'an unknown asset' => array('<img src="' . $token('other') . '">', array()),
    'a missing attachment' => array('<img src="' . $token('gone') . '">', array(13)),
    'a theme file' => array('<img src="' . $token('sale') . '">', array($paths['sale'])),
    'every asset' => array($all, array(11, 12, 13, $paths['sale'])),
) as $case => [$content, $expected]) {
    $lookups = array();
    $assert(strtr($content, $full) === $blocks_engine_resolve_template_assets($content), 'The resolved content equals the full replacement: ' . $case . '.');
    $assert($expected === $lookups, 'Only the assets in the content are looked up: ' . $case . '.');
}

echo "page template asset resolver: ok\n";
