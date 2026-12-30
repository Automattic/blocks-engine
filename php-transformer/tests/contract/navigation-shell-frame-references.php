<?php
declare(strict_types=1);

// A navigation landmark between a page's main content and its inline footer
// stays in the shell frame hoisted into the theme templates. It must reference
// a saved navigation entity like navigation left in pages and template parts,
// rather than rendering as an unsaved inline menu in every frame template.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$icon = static fn(string $id): string => '<svg viewBox="0 0 64 64"><use xlink:href="/icons.svg#' . $id . '"></use></svg>';
$social = '<nav class="icon-list">'
    . '<a href="mailto:hello@example.com" aria-label="Email">' . $icon('email') . '</a>'
    . '<a href="https://www.facebook.com/example" aria-label="Facebook">' . $icon('facebook') . '</a>'
    . '<a href="https://www.instagram.com/example/" aria-label="Instagram">' . $icon('instagram') . '</a>'
    . '<a href="https://www.linkedin.com/company/example/" aria-label="LinkedIn">' . $icon('linkedin') . '</a>'
    . '</nav>';
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title></head><body><div class="site-wrapper">'
    . '<header><a href="/">Acme</a><nav><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></header>'
    . '<main><h1>' . $title . '</h1><p>' . $title . ' text.</p></main>'
    . '<footer><section><h2>Stay in touch</h2>' . $social . '</section>'
    . '<p>Acme acknowledges the community it serves.</p><p>' . $title . ' footer note</p></footer>'
    . '</div></body></html>';
$files = array();
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $title) $files[$path] = $page($title);

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$framed = array_filter($plan['templates'], static fn(array $template): bool => array() !== ($template['shell_frame'] ?? array()) && str_contains($template['canonical_block_markup'], 'icon-list'));
if (array() === $framed) throw new RuntimeException('The fixture must keep the icon navigation in a shell frame template.');
$markup = implode('', array_column(array_merge($plan['pages'], $plan['template_parts'], $plan['templates']), 'canonical_block_markup'));
preg_match_all('/<!-- wp:navigation\b(?!-)[^>]*-->/', $markup, $matches);
foreach ($matches[0] as $opening) {
    if (!str_contains($opening, '"ref":"' . WordPressSitePlan::NAVIGATION_TOKEN_PREFIX)) {
        throw new RuntimeException('Every emitted navigation block must reference a saved navigation entity: ' . $opening);
    }
}
$menus = array_filter($plan['menus'], static fn(array $menu): bool => str_contains((string) ($menu['block_markup'] ?? ''), 'mailto:hello@example.com'));
if (1 !== count($menus) || 4 !== substr_count((string) current($menus)['block_markup'], 'wp:navigation-link')) {
    throw new RuntimeException('The frame navigation is saved once with its four links.');
}

echo "navigation-shell-frame-references: ok\n";
