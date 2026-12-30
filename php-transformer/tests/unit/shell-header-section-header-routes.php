<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Three routes serve one banner with the site menu. The front page also uses
// <header> for two of its own sections after the banner: a hero with the page
// heading and a call-out band with an h2. Neither holds navigation. They are
// page content, so they must neither compete with the banner for the shared
// header part nor keep the front page's template from rendering it.
$root = dirname(__DIR__) . '/fixtures/header-banner-with-section-header-routes/';
$files = array();
foreach (array('index.html', 'about/index.html', 'contact/index.html', 'style.css') as $path) {
    $files[] = array('path' => 'website/' . $path, 'content' => (string) file_get_contents($root . $path));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(array('header') === array_column($headers, 'slug'), 'one shared header part, got: ' . implode(', ', array_column($headers, 'slug')));
$sources = array_keys($headers[0]['provenance']['sources'] ?? array());
sort($sources);
$assert(array('website/about/index.html', 'website/contact/index.html', 'website/index.html') === $sources, 'the header part serves every route, got: ' . implode(', ', $sources));
$assert(str_contains($headers[0]['canonical_block_markup'], 'site-bar') && !str_contains($headers[0]['canonical_block_markup'], 'hero'), 'the header part is the banner alone');
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'site-bar'), $page['slug'] . ': page content does not carry the banner');
}
$home = current(array_filter($plan['pages'], static fn(array $page): bool => !empty($page['entrypoint'])));
$assert(is_array($home) && str_contains($home['canonical_block_markup'], 'We build things') && str_contains($home['canonical_block_markup'], 'Join us'), 'the section headers stay front page content');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$front = $templates['front-page'] ?? $templates['page'];
$assert(str_contains($front, '"slug":"header"'), 'the front page template renders the header part');
echo "shell-header-section-header-routes: ok\n";
