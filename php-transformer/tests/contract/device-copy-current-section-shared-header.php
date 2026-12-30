<?php
declare(strict_types=1);

/**
 * Every route is captured as one desktop device document, whose header holds a
 * mobile-only element with a device-suffixed id. The shell identity drops that
 * suffix. A submenu parent wears classes that do not name a state on its own
 * page and on its children's pages; it must still rest, so every route shares
 * one header and the shared menu marks the parent current where the source did.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if (!$condition) throw new RuntimeException($message . ('' === $detail ? '' : "\n" . substr($detail, 0, 3000)));
};

$css = '.x1a{list-style:none}.x7k>.b2c{background-color:#fed}.x7k>.b2c>.s3d>.l4e{color:#a00}.b2c{display:flex}.l4e{color:#222}.m5f{display:none}.x9q>.m5f{display:block}';
$routes = array('index.html' => 'Home', 'guides/index.html' => 'Guides', 'forest/index.html' => 'Forest', 'river/index.html' => 'River', 'about/index.html' => 'About', 'contact/index.html' => 'Contact');
// $extra adds a class to the About item, which rests on that route. $copies
// prints the header twice, for phones and for wider screens, with a third page in
// the submenu, and gives the home page a header of its own.
$compile = static function (array $routes, array $extra = array(), bool $copies = false) use ($css): array {
    $files = array('style.css' => $css);
    foreach ($routes as $path => $title) {
        $item = static function (string $label, string $class, string $after = '') use ($title, $path, $extra): string {
            $holds = 'Guides' === $label && in_array($title, array('Forest', 'River', 'Lake'), true);
            $class .= ($title === $label || $holds ? ' x7k' : '') . ($holds ? ' x9q' : '') . ('About' === $label ? ($extra[$path] ?? '') : '');
            $toggle = 'Guides' === $label ? '<button aria-expanded="' . ($holds ? 'true' : 'false') . '" aria-haspopup="true" aria-label="Guides"><svg viewBox="0 0 9 5"><path d="M0 0L4 4L8 0"></path></svg></button>' : '';
            return '<li' . ($title === $label ? ' aria-current="page"' : '') . ' class="' . $class . '"><div class="b2c"><span class="s3d"><a class="l4e" href="/' . ('Home' === $label ? '' : strtolower($label) . '/') . '">' . $label . '</a></span>' . $toggle . '</div>' . $after . '</li>';
        };
        $menu = $item('Home', 'x1a') . $item('Guides', 'x1a h6g', '<ul class="m5f">' . $item('Forest', 'x1a n8j') . $item('River', 'x1a n8j') . ($copies ? $item('Lake', 'x1a n8j') : '') . '</ul>') . $item('About', 'x1a') . $item('Contact', 'x1a');
        $header = '<header><p id="brand--data-blocks-engine-capture-mobile">Example Studio</p><nav aria-label="Site"><ul>' . $menu . '</ul></nav></header>';
        if ($copies) {
            $copy = '<p>Example Studio</p><form role="search" action="/"><input type="search" name="s" placeholder="Search"><button type="submit">Search</button></form><nav aria-label="Site"><ul>' . $menu . '</ul></nav></header>';
            $header = 'Home' === $title ? '<header><p>Welcome to Example Studio</p><nav><a href="/about/">About</a></nav></header>'
                : '<header id="top--data-blocks-engine-capture-mobile" data-blocks-engine-capture-device-only="mobile">' . $copy . '<header id="top" data-blocks-engine-capture-device-hide="mobile">' . $copy;
        }
        $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $header . '<main><h1>' . $title . '</h1><p>Body of ' . $title . '.</p></main><footer><p>Example Studio, Main Street</p></footer></div>'
            // A second page wrapper changes the search field's DOM path, and so its generated class.
            . ($copies && 'Terms' === $title ? '<div><p>Terms notice</p></div>' : '') . '</body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
// Source paths whose template renders the shared header, with no copy in content.
$sharing = static function (array $plan): array {
    $templates = ThemeTemplates::rendered($plan);
    $shared = array();
    foreach ($plan['pages'] as $page) {
        $template = $templates[$page['route_template'] ?? (!empty($page['entrypoint']) && isset($templates['front-page']) ? 'front-page' : 'page')] ?? '';
        if (str_contains($template, '"slug":"header"') && !str_contains($page['canonical_block_markup'], '<header') && !str_contains($page['canonical_block_markup'], '<!-- wp:navigation ')) $shared[] = $page['source_path'];
    }
    sort($shared);
    return $shared;
};
$all = array_keys($routes);
sort($all);

$plan = $compile($routes);
$assert($all === $sharing($plan), 'Every route shares the header, whichever item or section is served.', implode(', ', $sharing($plan)));
$assert(1 === count($plan['menus']), 'The routes share one menu.');
$menu = (string) $plan['menus'][0]['block_markup'];
$assert(1 === preg_match('/<!-- wp:navigation-submenu (\{.*?\}) -->/', $menu, $match), 'The shared menu keeps its submenu.');
$parent = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$classes = explode(' ', (string) $parent['className']);
$assert(array() === array_intersect(array('x7k', 'x9q'), $classes), 'The shared parent rests.', $match[1]);
$assert(array() === array_diff(array('x1a', 'h6g'), $classes), 'The parent keeps its own classes.', $match[1]);
$assert(true === ($parent['metadata']['blocksEngineCurrentSection'] ?? null), 'The parent records that it is current where its submenu holds the served item.', $match[1]);
$styles = implode("\n", array_column($plan['assets'], 'content'));
$assert(1 === preg_match('/current-menu-item[^{}]*\{[^}]*background-color:[^;}]*#fed/', $styles), 'The current item keeps its background.', $styles);
$assert(1 === preg_match('/(?:current-menu-item|aria-current)[^{}]*\{[^}]*color:[^;}]*#a00/', $styles), 'The current item keeps its colour.', $styles);

// The generated runtime marks the parent where it or its child is served, and
// calls only the parent's own route the current page.
$bootstrap = '';
foreach ($plan['writes'] as $write) if ('functions.php' === ($write['path'] ?? $write['target_path'] ?? '')) $bootstrap = (string) $write['payload']['data'];
$hook = strpos($bootstrap, "add_filter( 'render_block_core/navigation-submenu', static function");
$assert(false !== $hook, 'The theme registers the submenu current-state filter.');
$start = (int) strpos($bootstrap, 'static function', $hook);
$filter = eval('return ' . substr($bootstrap, $start, strpos($bootstrap, "\n}, 10, 2 );", $start) + 2 - $start) . ';');
function is_front_page(): bool { return false; }
function get_post_type(int $id): string { return 'page'; }
function get_page_uri(int $id): string { return $GLOBALS['served']; }
function get_permalink(int $id): string { return '/' . $GLOBALS['served'] . '/'; }
function get_queried_object_id(): int { return 7; }
function is_singular(): bool { return true; }
function apply_filters(string $hook, mixed $value): mixed { return $value; }
foreach (array('guides' => array(true, true), 'forest' => array(true, false), 'about' => array(false, false)) as $served => [$marked, $page]) {
    $GLOBALS['served'] = $served;
    $child = '<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content"' . ('forest' === $served ? ' aria-current="page"' : '') . ' href="/forest">Forest</a></li>';
    $out = $filter('<li class="wp-block-navigation-item wp-block-navigation-submenu"><div><a class="wp-block-navigation-item__content" href="/guides">Guides</a></div><ul class="wp-block-navigation__submenu-container">' . $child . '</ul></li>', array('attrs' => $parent));
    $assert($marked === (1 === preg_match('/^<li\b[^>]*\bcurrent-menu-item\b/', $out)), "The parent's current look while serving $served.", $out);
    $assert($page === str_contains(substr($out, 0, (int) strpos($out, '<ul')), 'aria-current="page"'), "The parent's link while serving $served.", $out);
}

// A class on an item that is not current is a different header.
$different = $sharing($compile($routes, array('forest/index.html' => ' promo')));
$assert(array_values(array_diff($all, array('forest/index.html'))) === $different, 'Only the route with a different header keeps its own.', implode(', ', $different));

// With a phone and a desktop copy, routes whose source header is identical once
// the served link rests are compiled as one group: one for the pages outside
// the submenu, one for its children. Both groups hold the same header, so
// neither the groups nor a route outside them (the submenu parent) may split it.
$routes += array('lake/index.html' => 'Lake', 'prices/index.html' => 'Prices', 'terms/index.html' => 'Terms');
$inner = array_values(array_diff(array_keys($routes), array('index.html')));
sort($inner);
$plan = $compile($routes, array(), true);
$assert($inner === $sharing($plan), 'Every inner route shares the two-copy header.', implode(', ', $sharing($plan)));
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'] && str_contains($part['canonical_block_markup'], 'id="top"')));
$assert(1 === count($headers), 'The two-copy header is one part.', implode(', ', array_column($headers, 'slug')));
$chrome = $headers[0]['canonical_block_markup'] . implode('', array_column($plan['menus'], 'block_markup'));
$assert(0 === preg_match('/\b(?:x7k|x9q)\b/', $chrome), 'The shared two-copy header rests.', $chrome);
// One route with a different header, then two that form a group of their own.
foreach (array(array('forest/index.html'), array('prices/index.html', 'terms/index.html')) as $own) {
    $different = $sharing($compile($routes, array_fill_keys($own, ' promo'), true));
    $assert(array_values(array_diff($inner, $own)) === $different, 'Only the routes with a different two-copy header keep their own: ' . implode(', ', $own), implode(', ', $different));
}

echo "device-copy-current-section-shared-header contract passed\n";
