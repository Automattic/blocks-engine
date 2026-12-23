<?php
declare(strict_types=1);

/**
 * What the capture measured or numbered per document does not split a design.
 *
 * Every post's hero holds the title and the same menu. The menu's captured
 * dialog gets a generated id from its own document and an overlay as tall as
 * that page. Comparing those bytes cut the shared design off before the hero,
 * so a post written later got a template that was only its content slot.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;

$assert = static function (bool $condition, string $message): void {
    if ($condition) return;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};
$helper = trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js'));
$json = static fn(array $value): string => htmlspecialchars((string) json_encode($value, JSON_THROW_ON_ERROR), ENT_QUOTES);
$key = 'capture-dialog-0';
$menu = static function (string $height) use ($json, $key): array {
    $drawer = '<div role="navigation" class="drawer"><div class="drawer-top"><span class="close" data-blocks-engine-capture-dialog-close="' . $key . '" role="button" tabindex="0">Close</span></div><ul class="drawer-list"><li><a href="/">Home</a></li><li><a href="/news/alpha/">Alpha</a></li></ul></div>';
    $class = 'data-blocks-engine-capture-dialog';
    $toggle = '<button type="button" class="burger" aria-label="Open menu" aria-haspopup="menu" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $drawer, 'style' => 'display: block; height: ' . $height . ';', 'class' => $class)) . '">Menu</button>';
    $panel = '<div class="' . $class . '" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="' . $json(array('resting' => array('html' => $drawer, 'style' => null, 'class' => $class, 'hidden' => true), 'opened' => array('class' => $class, 'style' => 'display: block; height: ' . $height . ';'))) . '">' . $drawer . '</div>';
    return array($toggle, $drawer, '<div class="bar">' . $toggle . $panel . '</div>');
};
$header = '<header class="site-header"><p class="brand">Example news</p><nav><a href="/">Home</a> <a href="/news/alpha/">News</a></nav></header>';
$footer = '<footer class="site-footer"><p>Example news, all rights reserved.</p></footer>';
// Slug => the class of the media block between the hero and the body.
$posts = array('alpha' => 'media', 'gamma' => 'media', 'delta' => 'media', 'epsilon' => 'media empty', 'eta' => 'media empty');
$files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Home</title></head><body>' . $header . '<main><h1>Home</h1><p>Welcome.</p></main>' . $footer . '</body></html>'));
$receipts = $states = array();
$day = 10;
foreach ($posts as $slug => $media) {
    $title = ucfirst($slug) . ' story';
    $date = '2024-01-' . ++$day;
    [$toggle, $drawer, $bar] = $menu((6000 + 137 * $day) . '.94px');
    $files[] = array('path' => "news/$slug/index.html", 'content' => '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script><script data-blocks-engine-capture-disclosure-runtime="true">' . $helper . '</script></head><body>' . $header . '<div class="page"><div class="hero">' . $bar . '<p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p><h1 class="post-title">' . $title . '</h1></div><div class="' . $media . '"><p>Shared media caption.</p></div><div class="post-body"><p>' . $title . ' opening paragraph.</p><p>' . $title . ' closing paragraph.</p></div></div>' . $footer . '</body></html>');
    $url = "https://example.test/news/$slug/";
    $receipts[] = array('url' => $url, 'path' => "news/$slug/index.html");
    $evidence = array('status' => 'captured', 'trigger' => array('selector' => '.burger', 'tag' => 'button', 'ariaHaspopup' => 'menu', 'label' => 'Open menu', 'dataBindings' => array()), 'dialog' => array('selector' => '.drawer', 'tag' => 'div', 'role' => 'navigation', 'ariaModal' => false, 'presentation' => 'modal', 'html' => $drawer, 'htmlBytes' => strlen($drawer), 'htmlTruncated' => false));
    $states[] = array('sourceUrl' => $url, 'components' => array(array('selector' => '.burger', 'kind' => 'menu', 'initial' => 'closed', 'status' => 'captured', 'states' => array(array('id' => 'closed', 'html' => $toggle, 'evidence' => $evidence)), 'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '.burger', 'action' => 'click'))))));
}
$files[] = array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $receipts)));
$files[] = array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => $states)));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(1 === substr_count($templates['single'], '<!-- wp:post-title') && 1 === substr_count($templates['single'], '<!-- wp:post-content'), 'The single template keeps the shared title: ' . $templates['single']);
$assert(1 === preg_match('/height: \d+\.94px/', $templates['single']), 'The menu keeps its captured overlay height: ' . $templates['single']);
preg_match_all('/blocks-engine-dialog-trigger-[a-f0-9]{16}-\d+/', $templates['single'], $ids);
$assert(array() !== $ids[0] && 1 === count(array_unique($ids[0])), 'The menu button and its dialog keep one id: ' . $templates['single']);
foreach ($plan['pages'] as $page) {
    $slug = basename(dirname($page['source_path']));
    if (!isset($posts[$slug])) continue;
    $own = ucfirst($slug) . ' story';
    $assert('single' === ($page['route_template'] ?? 'single'), $slug . ' uses the shared single template.');
    $assert(!str_contains($page['canonical_block_markup'], 'post-title') && !str_contains($page['canonical_block_markup'], 'dialog-trigger'), $slug . ' keeps no copy of the hero.');
    foreach (array($own . ' opening paragraph.', $own . ' closing paragraph.', 'Shared media caption.') as $text) $assert(str_contains($page['canonical_block_markup'], $text), $slug . ' still holds ' . $text);
}

// A dialog whose button is shared chrome and whose panel is not must not part.
$layouts = array();
foreach (array('0123456789abcdef' => 'media', 'fedcba9876543210' => 'media empty') as $id => $class) {
    $template = '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--><!-- wp:button {"anchor":"blocks-engine-dialog-trigger-' . $id . '-1"} /--><!-- wp:group {"className":"' . $class . '","triggers":"blocks-engine-dialog-trigger-' . $id . '-1"} --><div class="wp-block-group ' . $class . '"></div><!-- /wp:group --><!-- wp:post-content /--></div><!-- /wp:group -->';
    $layouts[] = array('scope' => '', 'members' => array(), 'factored' => array('single' => $template, 'pages' => array($id => array('canonical_block_markup' => '')), 'post_templates' => array($id => $template)));
}
$merged = (new ReflectionMethod(PostChrome::class, 'mergeDesign'))->invoke(null, $layouts);
$kept = (string) ($merged['factored']['single'] ?? '');
$assert(!str_contains($kept, 'dialog-trigger'), 'A button stays with the panel it opens: ' . $kept);

// Markers hashed from each document's own CSS do not make a hero different.
$layouts = array();
foreach (array('c45280762f4f' => 'media', '109665e800fb' => 'media empty') as $hash => $class) {
    $template = '<!-- wp:group --><div class="wp-block-group"><!-- wp:group {"className":"menu-icon blocks-engine-semantic-' . $hash . '-0"} --><div class="wp-block-group menu-icon blocks-engine-semantic-' . $hash . '-0"></div><!-- /wp:group --><!-- wp:post-title /--><!-- wp:group {"className":"' . $class . '"} --><div class="wp-block-group ' . $class . '"></div><!-- /wp:group --><!-- wp:post-content /--></div><!-- /wp:group -->';
    $layouts[] = array('scope' => '', 'members' => array(), 'factored' => array('single' => $template, 'pages' => array($hash => array('canonical_block_markup' => '')), 'post_templates' => array($hash => $template)));
}
$merged = (new ReflectionMethod(PostChrome::class, 'mergeDesign'))->invoke(null, $layouts);
$kept = (string) ($merged['factored']['single'] ?? '');
$assert(str_contains($kept, '<!-- wp:post-title /-->') && str_contains($kept, 'blocks-engine-semantic-c45280762f4f-0'), 'A hero with per-document semantic markers stays shared: ' . $kept);

echo "post-design-merge-capture-evidence: ok\n";
