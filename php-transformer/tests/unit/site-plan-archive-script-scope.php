<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentScripts;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Discovered by tests/run.php with the other unit fixtures. A captured
// category page that becomes a native archive keeps its document scripts.
// The archive request has no page ID, so a page scope never matches it; the
// script must be scoped to the archive route like its stylesheets are.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$files = array('site.css' => '.all-copy{width:601px;padding:13px}');
$add = static function (string $path, string $route, string $body, array $metadata = array()) use (&$files): void {
    $files[] = array('path' => $path, 'content' => '<html><head><link rel="stylesheet" href="/site.css"><script>document.documentElement.setAttribute("data-ready","1");</script></head><body><main><div class="all-copy">' . $body . '</div></main></body></html>', 'metadata' => $metadata + array('route_path' => $route));
};
$add('index.html', '/', '<h1>Home</h1>');
$add('journal/index.html', '/journal', '<h1>Journal</h1><article><h2><a href="/journal/first">First</a></h2><p>First summary.</p></article><article><h2><a href="/journal/second">Second</a></h2><p>Second summary.</p></article>');
foreach (array('first', 'second') as $slug) {
    $add('journal/' . $slug . '.html', '/journal/' . $slug, '<h1>' . ucfirst($slug) . '</h1><p>Full story ' . $slug . '.</p><a href="/category/notes">Notes</a>', array('post_type' => 'post'));
}
$add('category/notes.html', '/category/notes', '<h1>Notes</h1><article><h2><a href="/journal/first">First</a></h2><p>First summary.</p></article><article><h2><a href="/journal/second">Second</a></h2><p>Second summary.</p></article>');
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
if (!isset($result['source_reports']['wordpress_site_plan'])) throw new RuntimeException(json_encode($result['diagnostics']));
$plan = $result['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$assert(1 === count($plan['taxonomy_entities']), 'The captured category becomes a native archive.');
$loading = DocumentScripts::loading($plan['pages'], $plan['template_parts'], $plan['assets'], $plan['reference_tokens'], $plan['operations'], $plan['runtime_declarations'], $plan['theme']['document_roots'] ?? array());
$archiveScopes = array();
foreach ($loading['scripts'] as $script) foreach ($script['scopes'] as $scope) if ('category/notes.html' === ($scope['source_path'] ?? null)) $archiveScopes[] = $scope;
$assert(array() !== $archiveScopes, 'The archive document keeps its script.');
foreach ($archiveScopes as $scope) {
    $assert('archive' === $scope['kind'], 'The archive script is scoped to the archive route, not to a page: ' . json_encode($scope));
    $assert('category/notes' === $scope['route_path'], 'The archive script scope names the captured archive route.');
}
$bootstrap = array_values(array_filter($plan['writes'], static fn(array $write): bool => 'functions.php' === ($write['target_path'] ?? null)))[0]['payload']['data'] ?? '';
$assert(1 === preg_match("/if \\( 'category\\/notes' === blocks_engine_archive_path\\(\\) \\) wp_enqueue_script\\(/", $bootstrap), 'The theme enqueues the script on the archive route.');
echo "Archive script scope passed.\n";
