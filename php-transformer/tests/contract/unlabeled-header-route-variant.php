<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A header that is a plain div, found by its place and its menu, gets its own
// part on the routes where it differs. A route's own menu is not the header.
$menu = static fn (array $names): string => '<ul class="menu">' . implode('', array_map(static fn (string $name): string => '<li><a href="/' . strtolower($name) . '.html">' . $name . '</a></li>', $names)) . '</ul>';
$site = array('Index', 'About', 'Contact');
$routes = array_fill_keys(array('index', 'about', 'contact'), '<p>Harbour Lights</p>' . $menu($site))
    + array_fill_keys(array('menu', 'book'), '<p>Harbour Lights</p>' . $menu(array_merge($site, array('Menu', 'Book'))))
    + array('club' => '<p>Rowing club</p>' . $menu(array('Boats', 'Races', 'Crew')));
$files = array();
foreach ($routes as $name => $header) {
    $files[$name . '.html'] = '<html><head><title>' . $name . '</title><style>.masthead{background:#eee;padding:20px}.menu{display:flex;gap:20px}</style></head><body><div class="frame"><div class="masthead">' . $header . '</div><div class="body"><p>Words of the ' . $name . ' page.</p></div></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$headers = array_column(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']), 'canonical_block_markup', 'slug');
$used = array();
foreach ($plan['pages'] as $page) {
    preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)","area":"header"/', $page['canonical_block_markup'], $references);
    $used[basename($page['source_path'], '.html')] = $references[1];
    if ('club.html' !== basename($page['source_path']) && str_contains($page['canonical_block_markup'], 'Harbour Lights')) {
        throw new RuntimeException($page['source_path'] . ' keeps the header in its content.');
    }
}
if (2 !== count($headers) || 1 !== count($used['menu']) || $used['menu'] !== $used['book'] || $used['menu'] === $used['index'] || $used['index'] !== $used['about']) {
    throw new RuntimeException('Routes with the longer menu share one header part of their own: ' . json_encode($used));
}
if (array() !== $used['club']) {
    throw new RuntimeException('A menu that shares nothing with the site header stays in its page.');
}
if (!str_contains($headers[$used['menu'][0]], '<header')) {
    throw new RuntimeException('The route part is a header element, as the shared one is.');
}
echo "unlabeled-header-route-variant: passed\n";
