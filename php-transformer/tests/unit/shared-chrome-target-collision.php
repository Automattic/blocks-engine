<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$page = static fn(string $title): string => '<!doctype html><html><head>'
    . '<link rel="stylesheet" href="/first.css"><link rel="stylesheet" href="/second.css"><link rel="stylesheet" href="/last.css">'
    . '</head><body><header class="banner masthead"><p>Site tagline</p></header>'
    . '<main><h1>' . $title . '</h1><p>Page content</p></main></body></html>';

// The first two sheets consolidate and change the shared target. The last
// lifts the same two rules, but its retained padding rule blocks consolidation.
$first = '.banner{padding:12px}';
$second = '.masthead{border-radius:6px}';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => $page('Home'),
        'about/index.html' => $page('About'),
        'first.css' => array('path' => 'first.css', 'kind' => 'css', 'content' => $first),
        'second.css' => array('path' => 'second.css', 'kind' => 'css', 'content' => $second),
        'last.css' => array('path' => 'last.css', 'kind' => 'css', 'content' => $first . $second . 'main p{padding:4px}'),
    ),
))->toArray();

if (!in_array($result['status'], array('success', 'success_with_warnings'), true)) {
    throw new RuntimeException('Shared-chrome site compilation failed: ' . implode(' | ', array_column($result['diagnostics'], 'message')));
}
$targets = array_column($result['source_reports']['wordpress_site_plan']['assets'], 'target_path');
if (count($targets) !== count(array_unique($targets))) {
    throw new RuntimeException('Site plan asset targets must be unique.');
}

$shared = array_filter($targets, static fn(string $target): bool => str_starts_with($target, 'assets/css/shared-chrome-'));
if (1 !== count($shared)) {
    throw new RuntimeException('Identical shared-chrome styles with the same contract and reference origin must be emitted once.');
}

echo "Shared-chrome target collision: ok\n";
