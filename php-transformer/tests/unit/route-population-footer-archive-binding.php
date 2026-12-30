<?php
declare(strict_types=1);

/**
 * Most routes carry a desktop and a phone document and share one footer; two
 * tag archive routes, captured as a single document, share another footer.
 * That second footer is a route population's part, bound to its members'
 * override templates. The members project onto tag archives, so their archive
 * templates are what renders them: each must reference the population's part,
 * or the footer is lost on those routes and the part ships unreferenced.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$dual = static fn(string $body): string => '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>';
$header = '<header><nav><a href="/">Field Journal</a></nav></header>';
$footer = '<footer><p>Field Journal footer</p></footer>';
$credit = '<footer><p>Theme images by <a href="https://example.org/photos">Example Photos</a></p></footer>';
$tags = array('alpha', 'beta', 'gamma', 'delta');
$links = implode(' ', array_map(static fn(string $tag): string => '<a href="/tag/' . $tag . '/">' . ucfirst($tag) . '</a>', $tags));
$files = array('index.html' => $dual($header . '<main><h1>Home</h1></main>' . $footer));
$cards = '';
foreach (array('one', 'two') as $slug) {
    $files['posts/' . $slug . '/index.html'] = $dual($header . '<main><article itemscope itemtype="https://schema.org/BlogPosting"><h1 itemprop="headline">Report ' . $slug . '</h1><p>Full report ' . $slug . '.</p>' . $links . '</article></main>' . $footer);
    $cards .= '<article class="card"><h2><a href="/posts/' . $slug . '/">Report ' . $slug . '</a></h2><p>Summary ' . $slug . '.</p></article>';
}
foreach ($tags as $tag) {
    $credited = in_array($tag, array('gamma', 'delta'), true);
    $body = $header . '<main><h1>' . ucfirst($tag) . '</h1><p>About ' . $tag . ' notes.</p><section>' . $cards . '</section></main>' . ($credited ? $credit : $footer);
    $files['tag/' . $tag . '/index.html'] = $credited ? $body : $dual($body);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$credits = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area'] && str_contains($part['canonical_block_markup'], 'Theme images by')));
$assert(1 === count($credits) && 'route_population' === ($credits[0]['provenance']['reason'] ?? null), 'The credited routes share one population footer part: ' . json_encode(array_column($plan['template_parts'], 'placement', 'slug')));
$templates = ThemeTemplates::rendered($plan);
foreach (array('gamma', 'delta') as $tag) {
    $assert(isset($templates['tag-' . $tag]), "The {$tag} archive renders through its own template.");
    $assert(str_contains($templates['tag-' . $tag], '"slug":"' . $credits[0]['slug'] . '"'), "The {$tag} archive template binds the population footer part: " . $templates['tag-' . $tag]);
}
foreach (array('alpha', 'beta') as $tag) {
    $assert(str_contains($templates['tag-' . $tag], '"slug":"footer"') && !str_contains($templates['tag-' . $tag], '"slug":"' . $credits[0]['slug'] . '"'), "The {$tag} archive keeps the site footer.");
}

echo "Route population footer archive binding: passed\n";
