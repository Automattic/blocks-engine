<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Five routes serve one banner whose menu marks the served page current. The
// two news routes put their list and its pager (a body navigation) before the
// banner in source order; the stylesheet fixes the banner over the page. The
// pager is page content: it must not shift which menu the banner's items are
// compared with, or the news routes record no current-item sources and
// compile a second header.
$root = dirname(__DIR__) . '/fixtures/header-after-body-navigation/';
$files = array();
foreach (array('index.html', 'about/index.html', 'careers/index.html', 'news/index.html', 'news/page-2.html', 'style.css') as $path) {
    $files[] = array('path' => 'website/' . $path, 'content' => (string) file_get_contents($root . $path));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(array('header') === array_column($headers, 'slug'), 'one shared header part, got: ' . implode(', ', array_column($headers, 'slug')));
$sources = array_keys($headers[0]['provenance']['sources'] ?? array());
sort($sources);
$assert(array('website/about/index.html', 'website/careers/index.html', 'website/index.html', 'website/news/index.html', 'website/news/page-2.html') === $sources, 'the header part serves every route, got: ' . implode(', ', $sources));
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'site-bar'), $page['slug'] . ': page content does not carry the header');
}
$news = current(array_filter($plan['pages'], static fn(array $page): bool => 'website/news/index.html' === $page['source_path']));
$assert(is_array($news) && str_contains($news['canonical_block_markup'], 'First story') && str_contains($news['canonical_block_markup'], 'pager'), 'the news list and its pager stay page content');
foreach ($plan['templates'] as $template) {
    $assert(!preg_match('/"slug":"header-[a-f0-9]{12}"/', $template['canonical_block_markup']), $template['slug'] . ': no route variant header part');
}
echo "shell-header-after-body-navigation: ok\n";
