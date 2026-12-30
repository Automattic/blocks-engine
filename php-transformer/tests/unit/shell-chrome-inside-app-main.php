<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// An app renders every route inside one `<main>` root: the site header, the
// page and the site footer are all its children. Header and footer menus mark
// the served page current. The product route adds a breadcrumb navigation
// between the two. The breadcrumb is page content; the footer menu is still
// the footer menu, so its items are compared with the other routes' copies and
// every route shares one header and one footer.
$menu = static function (string $current, string $class): string {
    $links = '';
    foreach (array('/index.html' => 'Home', '/about/index.html' => 'About', '/faq/index.html' => 'FAQ', '/shop/hat/index.html' => 'Shop') as $href => $label) {
        $links .= $href === $current ? '<a href="' . $href . '" class="' . $class . ' active" aria-current="page">' . $label . '</a>' : '<a href="' . $href . '" class="' . $class . '">' . $label . '</a>';
    }
    return $links;
};
$page = static function (string $path, string $title, string $body) use ($menu): string {
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><main>'
        . '<header class="site-bar"><a href="/index.html" class="logo">Example Hats</a><nav class="menu">' . $menu($path, 'menu-link') . '</nav></header>'
        . $body
        . '<footer class="site-foot"><p>Example Hats, Main Street 1</p><nav class="foot-menu">' . $menu($path, 'foot-link') . '</nav></footer>'
        . '</main></body></html>';
};
$files = array(
    array('path' => 'website/style.css', 'content' => '.menu-link,.foot-link{color:#333}.menu-link.active,.foot-link.active{color:#c40;text-decoration:underline}'),
    array('path' => 'website/index.html', 'content' => $page('/index.html', 'Home', '<section class="intro"><h1>Home</h1><p>Home copy.</p></section>')),
    array('path' => 'website/about/index.html', 'content' => $page('/about/index.html', 'About', '<section class="intro"><h1>About</h1><p>About copy.</p></section>')),
    array('path' => 'website/faq/index.html', 'content' => $page('/faq/index.html', 'FAQ', '<article class="faq"><h1>FAQ</h1><p>Answers.</p></article>')),
    array('path' => 'website/shop/hat/index.html', 'content' => $page('/shop/hat/index.html', 'Hat', '<nav class="crumbs" aria-label="Breadcrumb"><a href="/index.html">Home</a><a href="/shop/hat/index.html">Hat</a></nav><section class="product"><h1>Hat</h1><p>A hat.</p></section>')),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

foreach (array('header' => 'site-bar', 'footer' => 'site-foot') as $area => $class) {
    $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']));
    $assert(array($area) === array_column($parts, 'slug'), 'one shared ' . $area . ' part, got: ' . implode(', ', array_column($parts, 'slug')));
    $sources = array_keys($parts[0]['provenance']['sources'] ?? array());
    sort($sources);
    $assert(array('website/about/index.html', 'website/faq/index.html', 'website/index.html', 'website/shop/hat/index.html') === $sources, 'the ' . $area . ' part serves every route, got: ' . implode(', ', $sources));
    foreach ($plan['pages'] as $row) {
        $assert(!str_contains($row['canonical_block_markup'], $class), $row['slug'] . ': page content does not carry the ' . $area);
    }
}
$hat = current(array_filter($plan['pages'], static fn(array $row): bool => 'website/shop/hat/index.html' === $row['source_path']));
$assert(is_array($hat) && str_contains($hat['canonical_block_markup'], 'crumbs'), 'the breadcrumb stays page content');
echo "shell-chrome-inside-app-main: ok\n";
