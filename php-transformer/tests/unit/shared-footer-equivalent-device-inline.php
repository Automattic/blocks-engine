<?php
declare(strict_types=1);

/**
 * A device-selection capture carries a phone layout as device-inline evidence:
 * the element's declarations for that device, as the capturing client
 * serialized them. One route's client reads `grid-row` and `grid-column` back
 * as the `grid-area` shorthand, so the same footer element carries differently
 * spelled evidence on that route even though the phone presentation is the
 * same. Equivalent declarations are one footer: every route shares the footer
 * part and every template binds it, including when each route's own
 * stylesheet resolves the footer box differently, so only the source footer
 * proves the routes share it. Declarations that differ keep the footers apart.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$page = static function (string $title, string $style, string $phone, string $routeCss = '', string $extra = '', bool $deviceDocument = false): string {
    $evidence = htmlspecialchars((string) json_encode(array('mobile' => $phone)), ENT_QUOTES);
    return '<!doctype html><html><head><style>.site-footer{padding:24px;background:#f4f4f4}.signup{display:grid;grid-template-columns:repeat(12,1fr)}</style>'
        . ('' === $routeCss ? '' : '<style>/* ' . $title . ' */' . $routeCss . '</style>') . '</head><body>'
        . ($deviceDocument ? '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' : '')
        . '<header><p class="brand">Brand</p><nav><a href="/">Home</a><a href="/about/">About</a><a href="/terms/">Terms</a></nav></header>'
        . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main>'
        . '<footer id="site-footer" class="site-footer"><p>&copy; 2035 by Example.</p><div class="signup"><div style="' . $style . '" data-blocks-engine-capture-device-inline="' . $evidence . '"><a href="/terms/">Terms</a></div></div>' . $extra . '</footer>' . ($deviceDocument ? '</div>' : '') . '</body></html>';
};
$authored = array('grid-row:1 / span 1;grid-column:1 / span 5', 'grid-row:1 / span 1;grid-column:1 / span 12;display:flex;align-items:flex-end');
$reserialized = array('grid-area: 1 / 1 / span 1 / span 5', 'grid-area: 1 / 1 / span 1 / span 12;display: flex;align-items: flex-end');
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$footers = static fn(array $plan): array => array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));

$sharesFooter = static function (array $routes) use ($compile, $footers, $assert): void {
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
};
$routes = array(
    'index.html' => $page('Welcome', ...$reserialized),
    'about/index.html' => $page('About', ...$authored),
    'terms/index.html' => $page('Terms', ...$authored),
);
$sharesFooter($routes);
// Each route's own stylesheet sizes the footer box its own way.
$sharesFooter(array(
    'index.html' => $page('Welcome', ...array_merge($reserialized, array('#site-footer{min-height:0px;margin:0}'))),
    'about/index.html' => $page('About', ...array_merge($authored, array('#site-footer{margin:0%}'))),
    'terms/index.html' => $page('Terms', ...array_merge($authored, array('#site-footer{margin:0% 0%}'))),
));
// Inside a selected device document, a footer whose signup form binds a
// runtime entity is still one shell across routes that size it differently.
$form = '<form class="newsletter" action="/subscribe" method="post"><label for="email">Email</label><input id="email" type="email" name="email" required><button type="submit">Subscribe</button></form>';
$sharesFooter(array(
    'index.html' => $page('Welcome', ...array_merge($reserialized, array('#site-footer{min-height:0px;margin:0}', $form, true))),
    'about/index.html' => $page('About', ...array_merge($authored, array('#site-footer{margin:0%}', $form, true))),
    'terms/index.html' => $page('Terms', ...array_merge($authored, array('#site-footer{margin:0% 0%}', $form, true))),
));

// A phone layout that is a different presentation still splits the footer.
$routes['index.html'] = $page('Welcome', 'grid-area: 1 / 1 / span 1 / span 5', 'grid-area: 1 / 1 / span 1 / span 6;display: flex;align-items: flex-end');
$distinct = $footers($compile($routes));
$together = false;
foreach ($distinct as $part) {
    $paths = $part['placement']['source_paths'] ?? array_keys($part['provenance']['sources'] ?? array());
    $together = $together || (in_array('index.html', $paths, true) && in_array('about/index.html', $paths, true));
}
$assert(1 < count($distinct) && !$together, 'A different phone layout keeps the home footer apart: ' . json_encode(array_column($distinct, 'placement')));

echo "Shared footer equivalent device-inline evidence: passed\n";
