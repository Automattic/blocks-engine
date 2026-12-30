<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// One site header on every route, drawing a decorative SVG pattern. React's
// useId names the pattern per render (`_R_4maq_` here, `_R_2maq_` there) and
// the pattern's fill names it back through `url(#…)`. The id is render noise
// on both ends, so every route shares the one header part.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$page = static function (string $title, string $renderId): string {
    return '<!doctype html><html lang="en"><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header class="site-header"><svg class="star-field" aria-hidden="true" width="100%" height="100%"><defs><pattern id="' . $renderId . '" width="40" height="40" patternUnits="userSpaceOnUse"><circle class="twinkle" cx="4" cy="4" r="1"></circle></pattern></defs><rect width="100%" height="100%" fill="url(#' . $renderId . ')"></rect></svg>'
        . '<a class="logo" href="/">Example Hats</a><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
        . '<footer class="site-footer"><p>Example Hats, Main Street 1</p></footer></body></html>';
};
$files = array(array('path' => 'style.css', 'kind' => 'css', 'content' => '.twinkle{animation:twinkle 3s ease-in-out infinite}@keyframes twinkle{50%{opacity:.2}}'));
foreach (array('index.html' => array('Home', '_R_4maq_'), 'about/index.html' => array('About', '_R_2maq_'), 'contact/index.html' => array('Contact', '_R_4maq_'), 'faq/index.html' => array('FAQ', '_R_2maq_')) as $path => [$title, $id]) {
    $files[] = array('path' => $path, 'kind' => 'html', 'content' => $page($title, $id));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'Routes whose headers differ only in a per-render SVG id share one header part, got: ' . implode(', ', array_column($headers, 'slug')));
foreach ($plan['pages'] as $row) {
    $assert(!str_contains($row['canonical_block_markup'], 'star-field'), $row['source_path'] . ' keeps no header inline.');
}
foreach (ThemeTemplates::rendered($plan) as $slug => $template) {
    if (str_contains($template, 'wp:post-content')) $assert(str_contains($template, '"slug":"' . $headers[0]['slug'] . '"'), $slug . ' renders the shared header.');
}
// The pattern and its reference stay paired in the shared part.
$assert(1 === preg_match('/pattern id=\\\\u0022(_R_[0-9a-z]+_)\\\\u0022|pattern id="(_R_[0-9a-z]+_)"/', $headers[0]['canonical_block_markup'], $id), 'The shared header keeps the pattern id.');
$named = '' !== ($id[1] ?? '') ? $id[1] : $id[2];
$assert(str_contains($headers[0]['canonical_block_markup'], 'url(#' . $named . ')'), 'The shared header fills from its own pattern.');
echo "shell-render-id-svg-reference: ok\n";
