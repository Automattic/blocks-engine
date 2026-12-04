<?php
declare(strict_types=1);

/**
 * A responsive capture names an element's projection hook from the text of
 * its style. When one route's client reserializes that style (`grid-row` and
 * `grid-column` read back as the `grid-area` shorthand), the same footer
 * element carries a differently named hook on that route even though its
 * width-scoped rule is the same presentation. Equivalent hooks are one hook:
 * every route shares the footer part and every template binds it. Hooks whose
 * rules differ keep the footers apart.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$page = static function (string $title, string $hook, string $style, string $rule): string {
    return '<!doctype html><html><head><style>.site-footer{padding:24px;background:#f4f4f4}.signup{display:grid;grid-template-columns:repeat(12,1fr)}'
        . '@media(max-width:1023px){.' . $hook . '{' . $rule . '}}</style></head><body>'
        . '<header><p class="brand">Brand</p><nav><a href="/">Home</a><a href="/about/">About</a><a href="/terms/">Terms</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
        . '<footer class="site-footer"><p>&copy; 2035 by Example.</p><div class="signup"><div class="' . $hook . '" style="' . $style . '"><a href="/terms/">Terms</a></div></div></footer></body></html>';
};
$authored = array('grid-row:1 / span 1;grid-column:1 / span 5', 'grid-row:1 / span 1!important;grid-column:1 / span 12!important');
$reserialized = array('grid-area: 1 / 1 / span 1 / span 5', 'grid-area: 1 / 1 / span 1 / span 12!important');
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$footers = static fn(array $plan): array => array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));

$routes = array(
    'index.html' => $page('Welcome', 'data-blocks-engine-capture-responsive-7474f29df232', ...$reserialized),
    'about/index.html' => $page('About', 'data-blocks-engine-capture-responsive-609427f47a58', ...$authored),
    'terms/index.html' => $page('Terms', 'data-blocks-engine-capture-responsive-609427f47a58', ...$authored),
);
$plan = $compile($routes);
$shared = $footers($plan);
$assert(1 === count($shared), 'One footer part serves every route: ' . json_encode(array_column($shared, 'slug')));
$covered = $shared[0]['placement']['source_paths'] ?? array_keys($shared[0]['provenance']['sources'] ?? array());
sort($covered);
$expected = array_keys($routes);
sort($expected);
$assert($expected === $covered, 'The shared footer covers every route: ' . json_encode($covered));
foreach (ThemeTemplates::rendered($plan) as $slug => $template) {
    $assert(str_contains($template, '"slug":"' . $shared[0]['slug'] . '"'), "Template {$slug} binds the shared footer.");
}
foreach ($plan['pages'] as $row) {
    $assert(!preg_match('/<footer[\s>]/', $row['canonical_block_markup']), 'Route content keeps no footer landmark: ' . $row['source_path']);
}

// A hook whose rule is a different presentation still splits the footer.
$routes['index.html'] = $page('Welcome', 'data-blocks-engine-capture-responsive-7474f29df232', 'grid-area: 1 / 1 / span 1 / span 5', 'grid-area: 1 / 1 / span 1 / span 6!important');
$distinct = $footers($compile($routes));
$together = false;
foreach ($distinct as $part) {
    $paths = $part['placement']['source_paths'] ?? array_keys($part['provenance']['sources'] ?? array());
    $together = $together || (in_array('index.html', $paths, true) && in_array('about/index.html', $paths, true));
}
$assert(1 < count($distinct) && !$together, 'A different responsive rule keeps the home footer apart: ' . json_encode(array_column($distinct, 'placement')));

echo "Shared footer equivalent projection hooks: passed\n";
