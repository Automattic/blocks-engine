<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// One source footer compiled on routes that load different page CSS is one
// footer part (#7946). Per-route generated noise (RichText markers seeded by
// the route's whole stylesheet) must not split it into a part per route, while
// a genuinely different header keeps its own part.
$fixture = require dirname(__DIR__) . '/fixtures/route-device-bundle-shared-chrome.php';
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$plan = (new ArtifactCompiler())->compile($fixture)->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$partsByArea = array('header' => array(), 'footer' => array());
foreach ($plan['template_parts'] as $part) {
    if (isset($partsByArea[$part['area'] ?? ''])) $partsByArea[$part['area']][$part['slug']] = $part;
}
$describe = static fn(array $parts): string => json_encode(array_map(static fn(array $part): array => array($part['provenance']['reason'] ?? null, array_keys($part['provenance']['sources'] ?? array())), $parts));
// The parts each route's template renders, by area.
$routeParts = static function (string $sourcePath, string $area) use ($plan, $partsByArea): array {
    $slugs = array();
    foreach ($plan['templates'] as $template) {
        preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)"/', (string) $template['canonical_block_markup'], $matches);
        foreach ($matches[1] as $slug) {
            $part = $partsByArea[$area][$slug] ?? null;
            if (null !== $part && isset($part['provenance']['sources'][$sourcePath])) $slugs[$slug] = true;
        }
    }
    return array_keys($slugs);
};

$bundleRoutes = array('index.html', 'shop/one/index.html', 'shop/two/index.html', 'shop/three/index.html');
$footers = array();
foreach ($bundleRoutes as $route) {
    $slugs = $routeParts($route, 'footer');
    $assert(1 === count($slugs), $route . ' renders exactly one footer part: ' . json_encode($slugs));
    $footers[$slugs[0]] = true;
}
$assert(1 === count($footers), 'Routes sharing one source footer share one footer part: ' . $describe($partsByArea['footer']));
$assert(2 === count($partsByArea['footer']), 'One plain footer and one device-bundle footer: ' . $describe($partsByArea['footer']));

$shopHeaders = array();
foreach (array('shop/one/index.html', 'shop/two/index.html', 'shop/three/index.html') as $route) {
    $slugs = $routeParts($route, 'header');
    $assert(1 === count($slugs), $route . ' renders exactly one header part: ' . json_encode($slugs));
    $shopHeaders[$slugs[0]] = true;
}
$assert(1 === count($shopHeaders), 'Routes sharing one source header share one header part: ' . $describe($partsByArea['header']));
$homeHeaders = $routeParts('index.html', 'header');
$assert(1 === count($homeHeaders) && !isset($shopHeaders[$homeHeaders[0]]), 'The genuinely different home header keeps its own part: ' . $describe($partsByArea['header']));
$assert(str_contains($partsByArea['header'][$homeHeaders[0]]['canonical_block_markup'], 'Welcome in'), 'The home header part keeps its welcome line.');
$assert(!str_contains($partsByArea['header'][array_key_first($shopHeaders)]['canonical_block_markup'], 'Welcome in'), 'The shared item header does not show the home welcome line.');
$assert(3 === count($partsByArea['header']), 'One plain header, one home header and one item header: ' . $describe($partsByArea['header']));

foreach ($plan['pages'] as $page) {
    $assert(!str_contains((string) $page['canonical_block_markup'], '© 2026'), $page['source_path'] . ' does not keep a footer copy in its content.');
}
fwrite(STDOUT, "route-device-bundle-shared-chrome contract passed\n");
