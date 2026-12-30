<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// The front page is the only captured page and has no header (or no footer);
// the post has both. page.html then renders no captured route, only the pages
// authored after the import, so it carries the site's shared shell. The front
// page keeps its own design through front-page.html. Another captured page
// that has no header either renders through page.html, which stays without.
$header = '<header class="site-header"><a href="/">Example Journal</a><nav aria-label="Main"><a href="/">Home</a> <a href="/notes/first-note/">First note</a></nav></header>';
$footer = '<footer class="site-footer"><p>© Example Journal. All rights reserved.</p><a href="/">Back home</a></footer>';
$document = static fn(string $title, string $before, string $after, string $head = ''): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title>' . $head . '<style>body{margin:0}main{max-width:640px;margin:0 auto}.site-header,.site-footer{padding:16px}</style></head><body>' . $before . '<main><h1>' . $title . '</h1><p>' . $title . ' body copy for this route.</p></main>' . $after . '</body></html>';
$post = $document('First note', $header, $footer, '<meta property="article:published_time" content="2025-01-01T00:00:00Z">');
$both = array('header', 'footer');

$cases = array(
    'front page without a header' => array(array('index.html' => $document('Home', '', $footer)), array('front-page' => array('footer'), 'page' => $both, 'authored-page' => $both, 'single' => $both, 'index' => $both)),
    'front page without a footer' => array(array('index.html' => $document('Home', $header, '')), array('front-page' => array('header'), 'page' => $both, 'authored-page' => $both, 'single' => $both, 'index' => $both)),
    'another captured page without a header' => array(array('index.html' => $document('Home', '', $footer), 'about/index.html' => $document('About', '', $footer)), array('page' => array('footer'), 'single' => $both, 'index' => $both)),
);
foreach ($cases as $name => [$pages, $expected]) {
    $files = array('website/notes/first-note/index.html' => $post);
    foreach ($pages as $path => $html) $files['website/' . $path] = $html;
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    // The report names the front page as the route whose source lacks the area.
    $lacking = array_values(array_diff($both, $expected['front-page'] ?? $expected['page']))[0];
    $missing = array();
    foreach ($plan['diagnostics'] as $diagnostic) if ($lacking === ($diagnostic['area'] ?? null)) foreach ($diagnostic['exclusions'] ?? array() as $exclusion) if ('missing' === $exclusion['reason']) $missing[] = $exclusion['source_path'];
    sort($missing);
    $bare = array_map(static fn(string $path): string => 'website/' . $path, array_keys($pages));
    sort($bare);
    $assert($bare === $missing, "{$name}: the {$lacking} report names the routes without one, got " . json_encode($missing));
    $areas = array_column($plan['template_parts'], 'area', 'slug');
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    foreach ($expected as $slug => $want) {
        preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)"/', (string) ($templates[$slug] ?? ''), $match);
        $rendered = array_map(static fn(string $part): string => (string) ($areas[$part] ?? $part), $match[1]);
        $assert($want === $rendered, "{$name}: {$slug}.html renders " . json_encode($want) . ', got ' . json_encode($rendered));
    }
}

echo "new-page-shared-shell: ok\n";
