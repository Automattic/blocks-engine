<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A sidebar beside every article and beside the home page's own column is one
// template part. The home page keeps only its own column as content.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$sidebar = '<div class="side"><h2>Topics</h2><p>Browse all topics</p><p>Every story is filed under one topic, from local walks to seasonal recipes.</p><nav aria-label="Topics"><a href="/">Home</a><a href="/journal/first/">Latest</a></nav></div>';
$style = '<style>.top{padding:12px;background:#eee}.cols{display:flex;gap:24px;padding:20px}.col{flex:1}.side{width:260px;background:#ddd;padding:10px}.legal{padding:40px;background:#222;color:#fff}</style>';
$document = static fn(string $title, string $column, string $side, string $extra = '', string $head = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $style . $head . '</head><body>'
    . '<header class="top"><p>North Journal of everyday reading</p></header>' . $extra
    . '<div class="cols"><div class="col">' . $column . '</div>' . $side . '</div>'
    . '<footer class="legal"><p>North Journal, 12 Example Street, Exampleton</p></footer></body></html>';
$compile = static function (string $homeSide) use ($document, $sidebar): array {
    $files = array('index.html' => $document('Home', '<main><h1>Welcome</h1><p>Welcome to the front page.</p></main>', $homeSide));
    foreach (array('first' => '<div class="extra"><p>Watch the film</p></div>', 'second' => '<aside class="extra"><p>Second edition</p><ul><li>One</li></ul></aside>', 'third' => '<section class="extra"><h2>Notice</h2></section>') as $slug => $extra) {
        $date = '2026-01-0' . (1 + strlen($slug) % 7);
        $files["journal/{$slug}/index.html"] = $document(ucfirst($slug), '<main><article><h1>' . ucfirst($slug) . '</h1><time datetime="' . $date . '">' . $date . '</time><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article></main>', $sidebar, $extra,
            '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . ucfirst($slug) . '","datePublished":"' . $date . '"}</script>');
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
};
$home = static function (array $plan) use ($fail): string {
    foreach ($plan['pages'] as $page) if (!empty($page['entrypoint'])) return $page['canonical_block_markup'];
    $fail('the home page is missing');
};

$plan = $compile($sidebar);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$holders = array_keys(array_filter($parts, static fn(string $markup): bool => str_contains($markup, 'Browse all topics')));
if (1 !== count($holders)) $fail('the sidebar should be one template part, found ' . count($holders));
$content = $home($plan);
if (str_contains($content, 'Browse all topics')) $fail('the home page must not keep its own copy of the sidebar');
if (!str_contains($content, 'Welcome to the front page.')) $fail('the home page keeps its own column');
if (!isset($templates['front-page'])) $fail('the home page needs its own template');
if (1 !== substr_count($templates['front-page'], '"slug":"' . $holders[0] . '"')) $fail('the front page template must reference the sidebar once');
if (1 !== substr_count($templates['front-page'], '<!-- wp:post-content')) $fail('the front page template must hold the content once');
if (str_contains($templates['front-page'], 'Welcome to the front page.')) $fail('page content must not move into the template');
if (str_contains($templates['page'] ?? '', $holders[0])) $fail('other pages must not gain the sidebar');
foreach ($templates as $slug => $markup) if (str_contains($markup, 'Browse all topics')) $fail("{$slug} must not inline the sidebar");

// A home page whose sidebar differs keeps all of it as its own content.
$own = $home($compile(str_replace('Browse all topics', 'Browse the home topics', $sidebar)));
if (!str_contains($own, 'Browse the home topics')) $fail('a sidebar of the home page alone stays in its content');
echo "front-page-shares-article-chrome: ok\n";
