<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Route stylesheets and route content that do not change the header's cascade
// do not split it. A page stylesheet restating a menu or button rule the site
// stylesheet already declares changes nothing (the later copy wins wherever
// the earlier one would), and a rule whose ancestor exists but never relates
// to the header button stays off it whether or not the route has another
// match for it. The header compiled on such routes is one shared part, while a
// header a route stylesheet genuinely restyles keeps its own part.
$fixture = require dirname(__DIR__) . '/fixtures/route-device-bundle-restated-header-rule.php';
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$plan = (new ArtifactCompiler())->compile($fixture)->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array();
foreach ($plan['template_parts'] as $part) {
    if ('header' === ($part['area'] ?? null)) $headers[$part['slug']] = $part;
}
$describe = static fn(): string => (string) json_encode(array_map(static fn(array $part): array => array($part['provenance']['reason'] ?? null, array_keys($part['provenance']['sources'] ?? array())), $headers));
// The header parts a route's template renders.
$routeHeaders = static function (string $sourcePath) use ($plan, $headers): array {
    $slugs = array();
    foreach ($plan['templates'] as $template) {
        preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)"/', (string) $template['canonical_block_markup'], $matches);
        foreach ($matches[1] as $slug) {
            if (isset($headers[$slug]['provenance']['sources'][$sourcePath])) $slugs[$slug] = true;
        }
    }
    return array_keys($slugs);
};

$news = $routeHeaders('news/index.html');
$events = $routeHeaders('events/index.html');
$offers = $routeHeaders('offers/index.html');
$assert(1 === count($news) && 1 === count($events) && 1 === count($offers), 'Each device-bundle route renders exactly one header part: ' . $describe());
$assert($news === $events, 'Routes sharing one source header share one header part: ' . $describe());
$assert($offers !== $news, 'The header a route stylesheet restyles keeps its own part: ' . $describe());
$assert(3 === count($headers), 'One plain header, one shared device-bundle header and one restyled header: ' . $describe());

foreach ($plan['pages'] as $page) {
    $assert(!str_contains((string) $page['canonical_block_markup'], '<!-- wp:navigation'), $page['source_path'] . ' does not keep a header copy in its content.');
}
fwrite(STDOUT, "route-device-bundle-restated-header-rule contract passed\n");
