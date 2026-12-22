<?php
declare(strict_types=1);

/**
 * A route that writes the site header after its content still has a frame.
 *
 * Site builders can place a fixed or sticky header at the end of the body, just
 * before the footer. The content is then every block before the header. Without
 * a frame both part references stayed in that route's post content and its
 * template had no header or footer.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };
$header = '<div class="bar" role="banner"><a href="/">Acme</a><nav><a href="/news/">News</a><a href="/terms/">Terms</a></nav></div>';
$footer = '<footer class="colophon"><p>© 2026 Acme</p></footer>';
$page = static fn(string $body): string => '<!doctype html><html><head><style>.bar{position:fixed;top:0;left:0;right:0}.colophon{padding:24px}</style></head><body>' . $body . '</body></html>';
$wrap = static fn(string $title, string $heading = 'h1'): string => '<div class="page-wrapper"><section><' . $heading . '>' . $title . '</' . $heading . '><p>Copy for ' . $title . '.</p></section></div>';
$compile = static fn(callable $trailing): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page($header . $wrap('Home') . $footer),
    // The header inside this route's wrapper keeps both parts inline.
    'terms/index.html' => $page('<div class="shell">' . $header . $wrap('Terms') . $footer . '</div>'),
    'visit/index.html' => $page($header . $wrap('Visit') . $footer),
    'news/index.html' => $page($trailing('News')),
    'jobs/index.html' => $page($trailing('Jobs')),
    'team/index.html' => $page($trailing('Team')),
)))->toArray()['source_reports']['wordpress_site_plan'];

$plan = $compile(static fn(string $title): string => $wrap($title) . $header . $footer);
$pages = array_column($plan['pages'], null, 'slug');
$template = ThemeTemplates::rendered($plan)[$pages['news']['route_template'] ?? 'page-news'] ?? '';
$assert(!str_contains($pages['news']['canonical_block_markup'], 'wp:template-part'), 'The route content holds no template part: ' . $pages['news']['canonical_block_markup']);
$assert(str_contains($pages['news']['canonical_block_markup'], 'Copy for News.'), 'The route keeps its own content.');
$slot = strpos($template, 'wp:post-content');
$assert(false !== $slot && $slot < strpos($template, '"slug":"header"') && strpos($template, '"slug":"header"') < strpos($template, '"slug":"footer"'), 'The route template renders the content, header and footer in source order: ' . $template);
$generic = ThemeTemplates::rendered($plan)['page'] ?? '';
$assert(strpos($generic, '"slug":"header"') < strpos($generic, 'wp:post-content') && str_contains($generic, '"slug":"footer"'), 'New pages lead with the header even when more routes trail it: ' . $generic);

// Blocks before the header without a heading or main landmark may be a notice
// or a skip link: they do not prove a content boundary.
$plan = $compile(static fn(string $title): string => $wrap($title, 'p') . $header . $footer);
$pages = array_column($plan['pages'], null, 'slug');
$assert(str_contains($pages['news']['canonical_block_markup'], 'wp:template-part'), 'Unproven leading blocks do not become the content slot.');

echo "header-after-content-shell-frame: ok\n";
