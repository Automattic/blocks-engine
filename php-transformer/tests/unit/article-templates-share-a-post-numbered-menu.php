<?php
declare(strict_types=1);

// A captured share menu names its post in its ids, and the id generated for
// its button is a hash of them. Posts whose layouts differ elsewhere keep
// their own templates, but store that menu once.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/fixtures/captured-components.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($context, JSON_UNESCAPED_SLASHES) . "\n"); exit(1); } };

$post = static function (string $slug, string $number, string $aside, string $mail = 'Mail'): array {
    $title = ucfirst($slug);
    $states = htmlspecialchars(json_encode(array('resting' => array('class' => 'menu', 'style' => null, 'hidden' => true), 'opened' => array('class' => 'menu', 'style' => null))), ENT_QUOTES);
    $links = '';
    foreach (array($mail, 'Chat', 'Board', 'Feed') as $network) $links .= '<li>' . $network . ' this story with the people you walk with</li>';
    $button = '<button id="share-button-' . $number . '" type="button" aria-label="Share" aria-expanded="false" aria-controls="share-menu-' . $number . '"';
    return array('path' => $slug . '.html', 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body><header><p>Field Journal</p></header><main><article><h3 class="entry-title">' . $title . '</h3>'
        . '<div class="sharing">' . $button . ' data-blocks-engine-capture-dialog-trigger="share-menu-' . $number . '">Share</button>'
        . '<ul id="share-menu-' . $number . '" class="menu data-blocks-engine-capture-dropdown" hidden data-blocks-engine-capture-dialog-panel="share-menu-' . $number . '" data-blocks-engine-capture-existing-panel="' . $states . '">' . $links . '</ul></div>'
        . '<div class="entry-content" id="post-body-' . $number . '"><p>' . $title . ' in the morning.</p><p>The path ends at the gate.</p></div>'
        . '<div class="after">' . $button . ' data-blocks-engine-capture-dialog-trigger="share-menu-' . $number . '">Share</button></div></article></main>' . $aside . '<footer><p>Written outdoors.</p></footer></body></html>',
        'metadata' => array('route_path' => '/' . $slug, 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => '2026-04-10T08:00:00Z')));
};
$other = '<p>Other</p>';
$states = array(array('status' => 'captured', 'trigger' => array('selector' => '.other', 'tag' => 'button', 'label' => 'Other', 'dataBindings' => array()), 'dialog' => array('html' => $other, 'htmlBytes' => strlen($other), 'htmlTruncated' => false, 'presentation' => 'dropdown')));
$route = static fn(array $post): string => 'https://example.test' . $post['metadata']['route_path'];
$compile = static fn(array ...$posts): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array_map(static fn(array $post): array => array('url' => $route($post), 'path' => $post['path']), $posts)))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => array_map(static fn(array $post): array => array('sourceUrl' => $route($post), 'components' => captured_components($states)), $posts)))),
    array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Field Journal</title></head><body><header><p>Field Journal</p></header><main><h1>Field Journal</h1></main><footer><p>Written outdoors.</p></footer></body></html>'),
    ...$posts,
)))->toArray()['source_reports']['wordpress_site_plan'];
/** Stored copies of the menu, and per post the trigger ids its menus and buttons name. */
$read = static function (array $plan): array {
    $stored = substr_count(implode('', array_column(array_merge($plan['templates'], $plan['template_parts'], $plan['pages']), 'canonical_block_markup')), '<li>Chat this story');
    $bound = array();
    foreach ($plan['pages'] as $page) {
        if ('post' !== $page['post_type']) continue;
        $markup = ThemeTemplates::rendered($plan)[$page['route_template'] ?? 'single'] . $page['canonical_block_markup'];
        preg_match_all('/"data-blocks-engine-triggers":"(blocks-engine-dialog-trigger-[^" ]+)/', $markup, $menus);
        preg_match_all('/"(?:id|anchor)":"(blocks-engine-dialog-trigger-[^"]+)"/', $markup, $buttons);
        $bound[$page['source_path']] = array($menus[1], array_values(array_unique($buttons[1])));
    }
    return array($stored, $bound);
};

[$stored, $bound] = $read($plan = $compile($post('north', '4101', '<aside><h2>Guides</h2><p>Walks and tools.</p></aside>'), $post('mill', '4102', '<aside><p>Weather</p></aside><nav><a href="/north">Next</a></nav>')));
$assert(1 === $stored, 'the menu is stored once', array($stored, array_column($plan['templates'], 'canonical_block_markup', 'slug')));
foreach ($bound as $path => [$menus, $buttons]) $assert(1 === count($menus) && $menus === $buttons, $path . ': the button still opens the menu', $bound);
$single = ThemeTemplates::rendered($plan)['single'];
$assert(1 === preg_match('/"anchor":"(blocks-engine-dialog-trigger-[^"]+)"/', $single, $button) && str_contains($single, '"data-blocks-engine-triggers":"' . $button[1]), 'a new post has the button that opens its menu', $single);

// Menus that say different things stay apart.
[$stored] = $read($compile($post('north', '4101', '<aside><h2>Guides</h2></aside>'), $post('mill', '4102', '<aside><p>Weather</p></aside>', 'Letter')));
$assert(2 === $stored, 'two different menus are both stored', $stored);

echo "article templates share a post-numbered menu: passed\n";
