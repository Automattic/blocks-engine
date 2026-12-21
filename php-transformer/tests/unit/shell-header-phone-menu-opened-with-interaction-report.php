<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Three routes serve one header with a phone menu toggle and an empty overlay
// the page script fills when it opens. The capture opened the menu on the
// front page only, and its interaction report records that opened menu. The
// report is projected before the shells are compared, so the front page's
// overlay arrives adopted in place as a captured dialog at its resting
// presentation, with the trigger bound to it. That is still the header at
// rest on the other routes, not a different header.
$root = dirname(__DIR__) . '/fixtures/header-phone-menu-opened-with-interaction-report/';
$files = array();
foreach (array('index.html', 'about/index.html', 'contact/index.html', 'style.css') as $path) {
    $files[] = array('path' => 'website/' . $path, 'content' => (string) file_get_contents($root . $path));
}
$reports = array('capture-receipt.json', 'interaction-states.json');
foreach ($reports as $path) $files[] = array('path' => $path, 'content' => (string) file_get_contents($root . $path));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files, 'reports' => $reports))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(array('header') === array_column($headers, 'slug'), 'one shared header part, got: ' . implode(', ', array_column($headers, 'slug')));
$sources = array_keys($headers[0]['provenance']['sources'] ?? array());
sort($sources);
$assert(array('website/about/index.html', 'website/contact/index.html', 'website/index.html') === $sources, 'the header part serves every route, got: ' . implode(', ', $sources));
// The part is compiled from a route at rest: the toggle and its overlay stay.
$assert(1 === preg_match('/"className":"toggle\b/', $headers[0]['canonical_block_markup']), 'the header part keeps the menu toggle');
$assert(1 === preg_match('/"className":"overlay\b/', $headers[0]['canonical_block_markup']), 'the header part keeps the menu overlay');
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'site-bar'), $page['slug'] . ': page content does not carry the header');
}
foreach ($plan['templates'] as $template) {
    $assert(!preg_match('/"slug":"header-[a-f0-9]{12}"/', $template['canonical_block_markup']), $template['slug'] . ': no route variant header part');
}
echo "shell-header-phone-menu-opened-with-interaction-report: ok\n";
