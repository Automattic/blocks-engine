<?php
declare(strict_types=1);

// A document can print its article once per device, as sibling copies that each
// show on one device alone. When something outside a post's body varied in a
// way the template has no slot for, the bodies of all copies were gathered
// into the first copy's content slot. That copy shows on phones alone, so the
// post was blank on desktop.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$post = static function (string $slug, string $body): array {
    $title = ucfirst($slug) . ' story';
    $article = static fn(string $device): string => '<article><header><h1>' . $title . '</h1><p>April 10, 2026</p></header><section>' . $body . '</section><footer><button type="button" id="more-' . $slug . $device . '">More</button></footer></article>';
    $copies = '';
    foreach (array('mobile', 'tablet') as $device) $copies .= '<div id="feed--data-blocks-engine-capture-' . $device . '" data-blocks-engine-capture-device-only="' . $device . '">' . $article('--data-blocks-engine-capture-' . $device) . '</div>';
    $copies .= '<div id="feed" data-blocks-engine-capture-device-hide="mobile tablet">' . $article('') . '</div>';
    return array('path' => $slug . '.html', 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body><main>' . $copies . '</main></body></html>', 'metadata' => array('route_path' => '/' . $slug, 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => '2026-04-10T08:00:00Z')));
};

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Journal</title></head><body><main><h1>Journal</h1><p>Notes.</p></main></body></html>'),
    $post('alpha', '<h2>Opening of alpha</h2><p>Middle of alpha.</p><ul><li>First of alpha</li><li>Last of alpha</li></ul>'),
    $post('beta', '<p>Opening of beta.</p><h2>Middle of beta</h2><p>End of beta.</p>'),
)))->toArray()['source_reports']['wordpress_site_plan'];

$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$templates = array_map(static fn(string $markup): string => preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn(array $match): string => $parts[json_decode($match[1], true)['slug'] ?? ''] ?? '', $markup), array_column($plan['templates'], 'canonical_block_markup', 'slug'));

foreach (array_column($plan['pages'], null, 'source_path') as $path => $page) {
    if ('index.html' === $path) continue;
    $slug = basename($path, '.html');
    $template = $templates[$page['route_template'] ?? 'single'];
    $assert(1 === substr_count($page['canonical_block_markup'], 'Opening of ' . $slug), $slug . ' stores its article once', $page['canonical_block_markup']);
    // Each copy's title starts that copy: the text up to the next is its own.
    $copies = array_slice(explode('<!-- wp:post-title', $template), 1);
    $assert(3 === count($copies), $slug . ' has a title in every device copy', $template);
    foreach ($copies as $copy) $assert(str_contains($copy, '<!-- wp:post-content') || str_contains($copy, 'Opening of ' . $slug), $slug . ' shows its body in every device copy', $template);
}

fwrite(STDOUT, "device article copies keep their own body: passed\n");
