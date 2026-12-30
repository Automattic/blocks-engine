<?php
declare(strict_types=1);

/**
 * Client routers (React Router's NavLink, for one) often mark the current
 * menu item only through utility classes: no aria-current and no
 * active/current token. The link targeting the compiled document is then the
 * only current signal. Without it, each page's header differs by one item's
 * classes, the header never becomes a shared template part, and an owner has
 * to edit the menu on every page.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RestingNavigation;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$largeMenu = '<nav><a href="#destination" aria-current="page" class="active">Target</a>' . str_repeat('<a href="/archive">Archive</a>', 4096) . '</nav>';
$assert($largeMenu === RouteStateProjector::normalize($largeMenu), 'oversized menus keep their authored link state');

$projector = new RouteStateProjector();
$stacking = '<main><div class="layer" style="z-index:10">Back</div><div style="z-index:20">Front</div></main>';
$file = array('path' => 'index.html', 'kind' => 'html', 'content' => $stacking);
$jit = (string) ini_get('pcre.jit');
try {
    foreach (array('0', '1') as $setting) {
        ini_set('pcre.jit', $setting);
        $marked = $projector->project(array($file))['files'][0]['content'];
        $assert(str_contains($marked, 'class="be-stacking-order-1 layer"') && str_contains($marked, 'class="be-stacking-order-2"'), 'Complete sibling tags retain their relative stacking ranks.');
    }
} finally {
    ini_set('pcre.jit', $jit);
}

$css = '<style>.nav{display:flex;gap:2rem}.link{color:#fff}.link:hover{color:#e8501c}.is-on{color:#e8501c}</style>';
$header = static fn (string $current): string => '<header><nav class="nav">'
    . '<a class="link' . ('about' === $current ? ' is-on' : '') . '" href="' . ('about' === $current ? '/about/index.html' : '/about/index.html') . '">About</a>'
    . '<a class="link' . ('books' === $current ? ' is-on' : '') . '" href="/books/index.html">Books</a>'
    . '<a class="link' . ('contact' === $current ? ' is-on' : '') . '" href="/contact/index.html">Contact</a>'
    . '</nav></header><main><p>Body</p></main>';
$compile = static fn (string $current, string $source): string => (string) (( new HtmlTransformer() )->transform($css . $header($current), array( 'source' => $source ))->toArray()['serialized_blocks'] ?? '');
$currentLabels = static function (string $markup): array {
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $markup, $m);
    $labels = array();
    foreach ( $m[1] as $json ) {
        $attrs = json_decode($json, true);
        if ( str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-current-navigation-item') ) $labels[] = strip_tags((string) $attrs['label']);
    }
    return $labels;
};

$about = $compile('about', 'website/about/index.html');
$books = $compile('books', 'website/books/index.html');
$assert(array( 'About' ) === $currentLabels($about), 'a site-rooted link to the compiled document is the current item', json_encode($currentLabels($about)));
$assert(array( 'Books' ) === $currentLabels($books), 'each page marks its own link', json_encode($currentLabels($books)));
$assert(array() === $currentLabels($compile('about', 'website/index.html')), 'a nested page link is not current on the entry page');
$assert(array() === $currentLabels($compile('about', 'fixture:about')), 'a source without an artifact path never infers current state');

$relative = (string) (( new HtmlTransformer() )->transform('<header><nav><a href="../">Home</a><a href="../books/">Books</a></nav></header>', array( 'source' => 'website/books/index.html' ))->toArray()['serialized_blocks'] ?? '');
$assert(array( 'Books' ) === $currentLabels($relative), 'a relative directory href resolves to its index document', json_encode($currentLabels($relative)));

$identity = new ReflectionMethod(ChromeIdentity::class, 'markup');
$part = new ReflectionMethod(RestingNavigation::class, 'markup');
$headerOf = static function (string $markup): string {
    $start = strpos($markup, '<!-- wp:navigation ');
    return substr($markup, $start, strpos($markup, '<!-- /wp:navigation -->') + strlen('<!-- /wp:navigation -->') - $start);
};
$assert($identity->invoke(null, $headerOf($about)) === $identity->invoke(null, $headerOf($books)), 'headers that differ only by the routed current item share one identity');
$aboutPart = (string) $part->invoke(null, $headerOf($about));
$booksPart = (string) $part->invoke(null, $headerOf($books));
$assert(! str_contains($aboutPart, 'is-on') && ! str_contains($booksPart, 'is-on'), 'the shared part does not freeze one page\'s selected classes', $aboutPart);

// The resting peer is the most common item. A current item keeps classes
// another item rests in; a class only the current item drops is route state.
foreach (array(
    'own classes beside wider peers' => static fn (string $label, bool $current): string => in_array($label, array( 'Servers', 'Storage' ), true) ? 'wide item' : 'item',
    'a class the current item drops' => static fn (string $label, bool $current): string => $current ? 'link' : 'link inactive',
) as $case => $class) {
    $identities = array();
    foreach (array( 'index' => '/', 'contact/index' => '/contact/', 'policies/index' => null ) as $path => $served) {
        $items = '';
        foreach (array( 'Home' => '/', 'Servers' => '/servers/', 'Storage' => '/storage/', 'Contact' => '/contact/' ) as $label => $href) $items .= '<li class="' . $class($label, $href === $served) . '"><a href="' . $href . '">' . $label . '</a></li>';
        $identities[] = $identity->invoke(null, $headerOf((string) (( new HtmlTransformer() )->transform('<header><nav><ul>' . $items . '</ul></nav></header><main><p>Body</p></main>', array( 'source' => 'website/' . $path . '.html' ))->toArray()['serialized_blocks'] ?? '')));
    }
    $assert(1 === count(array_unique($identities)), 'every route shares one menu identity: ' . $case, implode("\n", array_unique($identities)));
}

// A menu of cards holds two looks: an image link and a styled button. The card
// of the served route rests as its sibling cards do, button and image alike,
// also where the capture gave every element its own counterpart class.
foreach (array( 'desktop' => false, 'paired device copy' => true ) as $case => $paired) {
    $cards = static function (string $served) use ($paired): string {
        $markup = '';
        foreach (array( '/fuel', '/liquor', '/grocery' ) as $card => $url) {
            foreach (array( array( 'Card', 'card-link', null ), array( 'Text', 'card-link', null ), array( 'Read more', 'btn btn-primary', array( 'typography' => array( 'fontWeight' => '700' ) ) ) ) as $position => [ $label, $class, $style ]) {
                $attrs = array( 'label' => $label, 'url' => $url, 'className' => $class . ($paired ? ' data-blocks-engine-capture-responsive-counterpart-' . substr(md5($card . '-' . $position), 0, 12) : '') . ($url === $served ? ' blocks-engine-current-navigation-item' : '') );
                if (null !== $style) $attrs['style'] = $style;
                $markup .= '<!-- wp:navigation-link ' . json_encode($attrs) . ' /-->';
            }
        }
        return '<!-- wp:navigation {"className":"menu"} -->' . $markup . '<!-- /wp:navigation -->';
    };
    $identities = array_map(static fn (string $served): string => ChromeIdentity::markup($cards($served)), array( '/about', '/fuel', '/liquor', '/grocery' ));
    $assert(1 === count(array_unique($identities)), 'a served card rests as its sibling cards: ' . $case, implode("\n", array_unique($identities)));
    $assert(3 === substr_count(RestingNavigation::markup($cards('/liquor')), '"fontWeight":"700"'), 'the shared part keeps the served card\'s button type: ' . $case);
}

// Exercise the emitted runtime, including the importer seam for non-page
// documents. The native page route deliberately disagrees with the filter.
// The source has a submenu, so the submenu item pass is emitted too.
$artifact = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<header><nav><ul><li><a href="/">Home</a></li><li><a href="/accessories/">Accessories</a><ul><li><a href="/accessories/hats/">Hats</a></li></ul></li></ul></nav></header><main>Home</main>'),
))->toArray();
$bootstrap = '';
foreach ($artifact['source_reports']['wordpress_site_plan']['writes'] as $write) {
    if ('functions.php' === ($write['target_path'] ?? null)) $bootstrap = $write['payload']['data'];
}
$runtime = array();
foreach (array('navigation-link', 'navigation-submenu', 'navigation') as $name) {
    $registration = strpos($bootstrap, "add_filter( 'render_block_core/$name',");
    if (false === $registration) {
        // Trunk has no container pass; keep exercising its existing item pass
        // so the regression fails on behavior rather than closure discovery.
        $runtime[$name] = static fn(string $content): string => $content;
        continue;
    }
    $start = strpos($bootstrap, 'static function ( string $content', $registration);
    $end = strpos($bootstrap, "\n}, 10, ", $start);
    eval('$runtime[$name] = ' . substr($bootstrap, $start, $end + 2 - $start) . ';');
}
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 42; }
function is_front_page(): bool { return false; }
function get_post_type(int $id): string { global $navigationPostType; return $navigationPostType; }
function get_page_uri(int $id): string { return 'unrelated-page'; }
function get_permalink(int $id): string { global $navigationPermalink; return $navigationPermalink; }
function get_post_meta(int $id, string $key, bool $single): string { global $navigationIdentity; return '_blocks_engine_reconciliation_identity' === $key ? (string) $navigationIdentity : ''; }
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
    global $navigationServed, $navigationFilterCalls;
    if ('blocks_engine_served_route' !== $hook) return $value;
    $navigationFilterCalls[] = array($value, $args[0]);
    return false === $navigationServed ? $value : $navigationServed;
}
$links = array('/', '/accessories/', '/about/');
foreach (array(
    array('/accessories/p/sticker', $links, '/accessories/', true),
    array('/accessories', $links, '/accessories/', false),
    array('/accessoriesx/p/a', $links, null, false),
    array('/a/b/c', array('/a/', '/a/b/'), '/a/b/', true),
    array('/a/b', array('/a/', '/a/b/'), '/a/b/', false),
    array('/unlinked', array('/'), null, false),
    array(null, $links, null, false),
    // Section links on a one-page site target part of the page, not the page.
    array('/', array('/', '/#about', '/#contact'), '/', false),
    array('/about', array('/#about', '/about/#team'), null, false),
    // A link to the document's own permalink is current even when the served
    // route names its source route (an imported product's breadcrumb).
    array('/accessories/sticker', array('/', '/accessories/', '/product/sticker/'), '/product/sticker/', false),
    array(null, array('/', '/product/sticker/'), '/product/sticker/', false),
    // A plain permalink (/?page_id=42) is not the site root.
    array('/day-1', array('/', '/day-13'), null, false, 'https://example.test/?page_id=42'),
) as $row) {
    [$navigationServed, $urls, $expected, $ancestor, $navigationPermalink] = $row + array(4 => 'https://example.test/product/sticker/');
    foreach (array('product', 'page') as $navigationPostType) {
        foreach (array('navigation-link', 'navigation-submenu') as $itemType) {
            $navigationFilterCalls = array();
            $content = '<ul class="wp-block-navigation__container">';
            foreach ($urls as $url) {
                $item = '<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="' . $url . '">Link</a></li>';
                $content .= $runtime[$itemType]($item, array('attrs' => array('url' => $url)));
            }
            $content = $runtime['navigation']($content . '</ul>');
            preg_match_all('/<a\\b[^>]*aria-current="page"[^>]*>/', $content, $currentAnchors);
            $actual = array();
            foreach ($currentAnchors[0] as $anchor) {
                preg_match('/href="([^"]*)"/', $anchor, $href);
                $actual[] = $href[1];
            }
            $assert($actual === (null === $expected ? array() : array($expected)), 'generated navigation chooses exact or longest section: ' . var_export($navigationServed, true), $content);
            $assert($ancestor === str_contains($content, 'current-menu-ancestor'), 'only ancestry gets the ancestor class', $content);
            $assert(array() !== $navigationFilterCalls && array_reduce($navigationFilterCalls, static fn(bool $valid, array $call): bool => $valid && $call === array('page' === $navigationPostType ? '/unrelated-page' : null, 42), true), 'served-route filter receives the computed route and document');
        }
    }
}

// A router marks a section link current on every post under it. The plan
// types those documents as posts, and their served route is the planned
// route, so the recorded current sources mark the link on each post.
$nav = static fn(bool $news): string => '<header><nav><a href="/index.html">Home</a><a href="/news/index.html"' . ($news ? ' aria-current="page" class="active"' : '') . '>News</a><a href="/about/index.html">About</a></nav></header>';
$post = static fn(string $title, string $date): string => '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . '"></head><body>' . $nav(true) . '<main><article><h1>' . $title . '</h1><time datetime="' . $date . '">' . $date . '</time><p>' . str_repeat($title . ' body text. ', 30) . '</p></article></main></body></html>';
$sectionArtifact = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><body>' . $nav(false) . '<main><h1>Home</h1></main></body></html>',
    'news/index.html' => '<html><body>' . $nav(true) . '<main><h1>News</h1><p><a href="/news/first/index.html">First</a> <a href="/news/second/index.html">Second</a></p></main></body></html>',
    'about/index.html' => '<html><body>' . $nav(false) . '<main><h1>About</h1></main></body></html>',
    'news/first/index.html' => $post('First', '2026-03-01T00:00:00Z'),
    'news/second/index.html' => $post('Second', '2026-02-01T00:00:00Z'),
)))->toArray();
$sectionBootstrap = '';
foreach ($sectionArtifact['source_reports']['wordpress_site_plan']['writes'] as $write) {
    if ('functions.php' === ($write['target_path'] ?? null)) $sectionBootstrap = $write['payload']['data'];
}
$sectionPlan = (new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan())->fromCompilerResult($sectionArtifact);
$sectionPages = array_column($sectionPlan['pages'], null, 'source_path');
preg_match('/<!-- wp:navigation-link (\{[^>]*"label":"News"[^>]*\}) \/-->/', implode("\n", array_column($sectionPlan['menus'], 'block_markup')), $newsBlock);
$newsAttrs = json_decode($newsBlock[1] ?? '{}', true);
$registration = strpos($sectionBootstrap, "add_filter( 'render_block_core/navigation-link',");
$start = strpos($sectionBootstrap, 'static function ( string $content', (int) $registration);
eval('$sectionLink = ' . substr($sectionBootstrap, $start, strpos($sectionBootstrap, "\n}, 10, ", $start) + 2 - $start) . ';');
$assert('post' === ($sectionPages['news/first/index.html']['post_type'] ?? null), 'section posts are planned as posts');
$assert(is_array($newsAttrs['metadata']['blocksEngineCurrentSources'] ?? null), 'the section link records its current sources', json_encode($newsAttrs));
[$navigationServed, $navigationPostType, $navigationPermalink] = array(false, 'post', 'https://example.test/?p=42');
foreach (array('news/first/index.html' => true, 'news/second/index.html' => true, 'unplanned' => false) as $source => $expected) {
    $navigationIdentity = $sectionPages[$source]['reconciliation_identity'] ?? 'unplanned';
    $item = '<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="/news/">News</a></li>';
    $content = $sectionLink($item, array('attrs' => (array) $newsAttrs));
    $assert($expected === str_contains($content, 'aria-current="page"'), 'the section link is current on its planned posts only: ' . $source, $content);
}

if ( $failures > 0 ) {
    fwrite(STDERR, "route current navigation: {$failures} failed, {$passes} passed\n");
    exit(1);
}
echo "route current navigation: {$passes} passed\n";
