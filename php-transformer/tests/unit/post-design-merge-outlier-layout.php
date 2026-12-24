<?php
declare(strict_types=1);

/**
 * One post whose hero differs does not strip the design the others share.
 *
 * A section's layouts merge into one template that keeps the chrome all of
 * them share. When the whole article sits in one wrapper, a post that differs
 * near the top left nothing to share: every post, and each post written later,
 * got a template that was only its content slot, without a title. A control all
 * posts repeat after the article is still shared, and must not hide that.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if ($condition) return;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};
// Slug => the hero class, and the class of the media block between the hero and the body.
$posts = array(
    'alpha' => array('hero', 'media'), 'gamma' => array('hero', 'media'), 'delta' => array('hero', 'media'),
    'epsilon' => array('hero', 'media empty'), 'eta' => array('hero', 'media empty'),
    'outlier' => array('hero alternate', 'media'),
);
foreach (array('', '<div class="floating"><p>Call the office.</p></div>') as $after) {
$files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><h1>Home</h1><p>Welcome.</p></body></html>');
$day = 10;
foreach ($posts as $slug => [$hero, $media]) {
    $title = ucfirst($slug) . ' story';
    $date = '2024-01-' . ++$day;
    $files['news/' . $slug . '/index.html'] = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body><div class="page"><div class="' . $hero . '"><p class="post-date"><time datetime="' . $date . '">' . $date . '</time></p><h1 class="post-title">' . $title . '</h1></div><div class="' . $media . '"><p>Shared media caption.</p></div><div class="post-body"><p>' . $title . ' opening paragraph.</p><p>' . $title . ' closing paragraph.</p></div></div>' . $after . '</body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(1 === substr_count($templates['single'], '<!-- wp:post-title') && 1 === substr_count($templates['single'], '<!-- wp:post-content') && ('' === $after || str_contains($templates['single'], 'Call the office.')), 'The single template keeps the shared title: ' . $templates['single']);
foreach ($plan['pages'] as $page) {
    $slug = basename(dirname($page['source_path']));
    if (!isset($posts[$slug])) continue;
    $rendered = str_replace('<!-- wp:post-title', ucfirst($slug) . ' story<!-- wp:post-title', $templates[$page['route_template'] ?? 'single']) . $page['canonical_block_markup'];
    $own = ucfirst($slug) . ' story';
    $assert('outlier' === $slug || 'single' === ($page['route_template'] ?? 'single'), $slug . ' uses the shared single template.');
    // The title is a paragraph lead too: count its heading, or the title slot.
    $assert(1 === substr_count($rendered, '<!-- wp:post-title') + substr_count($rendered, '>' . $own . '</h1>'), $slug . ' renders its title once.');
    foreach (array($own . ' opening paragraph.', $own . ' closing paragraph.', 'Shared media caption.', 'outlier' === $slug ? 'hero alternate' : 'hero') as $text) $assert(str_contains($rendered, $text), $slug . ' still renders ' . $text);
}
}

echo "post-design-merge-outlier-layout: ok\n";
