<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// The same anchored footer has the same copy and block layout on each route,
// but one route hides a line on phones. That is presentation, not menu state.
$files = array();
$visibility = '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
foreach (array('index.html' => 'Welcome', 'workshops/index.html' => 'Workshops', 'hours/index.html' => 'Hours') as $route => $title) {
    $hide = 'Hours' === $title ? ' data-blocks-engine-capture-device-hide="mobile"' : '';
    $files[$route] = '<!doctype html><html lang="en"><head><title>' . $title . '</title>' . $visibility . '</head><body><div class="frame">'
        . '<header><p>Example Bakery</p></header><main><h1>' . $title . '</h1><p>Page copy for ' . $title . '.</p></main>'
        . '<footer id="bakery-footer"><p>Fresh bread every morning.</p><p' . $hide . '>Ask about rye loaves.</p></footer><div class="notice"><p>' . $title . ' availability notice.</p></div></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$footers = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area']), 'canonical_block_markup', 'slug');
$assert(2 === count($footers), 'The footer with different phone visibility gets its own part.');
$templates = ThemeTemplates::rendered($plan);
foreach ($plan['pages'] as $page) {
    $isVariant = 'hours' === $page['slug'];
    $assert(!str_contains($page['canonical_block_markup'], '<footer'), 'Post content does not own the footer.');
    $slug = !empty($page['entrypoint']) ? 'front-page' : ($page['route_template'] ?? 'page-' . $page['slug']);
    $template = $templates[$slug] ?? $templates['page'];
    $assert(1 === preg_match_all('/"slug":"(footer[^"\s]*)"/', $template, $matches), 'The route template references exactly one footer.');
    $assert($isVariant === str_contains($footers[$matches[1][0]], 'blocks-engine-device-hide-mobile'), 'The referenced footer preserves the route phone visibility.');
}

echo "Route footer device visibility: passed\n";
