<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// The home page links its own sections in place and leaves out its own nav
// item; the inner page links back to them. The bare privacy route casts no
// vote, so the two shelled routes tie (#8746). The home copy cannot render on
// other routes, so the inner route, whose links already leave the page,
// supplies the site header and footer for every template. The home footer
// becomes its own route variant part; the home header differs from the site
// header only in its menu, so it stays route content as any navigation-only
// difference does.
$chrome = static fn(string $home, array $nav): string => '<header class="site-header"><a class="brand" href="' . $home . '">Kuru</a><nav>' . implode('', array_map(static fn(string $href, string $label): string => '<a href="' . $href . '">' . $label . '</a>', array_keys($nav), $nav)) . '</nav></header>';
$footer = static fn(string $home): string => '<footer class="site-footer"><p>Natural cosmetics.</p><a href="' . $home . '">Inicio</a><a href="https://example.org/ig">Instagram</a></footer>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $chrome('#top', array('catalogo.html' => 'Catálogo', '#quienes' => 'Quiénes somos')) . '<main><h1>Home</h1><section id="quienes"><p>About us.</p></section></main>' . $footer('#inicio'),
    'catalogo.html' => $chrome('index.html', array('index.html' => 'Inicio', 'catalogo.html' => 'Catálogo', 'index.html#quienes' => 'Quiénes somos')) . '<main><h1>Catalog</h1></main>' . $footer('index.html'),
    'aviso.html' => '<main><h1>Privacy</h1><p>Legal text.</p></main>',
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$templates = ThemeTemplates::rendered($plan);
foreach (array('header', 'footer') as $area) {
    $parts = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']), null, 'slug');
    $assert(array('catalogo.html') === array_keys($parts[$area]['provenance']['sources'] ?? array()), "The inner route's {$area} becomes the theme's {$area} part.", array_keys($parts));
    $assert(str_contains($templates['404'], '"slug":"' . $area . '"') && str_contains($templates['page'] ?? '', '"slug":"' . $area . '"') && !str_contains($templates['front-page'] ?? '', '"slug":"' . $area . '"'), "Generic templates render the site {$area}; the home page renders only its own.");
    $assert(!preg_match('/"slug":"' . $area . '(?:-[^"]*)?"/', $templates['page-aviso'] ?? ''), "The bare route renders without a {$area} part.");
}
$variant = 'footer-' . substr(hash('sha256', 'index.html'), 0, 12);
$footers = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area']), null, 'slug');
$assert(array('index.html') === array_keys($footers[$variant]['provenance']['sources'] ?? array()) && str_contains($templates['front-page'] ?? '', '"slug":"' . $variant . '"'), 'The home footer is its own route variant part.', array_keys($footers));
foreach ($plan['pages'] as $page) $assert(('index.html' === $page['source_path']) === str_contains($page['canonical_block_markup'], '"tagName":"header"') && !str_contains($page['canonical_block_markup'], '"tagName":"footer"'), "{$page['source_path']} keeps only the home header in content.");

// Chrome that differs in anything but internal link targets is not one
// design: the entry footer wins the tie, as for two routes alone (#8068), and
// the inner footer renders as that route's own variant part.
$routeContent = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $chrome('#top', array('catalogo.html' => 'Catálogo')) . '<main><h1>Home</h1></main><footer class="site-footer"><p>© Kuru Home</p></footer>',
    'catalogo.html' => $chrome('index.html', array('index.html' => 'Inicio')) . '<main><h1>Catalog</h1></main><footer class="site-footer"><p>© Kuru Catalog</p></footer>',
    'aviso.html' => '<main><h1>Privacy</h1></main>',
)))->toArray()['source_reports']['wordpress_site_plan'];
$footers = array_column(array_filter($routeContent['template_parts'], static fn(array $part): bool => 'footer' === $part['area']), 'canonical_block_markup', 'slug');
$routeContentTemplates = ThemeTemplates::rendered($routeContent);
$catalogFooter = 'footer-' . substr(hash('sha256', 'catalogo.html'), 0, 12);
$assert(array('footer', $catalogFooter) === array_keys($footers) && str_contains($footers['footer'], 'Kuru Home') && str_contains($footers[$catalogFooter], 'Kuru Catalog') && str_contains($routeContentTemplates['page-catalogo'] ?? '', '"slug":"' . $catalogFooter . '"'), 'A footer whose text differs per route leaves the entry footer as the site footer and the inner footer as its route variant.');
foreach ($routeContent['pages'] as $page) $assert(!str_contains($page['canonical_block_markup'], '"tagName":"footer"'), "{$page['source_path']} keeps no footer in content.");

echo "native-template-shell-fallback: passed\n";
