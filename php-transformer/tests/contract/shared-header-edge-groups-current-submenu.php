<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route, after a fixed cart link that every route repeats.
// Three routes give their header a route-specific id, so their source headers
// are not equal to the others'. The rest share one source header, including
// routes under a submenu item: there the source marks that item current, and
// a rule paints the current label, so each route's own compiled copy carries
// its route state. Source equality still proves one header. The pages keep no
// header part of their own: every template frames each page with the shared
// header and footer.
$files = array('style.css' => 'header{line-height:1}.floating-cart{position:fixed;right:0}.submenu{display:none}.menu-item--active>button{font-weight:700}[aria-current] .submenu-label{color:red}');
$routes = array(
    'index.html' => array('/', 'site-header-home'),
    'about/index.html' => array('/about/', 'site-header-about'),
    'contact/index.html' => array('/contact/', 'site-header-contact'),
    'team-a/index.html' => array('/team-a/', 'header'),
    'team-b/index.html' => array('/team-b/', 'header'),
    'donate/index.html' => array('/donate/', 'header'),
    'news/one/index.html' => array('/news/one/', 'header'),
    'news/two/index.html' => array('/news/two/', 'header'),
    'events/one/index.html' => array('/events/one/', 'header'),
    'events/two/index.html' => array('/events/two/', 'header'),
);
foreach ($routes as $source => [$path, $id]) {
    $section = str_starts_with($path, '/news/') ? '/news/' : (str_starts_with($path, '/events/') ? '/events/' : null);
    $link = static fn(string $href): string => '<a href="' . $href . '"' . ($href === $path || $href === $section ? ' aria-current="page"' : '') . '>';
    $child = static fn(string $href, string $label): string => '<div class="submenu-item">' . $link($href) . '<span class="submenu-label">' . $label . '</span></a></div>';
    $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div class="site-wrapper"><div class="floating-cart"><a href="/cart/" class="cart-link"><span class="cart-count">0</span></a></div>'
        . '<header id="' . $id . '"><a href="/" class="logo">Site</a><nav><div class="menu-item">' . $link('/about/') . 'About</a></div>'
        . '<div class="menu-item">' . $link('/contact/') . 'Contact</a></div>'
        . '<div class="menu-item menu-item--parent' . (null !== $section ? ' menu-item--active' : '') . '"><button aria-expanded="false" aria-controls="media">Media</button>'
        . '<div class="submenu" id="media">' . $child('/news/', 'News') . $child('/events/', 'Events') . '</div></div></nav></header>'
        . '<main id="main"><h1>Page ' . $source . '</h1><p>Body of ' . $source . '</p></main>'
        . '<footer><p>Footer</p><a href="/contact/">Contact us</a></footer></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Every route shares one header part, got: ' . implode(', ', array_column($headers, 'slug')));
$assert(1 === count($footers), 'Every route shares one footer part, got: ' . implode(', ', array_column($footers, 'slug')));
$header = $headers[0]['slug'];
$footer = $footers[0]['slug'];
$templates = ThemeTemplates::rendered($plan);
$assert(isset($templates['page']), 'The plan renders a page template.');
foreach ($templates as $template => $markup) {
    $assert(str_contains($markup, 'wp:template-part {"slug":"' . $header . '"'), $template . ' references the shared header.');
    $assert(str_contains($markup, 'wp:template-part {"slug":"' . $footer . '"'), $template . ' references the shared footer.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'wp:template-part'), $page['source_path'] . ' keeps no template part in post content.');
    $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
}
$shell = str_replace('\\u002d', '-', $headers[0]['canonical_block_markup'] . implode('', array_column($plan['menus'], 'block_markup')));
foreach (array('blocks-engine-current-navigation-item', 'menu-item--active') as $state) {
    $assert(!str_contains($shell, $state), "The shared header carries no route-current state ({$state}).");
}

echo "shared-header-edge-groups-current-submenu contract passed\n";
