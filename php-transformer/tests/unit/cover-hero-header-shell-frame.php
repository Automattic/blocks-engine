<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A single-route site whose header is overlaid on the hero (it sits inside
// the background-image box that lowers to core/cover) and whose footer
// follows the hero inside one page-level wrapper. The content gap is the
// header's later siblings inside the cover; the templates must carry both
// parts and the page content must not.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$files = array(
    'style.css' => '.hero-bg{background-image:url(/media/hero.jpg);background-size:cover}',
    'media/hero.jpg' => base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q=='),
    'index.html' => '<!doctype html><html><head><title>Home</title><link rel="stylesheet" href="/style.css"></head><body><div class="page"><div class="hero"><div class="hero-bg"><header><nav><a href="/">Brand</a></nav></header><h1>Welcome</h1></div></div><footer><p>© Brand</p></footer></div></body></html>',
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$parts = array_column($plan['template_parts'], 'slug', 'area');
if (!isset($parts['header'], $parts['footer'])) $fail('expected a header and a footer part: ' . json_encode($parts));
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach (array('page', 'single', '404', 'index') as $slug) {
    foreach (array('header', 'footer') as $area) if (!str_contains($templates[$slug] ?? '', '"slug":"' . $parts[$area] . '"')) $fail("template {$slug} must place the {$area} part");
}
// The hero (its cover image and heading) belongs to the entry route; the
// generic templates reuse its frame without it.
foreach (array('page', 'single', '404', 'index') as $slug) {
    if (str_contains($templates[$slug], 'wp:cover') || str_contains($templates[$slug], 'hero.jpg')) $fail("template {$slug} must not carry the hero image");
    if (str_contains($templates[$slug], 'Welcome')) $fail("template {$slug} must not carry the hero heading");
}
$content = $plan['pages'][0]['canonical_block_markup'];
if (str_contains($content, 'wp:template-part')) $fail('page content must not reference the shell parts');
if (!str_contains($content, 'Welcome')) $fail('page content keeps the hero heading');
echo "cover-hero-header-shell-frame: passed\n";
