<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route. Its menu has a parent item holding a submenu.
// On a submenu child's route the source marks the child link current and adds
// a state modifier to the parent item, beside the parent's own authored
// modifier. A rule paints the current child's label. Only that route state
// differs, so every route shares one header part and WordPress marks the
// current item at render time.
$files = array('style.css' => '.submenu{display:none}[aria-current] .submenu-label{color:red}');
foreach (array('index.html' => '/', 'about/index.html' => '/about/', 'news/index.html' => '/news/') as $source => $path) {
    $link = static fn(string $href): string => '<a href="' . $href . '"' . ($href === $path ? ' aria-current="page"' : '') . '>';
    $child = static fn(string $href, string $label): string => '<div class="submenu-item">' . $link($href) . '<span class="submenu-label">' . $label . '</span></a></div>';
    $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header><nav><div class="menu-item">' . $link('/about/') . 'About</a></div>'
        . '<div class="menu-item menu-item--parent' . ('/news/' === $path ? ' menu-item--active' : '') . '"><button aria-expanded="false" aria-controls="media">Media</button>'
        . '<div class="submenu" id="media">' . $child('/news/', 'News') . $child('/events/', 'Events') . '</div></div></nav></header>'
        . '<main><h1>Page ' . $source . '</h1></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Routes differing only in current submenu state share one header part, got: ' . implode(', ', array_column($headers, 'slug')));
$slug = $headers[0]['slug'];
// Block attributes escape `--` in class names.
$shell = str_replace('\\u002d', '-', $headers[0]['canonical_block_markup'] . implode('', array_column($plan['menus'], 'block_markup')));
$assert(str_contains($shell, 'menu-item--parent'), 'The shared header keeps the parent item\'s authored modifier.');
$templates = ThemeTemplates::rendered($plan);
foreach ($templates as $template => $markup) {
    $assert(str_contains($markup, 'wp:template-part {"slug":"' . $slug . '"'), $template . ' references the shared header.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
}
// The current item is not frozen into the shared chrome.
foreach (array('blocks-engine-current-navigation-item', '"current":true', 'menu-item--active') as $state) {
    $assert(!str_contains($shell, $state), "The shared header carries no route-current state ({$state}).");
}

echo "shared-header-current-submenu-parent contract passed\n";
