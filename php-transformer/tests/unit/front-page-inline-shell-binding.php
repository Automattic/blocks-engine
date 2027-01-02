<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Every route nests its header in one page canvas. The home page has no main
// landmark, heading or footer, so it keeps the header inline in its content.
// When the front page's frame moves into its template with the sidebar the
// articles share, the header reference moves too, and the template binds it.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$sidebar = '<div class="side"><h2>Topics</h2><p>Browse all topics</p><p>Every story is filed under one topic, from local walks to seasonal recipes.</p><nav aria-label="Topics"><a href="/">Home</a><a href="/journal/first/">Latest</a></nav></div>';
$style = '<style>.canvas{margin:0 auto}.top{padding:12px;background:#eee}.cols{display:flex;gap:24px;padding:20px}.col{flex:1}.side{width:260px;background:#ddd;padding:10px}.legal{padding:40px;background:#222;color:#fff}</style>';
$document = static fn(string $title, string $column, string $extra = '', string $head = '', string $footer = '<footer class="legal"><p>North Journal, 12 Example Street, Exampleton</p></footer>'): string => '<!doctype html><html><head><title>' . $title . '</title>' . $style . $head . '</head><body><div class="canvas">'
    . '<header class="top"><p>North Journal of everyday reading</p></header>' . $extra
    . '<div class="cols"><div class="col">' . $column . '</div>' . $sidebar . '</div>'
    . $footer . '</div></body></html>';
$files = array('index.html' => $document('Home', '<div class="intro"><p>Welcome to the front page.</p><p>Read the latest stories below.</p></div>', footer: ''));
foreach (array('first' => '<div class="extra"><p>Watch the film</p></div>', 'second' => '<aside class="extra"><p>Second edition</p><ul><li>One</li></ul></aside>', 'third' => '<section class="extra"><h2>Notice</h2></section>') as $slug => $extra) {
    $date = '2026-01-0' . (1 + strlen($slug) % 7);
    $files["journal/{$slug}/index.html"] = $document(ucfirst($slug), '<main><article><h1>' . ucfirst($slug) . '</h1><time datetime="' . $date . '">' . $date . '</time><div class="body"><p>Body of the ' . $slug . ' story.</p><p>More of the ' . $slug . ' story.</p></div></article></main>', $extra,
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . ucfirst($slug) . '","datePublished":"' . $date . '"}</script>');
}
$view = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView();
if (!isset($view['wordpress_site_plan']['templates'])) $fail('the site plan must validate: ' . implode('; ', array_column($view['diagnostics'] ?? array(), 'message')));
$plan = $view['wordpress_site_plan'];
$templates = array_column($plan['templates'], null, 'slug');
$header = current(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'] && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)));
if (false === $header) $fail('the nested header should be an inline shared shell');
if (!isset($templates['front-page'])) $fail('the home page needs its own template');
if (!in_array($header['slug'], $templates['front-page']['shell_frame'] ?? array(), true)) $fail('the front page template must bind the header it now renders');
foreach ($plan['pages'] as $page) if (!empty($page['entrypoint']) && str_contains($page['canonical_block_markup'], '"slug":"' . $header['slug'] . '"')) $fail('the home page content must not keep the header');
echo "front-page-inline-shell-binding: ok\n";
