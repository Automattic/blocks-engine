<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellCandidateDiscovery;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ShellExtraction;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$runCases = require dirname(__DIR__) . '/Support/shared-shell-cases.php';
$cases = array();

// Shared source identity must retain evidence observed only on a non-entry
// route even when the entry route seeds the site's shell identity.
$evidence = htmlspecialchars((string) json_encode(array('attributes' => array('data-motion-enter' => array('before' => null, 'after' => 'done')))), ENT_QUOTES);
$files = array();
foreach (array('index.html', 'about.html', 'team.html') as $i => $path) {
    $capture = 0 === $i ? '' : ' data-motion-enter="done" data-blocks-engine-capture-viewport-entrance="' . $evidence . '"';
    $files[$path] = '<html><head><title>Route ' . $i . '</title><style>main + footer p{padding:23px;color:#123456}</style><script>document.querySelectorAll("[data-blocks-engine-capture-viewport-entrance]").forEach(function(el){var c=JSON.parse(el.getAttribute("data-blocks-engine-capture-viewport-entrance"));el.setAttribute("data-motion-enter",c.attributes["data-motion-enter"].after);});</script></head><body><main><h1>Route ' . $i . '</h1></main><footer><div' . $capture . '><p>Contact us</p></div></footer></body></html>';
}

$cases += array(
    'footer keeps non-entry capture evidence' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $parts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === $part['area']));
            if (1 !== count($parts)) throw new RuntimeException('Expected one shared footer.');
            $markup = $parts[0]['canonical_block_markup'];
            if (!str_contains($markup, 'data-motion-enter="done"') || !str_contains($markup, 'data-blocks-engine-capture-viewport-entrance')) throw new RuntimeException('Non-entry capture evidence was lost.');
            foreach ($plan['pages'] as $page) {
                if (str_contains($page['canonical_block_markup'], '<footer')) throw new RuntimeException('Shared footer remained page-owned.');
            }
        },
    ),
);

// Equal source landmarks can compile differently in the full route context.
// An isolated artifact proves identity, but must not replace contextual classes.
$landmark = static fn(string $class): string => '<!-- wp:group {"tagName":"footer","className":"' . $class . '"} --><footer class="wp-block-group ' . $class . '"><!-- wp:paragraph --><p>Contact us</p><!-- /wp:paragraph --></footer><!-- /wp:group -->';
$pages = array();
foreach (array('home.html', 'about.html') as $i => $path) {
    $markup = $landmark('route-context-' . $i);
    $pages[] = array('source_path' => $path, 'canonical_block_markup' => $markup, 'shell_candidates' => array(array('area' => 'footer', 'markup' => $markup, 'identity_markup' => $markup)));
}
$artifacts = array(array('area' => 'footer', 'canonical_block_markup' => $landmark('isolated-context'), 'placement' => array('equal_source_identity' => true, 'source_paths' => array_column($pages, 'source_path'))));

$cases += array(
    'equal source identity preserves route-compiled presentation' => array(
        array($pages, $artifacts),
        static function (array $input, Closure $assert): void {
            [$pages, $artifacts] = $input;
            $result = (new ShellExtraction(new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks('', '', array(), array(), null, array(), array())))->withSourceSharedShellIdentity($pages, $artifacts);
            foreach ($result as $i => $page) {
                $candidate = $page['shell_candidates'][0];
                if (!str_contains($candidate['template_part_markup'], 'route-context-' . $i) || str_contains($candidate['template_part_markup'], 'isolated-context')) throw new RuntimeException('Source identity must not overwrite route-compiled presentation.');
            }
            if ($result[0]['shell_candidates'][0]['identity_markup'] !== $result[1]['shell_candidates'][0]['identity_markup']) throw new RuntimeException('Equal source shells must still compare equal.');
        },
        'compile' => false,
    ),
);

// One source header compiles differently per route context, and each copy
// anchors a runtime binding (a cart count). The isolated artifact proves the
// copies are one shell: they must compare equal, so the header is extracted as
// one shared part rather than split into route variants. The bound compiled
// payload itself stays untouched for the binding hoist.
$landmark = static fn(string $class): string => '<!-- wp:group {"tagName":"header","className":"' . $class . '"} --><header class="wp-block-group ' . $class . '"><!-- wp:paragraph --><p><a href="/cart">Cart (0)</a></p><!-- /wp:paragraph --></header><!-- /wp:group -->';
$pages = array(); $declarations = array();
foreach (array('home.html', 'product.html') as $i => $path) {
    $markup = $landmark('route-context-' . $i);
    $pages[] = array('source_path' => $path, 'canonical_block_markup' => $markup, 'shell_candidates' => array(array('area' => 'header', 'markup' => $markup, 'identity_markup' => $markup, 'template_part_markup' => $markup, 'offset' => 0, 'length' => strlen($markup))));
    $index = new BlockMarkupIndex($markup);
    foreach ($index->ranges() as $blockIndex => $range) {
        $block = substr($markup, $range['offset'], $range['length']);
        if (!str_starts_with($block, '<!-- wp:paragraph')) continue;
        $declarations[] = array('type' => 'commerce', 'payload' => array('entities' => array(array('kind' => 'cart_count', 'bindings' => array(array('source_path' => $path, 'search_block_markup' => $block, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $blockIndex, 'offset' => $range['offset'], 'length' => $range['length'])))))));
    }
}
$artifacts = array(array('area' => 'header', 'canonical_block_markup' => $landmark('isolated-context'), 'placement' => array('equal_source_identity' => true, 'source_paths' => array_column($pages, 'source_path'))));

$cases += array(
    'bound source identity preserves the exact payload' => array(
        array($pages, $artifacts, $declarations),
        static function (array $input, Closure $assert): void {
            [$pages, $artifacts, $declarations] = $input;
            if (2 !== count($declarations)) throw new RuntimeException('Fixture must bind one block per route.');
            $result = (new ShellExtraction(new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks('', '', array(), array(), null, array(), array())))->withSourceSharedShellIdentity($pages, $artifacts, $declarations);
            if ($result[0]['shell_candidates'][0]['identity_markup'] !== $result[1]['shell_candidates'][0]['identity_markup']) throw new RuntimeException('Runtime-bound equal source shells must compare equal.');
            foreach ($result as $i => $page) {
                $candidate = $page['shell_candidates'][0];
                if ($candidate['markup'] !== $pages[$i]['shell_candidates'][0]['markup'] || $candidate['template_part_markup'] !== $pages[$i]['shell_candidates'][0]['template_part_markup']) throw new RuntimeException('A runtime-bound shell must keep the compiled payload its binding addresses.');
            }
        },
        'compile' => false,
    ),
);

/**
 * Site builders stamp every element id of a document with that document's
 * instance (`comp-m1_r_comp-k3m` on one route, `comp-m1_r_comp-q7v` on the
 * next) and repeat it as a class token. Such headers are one design: they
 * share one header part. The entry route's header also links to one of its
 * own sections; that per-route anchor item gets a route variant of the part,
 * so every template references a header part and no route is excluded.
 */
$css = '<style>.site-header{display:flex;gap:1rem}.menu{display:flex;gap:2rem}.menu a{color:#333}</style>';
$page = static function (string $stamp, string $title, bool $anchor, string $workLabel = 'Work') use ($css): string {
    $id = static fn (string $element): string => 'comp-' . $element . '_r_comp-' . $stamp;
    $item = static fn (string $element, string $href, string $label): string => '<li id="' . $id($element) . '" class="item ' . $id($element) . '"><a href="' . $href . '">' . $label . '</a></li>';
    return '<!doctype html><html lang="en"><head><title>' . $title . '</title>' . $css . '</head><body>'
        . '<header class="site-header" id="' . $id('h1') . '"><a class="brand" href="/">Studio</a><nav class="menu" id="' . $id('n1') . '"><ul>'
        . $item('m1', '/', 'Home') . $item('m2', '/work', $workLabel) . $item('m3', '/about', 'About') . ($anchor ? $item('m4', '#contact', 'Contact') : '')
        . '</ul></nav></header><main><h1>' . $title . '</h1><p>' . $title . ' copy.</p>'
        . ($anchor ? '<section id="contact"><h2>Contact</h2><p>Write to us.</p></section>' : '')
        . '</main><footer class="site-footer"><p>Studio footer</p></footer></body></html>';
};
$headerDiagnostic = static fn (array $plan): ?array => array_values(array_filter($plan['diagnostics'], static fn (array $d): bool => 'wordpress_site_plan_shell_extracted' === $d['code'] && 'header' === $d['area']))[0] ?? null;

$cases += array(
    'generated IDs and entry-only section link' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $page('k3m', 'Home', true),
            'work/index.html' => $page('q7v', 'Work', false),
            'about/index.html' => $page('x9d', 'About', false),
            'journal/index.html' => $page('z2w', 'Journal', false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($headerDiagnostic): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $extracted = $headerDiagnostic($plan);
            $assert(null !== $extracted && 3 === $extracted['page_count'], 'Headers differing only by document-generated ids share one part: ' . json_encode(array_column($plan['diagnostics'], 'code')));
            $assert(array() === $extracted['exclusions'], 'No route is excluded from the header shell: ' . json_encode($extracted['exclusions']));
            $headers = array_column(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']), null, 'slug');
            $assert(isset($headers['header']) && 2 === count($headers), 'The shared header and one route variant exist: ' . json_encode(array_keys($headers)));
            foreach ($plan['templates'] as $template) {
                preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)","area":"header"/', $template['canonical_block_markup'], $refs);
                $assert(1 === count($refs[1]) && isset($headers[$refs[1][0]]), 'Template ' . $template['slug'] . ' references exactly one header part: ' . json_encode($refs[1]));
                if ('front-page' !== $template['slug']) $assert('header' === $refs[1][0], 'Template ' . $template['slug'] . ' references the shared header.');
            }
            foreach ($plan['pages'] as $document) {
                $assert(!str_contains($document['canonical_block_markup'], 'Studio</a>'), $document['source_path'] . ' keeps no header copy of its own.');
            }
            $menus = array_column($plan['menus'], 'block_markup', 'token');
            $menuOf = static fn (string $slug): string => preg_match('/navigation:([\w-]+)/', $headers[$slug]['canonical_block_markup'], $ref) ? ($menus[$ref[1]] ?? '') : '';
            $variant = (string) array_key_last(array_diff_key($headers, array('header' => true)));
            $assert(str_contains($menuOf($variant), '"url":"#contact"'), 'The entry route variant keeps its in-page anchor item.');
            $assert(!str_contains($menuOf('header'), 'Contact'), 'The shared header does not gain the entry route anchor item.');
        },
    ),

    'generated IDs cannot merge different link copy' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $page('k3m', 'Home', false),
            'work/index.html' => $page('q7v', 'Work', false),
            'about/index.html' => $page('x9d', 'About', false, 'Projects'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $relabeled = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $shared = array_values(array_filter($relabeled['template_parts'], static fn (array $part): bool => 'header' === $part['slug']))[0] ?? array();
            $sources = array_keys($shared['provenance']['sources'] ?? array());
            sort($sources);
            $assert(array('index.html', 'work/index.html') === $sources && !str_contains((string) $shared['canonical_block_markup'], 'Projects'), 'A relabeled header stays out of the shared part: ' . json_encode($sources));
            // It is still that route's site header, so it becomes the route's own part.
            $relabeledVariant = array_values(array_filter($relabeled['template_parts'], static fn (array $part): bool => 'header' === $part['area'] && array('about/index.html') === ($part['placement']['source_paths'] ?? null)))[0] ?? null;
            $assert(null !== $relabeledVariant, 'The relabeled header is the route\'s own header variant part.');
        },
    ),
);

// Shared shell extraction scans each page's landmarks once per distinct
// markup and area, not again for every cluster, area and type-population
// recursion (#7642). Pages and posts share a footer; posts carry their own
// header, so the header resolves per post type through recursive extraction.
$site = static function (int $count): array {
    $nav = '<nav><ul><li><a href="/">Home</a></li><li><a href="/about-1/">About</a></li><li><a href="/news/">News</a></li></ul></nav>';
    $pageHeader = '<header class="site-header"><a href="/">Example Site</a>' . $nav . '</header>';
    $postHeader = '<header class="news-header"><a href="/news/">Example News</a>' . $nav . '</header>';
    $footer = '<footer class="site-footer"><p>Example Site, 1 Main Street</p><p>All rights reserved.</p></footer>';
    $document = static fn(string $title, string $header, string $main): string => '<html><head><title>' . $title . '</title></head><body><div class="wrap">' . $header . '<main>' . $main . '</main>' . $footer . '</div></body></html>';
    $files = array('index.html' => $document('Home', $pageHeader, '<h1>Home</h1><p>Welcome to the example site.</p>'));
    $listing = '';
    for ($i = 1; $i <= $count; ++$i) {
        $files["about-{$i}/index.html"] = $document("About {$i}", $pageHeader, "<h1>About {$i}</h1><p>Page {$i} describes the example site.</p>");
        $date = sprintf('2024-03-%02d', $i);
        $listing .= '<article class="post"><h2><a href="/news/post-' . $i . '/">Post ' . $i . '</a></h2><time datetime="' . $date . '">' . $date . '</time><p>Summary ' . $i . '.</p></article>';
    }
    $files['news/index.html'] = $document('News', $pageHeader, '<h1>News</h1>' . $listing);
    for ($i = 1; $i <= intdiv($count, 2); ++$i) {
        $date = sprintf('2024-03-%02d', $i);
        $files["news/post-{$i}/index.html"] = $document("Post {$i}", $postHeader, '<article class="post"><h1>Post ' . $i . '</h1><time datetime="' . $date . 'T00:00:00Z">' . $date . '</time><p>' . str_repeat("Post {$i} body text. ", 8) . '</p></article>');
    }
    return $files;
};

$scanPlan = static function (TransformerResult $result, Closure $assert, array $input): array {
    $assert(method_exists(ShellCandidateDiscovery::class, 'landmarkScans'), 'Shell candidate discovery exposes its landmark scan count.');
    $compiled = $result->toArray();
    $before = ShellCandidateDiscovery::landmarkScans();
    $plan = (new WordPressSitePlan())->fromCompilerResult($compiled);
    $scans = ShellCandidateDiscovery::landmarkScans() - $before;
    $pages = count($input['files']);
    // Two areas per page; recursion and clusters do not increase the per-page bound.
    $assert($scans <= 2 * 7 * $pages, 'Landmark scans grow with pages × areas.', array('pages' => $pages, 'scans' => $scans));
    return $plan;
};

$cases += array(
    'landmark scan bound and type partition on 12-route seed' => array(
        array('entrypoint' => 'index.html', 'files' => $site(12)),
        static function (TransformerResult $result, Closure $assert, array $input) use ($scanPlan): void {
            $plan = $scanPlan($result, $assert, $input);
            $posts = array_column(array_filter($plan['pages'], static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)), 'source_path');
            $assert(6 === count($posts), 'The dated news entries are planned as posts.', array_column($plan['pages'], 'post_type', 'source_path'));
            $owners = array();
            foreach ($plan['template_parts'] ?? array() as $part) {
                $text = $part['canonical_block_markup'];
                $owner = str_contains($text, 'All rights reserved.') ? 'footer' : (str_contains($text, 'Example News') ? 'post header' : (str_contains($text, 'Example Site') ? 'page header' : $part['slug']));
                $owners[$owner] = $part['placement']['source_paths'] ?? array();
            }
            ksort($owners);
            $assert(array('footer', 'page header', 'post header') === array_keys($owners), 'The type partition yields a page header, a post header and one shared footer.', array_keys($owners));
            $assert(count($plan['pages']) === count($owners['footer']) && $posts === $owners['post header'] && array() === array_intersect($posts, $owners['page header']), 'Each header part serves its own post type; the footer serves every route.', $owners);
            foreach ($plan['pages'] as $page) {
                $markup = (string) $page['canonical_block_markup'];
                $assert(!str_contains($markup, 'Example Site</a>') && !str_contains($markup, 'Example News</a>') && !str_contains($markup, 'All rights reserved.'), "{$page['source_path']}: shared chrome leaves the route.");
            }
        },
    ),

    'explicit parts reuse each page\'s landmark scan' => array(
        array('entrypoint' => 'index.html', 'files' => $site(6) + array_merge(...array_map(
            static fn(int $i): array => array("parts/header-{$i}.html" => '<header class="site-header"><a href="/">Other Site ' . $i . '</a></header>', "parts/footer-{$i}.html" => '<footer class="site-footer"><p>Other Site ' . $i . '</p></footer>'),
            range(1, 20)
        ))),
        static function (TransformerResult $result, Closure $assert): void {
            $before = ShellCandidateDiscovery::landmarkScans();
            $plan = (new WordPressSitePlan())->fromCompilerResult($result->toArray());
            $scans = ShellCandidateDiscovery::landmarkScans() - $before;
            $pages = count($plan['pages']);
            $unbound = count(array_filter($plan['template_parts'], static fn(array $part): bool => 'unbound' === ($part['placement']['kind'] ?? null)));
            $assert(40 === $unbound, 'Every unmatched explicit part is compared and stays unbound.', $unbound);
            // 40 parts over every page would add 40 scans per page.
            $assert($scans <= 2 * 8 * $pages, 'Landmark scans do not grow with the number of explicit parts.', array('pages' => $pages, 'scans' => $scans));
        },
    ),

    'landmark scan bound on 24-route seed' => array(
        array('entrypoint' => 'index.html', 'files' => $site(24)),
        static function (TransformerResult $result, Closure $assert, array $input) use ($scanPlan): void {
            $scanPlan($result, $assert, $input);
        },
    ),
);

$menuCurrentArtifact = static function (array $fixture): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $current) {
        $link = static fn(string $label, string $url): string => '<li' . ('WB5Q35' === $fixture['current'] ? ' class="' . $fixture['base'] . ($current === $label ? ' ' . $fixture['current'] : '') . '"' : '') . '><a class="' . $fixture['base'] . ($current === $label ? ' ' . $fixture['current'] . '" aria-current="page' : '') . '" href="' . $url . '">' . $label . '</a>' . '</li>';
        $files[$path] = '<!doctype html><html><head><title>' . $current . '</title><style>.menu{display:flex;gap:16px;list-style:none}.' . explode(' ', $fixture['base'])[0] . '{color:#07658b}' . $fixture['selector'] . '{color:#c00;font-weight:700}.eP1KVV{padding:2px}.x0UOau{margin:1px}.wixui-dropdown-menu__item{text-decoration:none}.dd{list-style:none;padding:8px}</style></head><body><header class="top"><nav class="main"><ul class="menu">'
            . $link('Home', '/') . $link('Pages', '#') . '</ul></nav><div class="dropbox"><nav class="sub"><ul class="dd">'
            . $link('About', '/about/') . $link('Contact', '/contact/') . '</ul></nav></div></header><main><h1>' . $current . '</h1><p>Content for ' . $current . '.</p></main></body></html>';
    }
    if ('data-selected' === $fixture['current']) {
        $files = array('assets/site.css' => '.menu{display:flex;gap:16px;list-style:none}.it{border-radius:var(--r,0);padding:4px}.it[data-selected]{border-radius:var(--rs,6px);background:#eef}.lbl{color:#000}[data-selected] .lbl,.lbl[data-selected]{color:#1a6aff}');
        foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $current) {
            $link = static function (string $label, string $url, bool $main) use ($current): string {
                $selected = $current === $label;
                $marker = $selected ? ' data-selected="true"' : '';
                return '<li>' . ($main ? '<div class="it"' . $marker . '>' : '')
                    . '<a' . ($main ? '' : ' class="dl"') . ' href="' . $url . '"' . ($selected ? ' aria-current="page"' : '') . '><span class="lbl"' . ($main ? '' : $marker) . '>' . $label . '</span></a>' . ($main ? '</div>' : '') . '</li>';
            };
            $files[$path] = '<!doctype html><html><head><title>' . $current . '</title><link rel="stylesheet" href="/assets/site.css"></head><body><header class="top"><nav class="main"><ul class="menu">'
                . $link('Home', '/', true) . $link('About', '/about/', true) . '</ul></nav><nav class="sub"><ul class="menu">'
                . $link('About', '/about/', false) . $link('Contact', '/contact/', false) . '</ul></nav></header><main><h1>' . $current . '</h1></main></body></html>';
        }
    }
    if (isset($fixture['pseudo'])) {
        $files = array('assets/site.css' => '.menu{display:flex;list-style:none}.lbl{position:relative}.lbl' . $fixture['pseudo'] . '{content:"";display:none}' . $fixture['selector'] . $fixture['pseudo'] . '{display:block}');
        foreach (array('index.html' => 'Home', 'services/index.html' => 'Services', 'services/a/index.html' => 'Service A', 'services/b/index.html' => 'Service B') as $path => $current) {
            $selected = 'Services' === $current;
            $marker = 'data-selected' === $fixture['current'] ? ($selected ? ' data-selected="true"' : '') : '';
            $parent = '<div class="item' . ($selected && '' === $marker ? ' is-current' : '') . '"' . $marker . '><a href="/services/"' . ($selected ? ' aria-current="page"' : '') . '><div class="lbl">Services</div></a></div>';
            $children = '';
            foreach (array('a' => 'Service A', 'b' => 'Service B') as $slug => $label) $children .= '<li><a href="/services/' . $slug . '/"' . ($current === $label ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
            $files[$path] = '<!doctype html><html><head><title>' . $current . '</title><link rel="stylesheet" href="/assets/site.css"></head><body><header><nav><ul class="menu"><li>' . $parent . '<div><ul>' . $children . '</ul></div></li></ul></nav></header><main><h1>' . $current . '</h1></main><footer>Footer</footer></body></html>';
        }
    }
    return array('entrypoint' => 'index.html', 'files' => $files);
};

$checkMenuCurrent = static function (TransformerResult $result, Closure $assert, array $fixture, array $files): void {
    $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert(1 === count($headers), 'All routes share one header: ' . $fixture['selector']);
    $headerMarkup = $headers[0]['canonical_block_markup'];
    $assert(!str_contains($headerMarkup, $fixture['current']), 'Captured current classes must not pin the shared header to one route.');
    if ('WB5Q35' === $fixture['current']) {
        $menuMarkup = implode('', array_column($plan['menus'], 'block_markup'));
        $assert(!str_contains($menuMarkup, $fixture['current']), 'Shared menus do not retain the captured current class.');
        preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/?-->/s', $menuMarkup, $links);
        $assert(array() !== $links[1], 'The multi-class anchors lower to navigation-link blocks.');
        foreach ($links[1] as $attributes) {
            $attrs = json_decode($attributes, true, 512, JSON_THROW_ON_ERROR);
            foreach (explode(' ', $fixture['base']) as $class) {
                $assert(in_array($class, explode(' ', $attrs['className'] ?? ''), true), 'Authored anchor classes stay on the block className: ' . $class);
            }
        }
    }
    $sources = array_keys($headers[0]['provenance']['sources']);
    sort($sources);
    $expected = array_values(array_filter(array_keys($files), static fn(string $path): bool => str_ends_with($path, '.html')));
    sort($expected);
    $assert($expected === $sources, 'The shared part covers every source route.');
    foreach ($plan['pages'] as $page) {
        $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' must not retain an inline header.');
    }
    foreach ($plan['templates'] as $template) {
        $assert(str_contains($template['canonical_block_markup'], '"slug":"' . $headers[0]['slug'] . '"'), 'Every template uses the shared header.');
    }
    $css = implode('\n', array_column($plan['assets'], 'content'));
    preg_match_all('/([^{}]+)\{([^{}]+)\}/', $css, $rules, PREG_SET_ORDER);
    if (isset($fixture['pseudo'])) {
        $selected = array();
        foreach ($rules as [, $selector, $declarations]) {
            if ('display:block' !== trim($declarations, ';') || !str_contains($selector, 'blocks-engine-navigation-')) continue;
            $assert(str_contains($selector, $fixture['pseudo']), 'Selected generated content retains its pseudo-element.');
            $assert(str_contains($selector, '[aria-current="page"]') || str_contains($selector, '.current-menu-item'), 'Selected pseudo paint requires a runtime current item: ' . $selector);
            $assert(str_contains($selector, '.wp-block-navigation-item__label'), 'Selected pseudo paint addresses the native label.');
            $assert(!str_contains($selector, ':nth-child('), 'Selected pseudo paint is not frozen to a captured position.');
            $selected[] = $selector;
        }
        $assert(array() !== $selected, 'Selected pseudo-element paint survives extraction.');
        $menus = implode('', array_column($plan['menus'], 'block_markup'));
        $assert(str_contains($menus, 'navigation-submenu') && str_contains($menus, 'lbl'), 'The submenu parent retains its authored label wrapper.');
        preg_match('/blocks-engine-navigation-instance-[a-f0-9]+-\d+/', $headerMarkup, $instance);
        $assert(isset($instance[0]), 'The shared menu has a stable runtime instance.');
        preg_match_all('/\.((?:be-r-)[a-f0-9]+)/', implode('', $selected), $rootClasses);
        foreach (array('/', '/services/', '/services/a/', '/services/b/') as $route) {
            $dom = new DOMDocument();
            $dom->loadHTML('<html class="' . implode(' ', array_unique($rootClasses[1])) . '"><body><nav class="wp-block-navigation ' . $instance[0] . '"><ul class="wp-block-navigation__container"><li class="wp-block-navigation-item wp-block-navigation-submenu' . ('/services/' === $route ? ' current-menu-item' : '') . '"><a class="wp-block-navigation-item__content"' . ('/services/' === $route ? ' aria-current="page"' : '') . '><span class="wp-block-navigation-item__label"><span id="label" class="lbl">Services</span></span></a></li></ul></nav></body></html>');
            $applies = false;
            foreach ($selected as $selectorList) foreach (CssStylesheetTransformer::splitSelectorList($selectorList) ?? array() as $selector) {
                $host = CssSelectorMatcher::pseudoElementHost($selector);
                $assert(null !== $host, 'Selected rule has a matchable pseudo-element host.');
                $match = CssSelectorMatcher::matches($dom->getElementById('label'), $host['parsed']);
                $assert($match['supported'], 'Runtime selected host is supported by the matcher.');
                $applies = $applies || $match['matches'];
            }
            $assert(('/services/' === $route) === $applies, 'Selected pseudo paint follows the current Services label, not its resting copy: ' . $route);
        }
        return;
    }
    $currentSelectors = '';
    $selectedColor = ''; $selectedRadius = '';
    foreach ($rules as [, $selector, $declarations]) {
        if ('data-selected' === $fixture['current']) {
            if (!str_contains($declarations, '#1a6aff') && !str_contains($declarations, '--rs')) continue;
        } elseif (!str_contains($declarations, '#c00') || !str_contains($declarations, 'font-weight:700')) continue;
        // Retained authored rules may coexist with their runtime projection.
        if (!str_contains($selector, 'blocks-engine-navigation-')) continue;
        $assert(str_contains($selector, '[aria-current="page"]') || str_contains($selector, '.current-menu-item'), 'Current paint follows the runtime current item, not its captured position: ' . $selector);
        $assert(!str_contains($selector, ':nth-child('), 'Current paint is not pinned to Home or a dropdown position.');
        $currentSelectors .= $selector;
        if (str_contains($declarations, '#1a6aff')) $selectedColor .= $selector;
        if (str_contains($declarations, '--rs')) $selectedRadius .= $selector;
    }
    $assert('' !== $currentSelectors, 'The current color and weight survive extraction.');
    if ('data-selected' === $fixture['current']) {
        $menus = implode('', array_column($plan['menus'], 'block_markup'));
        $assert(!str_contains($menus, '--rs') && !str_contains($menus, '#1a6aff'), 'Selected paint is not frozen into menu attributes.');
        $assert(!str_contains($menus, '\\u003cspan'), 'Uniform navigation labels are lifted.');
        $assert(str_contains($currentSelectors, '.sub'), 'Lifted submenu labels restore runtime current paint.');
        $assert(str_contains($currentSelectors, 'blocks-engine-navigation-instance-'), 'The main menu restores runtime current paint even on Contact.');
        $assert(str_contains($selectedRadius, '[aria-current="page"]'), 'Selected radius follows the runtime current item.');
        $assert(str_contains($selectedColor, '.sub') && str_contains($selectedColor, 'blocks-engine-navigation-instance-'), 'Selected label color follows the current item in both menus.');
        return;
    }
    preg_match_all('/blocks-engine-navigation-instance-[a-f0-9]+-\d+/', $headers[0]['canonical_block_markup'], $instances);
    $assert(2 === count(array_unique($instances[0])), 'The header retains both menus.');
    foreach (array_unique($instances[0]) as $instance) {
        $assert(str_contains($currentSelectors, '.' . $instance), 'Both menus restore current paint, including the menu without a current item on the entry route.');
    }
};

foreach (array(
    'after pseudo with selected attribute' => array('pseudo' => ':after', 'base' => 'item', 'current' => 'data-selected', 'selector' => '.item[data-selected] .lbl'),
    'after pseudo with current class' => array('pseudo' => ':after', 'base' => 'item', 'current' => 'is-current', 'selector' => '.item.is-current .lbl'),
    'before pseudo with selected attribute' => array('pseudo' => '::before', 'base' => 'item', 'current' => 'data-selected', 'selector' => '.item[data-selected] .lbl'),
    'before pseudo with current class' => array('pseudo' => '::before', 'base' => 'item', 'current' => 'is-current', 'selector' => '.item.is-current .lbl'),
    'selected border radius' => array('base' => 'it', 'current' => 'data-selected', 'selector' => '[data-selected]'),
    'selected anchor paint' => array('base' => 'item', 'current' => 'is-sel', 'selector' => '.item.is-sel'),
    'multi-class current item' => array('base' => 'ptLEUT eP1KVV x0UOau wixui-dropdown-menu__item', 'current' => 'WB5Q35', 'selector' => '.ptLEUT.WB5Q35,.ptLEUT[data-preview=selected]'),
) as $name => $fixture) {
    $cases[$name] = array(
        $menuCurrentArtifact($fixture),
        static fn (TransformerResult $result, Closure $assert, array $input) => $checkMenuCurrent($result, $assert, $fixture, $input['files']),
    );
}

// Both pages share the footer, so it compiles once as a shared shell. Their
// headers differ by the current item, so each page projects its own menu rule.
// Core prints a submenu's class on its item and its container, so the menu
// rule must stay narrowed to the item in the stylesheet every page loads.
$page = file_get_contents(dirname(__DIR__) . '/fixtures/shared-shell-page-owned-rule.html');
$second = str_replace(array('menu-item current', '<li class="menu-item"><a href="/two/">'), array('menu-item', '<li class="menu-item current"><a href="/two/">'), $page);
if ( $second === $page ) {
    throw new RuntimeException('fixture lost its current item');
}

$cases += array(
    'page-owned navigation CSS only targets the item' => array(
        array(
            'entrypoint' => 'index.html',
            'files'      => array(
                'index.html'     => $page,
                'two/index.html' => $second,
                'style.css'      => file_get_contents(dirname(__DIR__) . '/fixtures/shared-shell-page-owned-rule.css'),
            ),
        ),
        static function (TransformerResult $result, Closure $assert): void {
            $compiled = $result->toArray();

            $css = '';
            foreach ( $compiled['assets'] as $file ) {
                if ( 'css' === ($file['kind'] ?? null) ) {
                    $css .= (string) ($file['content'] ?? '');
                }
            }
            if ( ! str_contains($css, '.site-nav .wp-block-navigation-item.menu-item{position:relative}') ) {
                throw new RuntimeException('menu rule was not projected to the navigation item');
            }
            if ( str_contains($css, '.site-nav .menu-item{position:relative}') ) {
                throw new RuntimeException('shared shell leaked the unprojected menu rule onto submenu containers');
            }
        },
    ),
);

$document = static function (string $title, string $type, string $chrome = 'Store'): string {
    $head = match ($type) {
        'product' => '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => $title, 'offers' => array('@type' => 'Offer', 'price' => '20.00', 'priceCurrency' => 'USD'))) . '</script>',
        'post' => '<meta property="og:type" content="article"><meta property="article:published_time" content="2024-03-01T00:00:00Z">',
        default => '',
    };
    $purchase = 'product' === $type ? '<img src="shirt.png" alt="' . $title . '"><p>$20.00</p><button type="button">Add to Cart</button>' : '';
    return '<html><head><title>' . $title . '</title>' . $head . '</head><body><div class="site">'
        . '<header><p>' . $chrome . ' header</p></header><main class="' . ('product' === $type ? 'product-detail' : 'content') . '"><article><h1>' . $title . '</h1>' . $purchase . '<p>' . str_repeat($title . ' description. ', 20) . '</p></article></main>'
        . '<footer><p>' . $chrome . ' footer</p></footer></div></body></html>';
};

$postTypeArtifact = static function (string $case, array $types) use ($document): array {
    $files = array();
    foreach ($types as $slug => $type) $files[$slug . '.html'] = array('content' => $document($slug, $type, 'post' === $type && 'posts' !== $case ? 'Blog' : 'Store'), 'metadata' => array('post_type' => $type));
    if (in_array($case, array('product-shell', 'shared-shell'), true)) {
        foreach ($types as $slug => $type) $files[$slug . '.html']['content'] = str_replace(array('<div class="site">', '</div></body>'), array('<p>Before chrome</p>', '<p>After chrome</p></body>'), $document($slug, $type, 'product-shell' === $case ? ('product' === $type ? 'Shop' : 'Store') : ('post' === $type ? 'Blog' : 'Store')));
    }
    if ('override-products' === $case) {
        foreach ($types as $slug => $type) if ('news' !== $slug) $files[$slug . '.html']['content'] = file_get_contents(dirname(__DIR__) . '/fixtures/shared-override-templates/' . $slug . '.html');
    }
    return array('entrypoint' => array_key_first($files), 'files' => $files);
};

$checkPostTypes = static function (TransformerResult $result, Closure $assert, string $case, array $types): void {
    $view = $result->toWordPressSitePlanView();
    $plan = $view['wordpress_site_plan'];
    $templates = array_column($plan['templates'], null, 'slug');
    foreach ($plan['pages'] as $page) {
        $slug = $page['slug'];
        $assert($types[pathinfo($page['source_path'], PATHINFO_FILENAME)] === $page['post_type'], "$case: $slug retains its post type");
        if (!empty($page['entrypoint']) || ('override-products' === $case && 'post' === $page['post_type'])) continue;
        $templateSlug = $page['metadata']['post_meta']['_wp_page_template'] ?? $page['route_template'] ?? (isset($templates['single-' . $page['post_type'] . '-' . $slug]) ? 'single-' . $page['post_type'] . '-' . $slug : ('page' === $page['post_type'] ? 'page' : 'single'));
        if ('product' === $page['post_type'] && !in_array($case, array('product-shell', 'shared-shell'), true)) {
            $assert(str_starts_with($templateSlug, 'single-product-'), "$case: product uses a route or shared product override");
            if ('shared-products' === $case) $assert(str_starts_with($templateSlug, 'single-product-shared-'), 'equivalent product frames share a product override');
        }
        $markup = $templates[$templateSlug]['canonical_block_markup'] ?? '';
        foreach (array('header', 'footer') as $area) {
            $parts = array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']);
            $assert((bool) array_filter($parts, static fn(array $part): bool => str_contains($markup, '"slug":"' . $part['slug'] . '"')), "$case: $templateSlug receives $area");
        }
    }
    if ('posts' === $case) $assert('single' === $templateSlug, 'post-only chrome keeps single placement');
    if ('product-shell' === $case) {
        foreach ($plan['template_parts'] as $part) {
            if (str_contains($part['canonical_block_markup'], 'Shop') && 'shared_shell' === $part['placement']['kind']) $assert(in_array('single', $part['placement']['template_slugs'] ?? array(), true), 'product-only shell uses the single slot: ' . json_encode($part['placement']));
        }
    }
};

// The distinct post chrome also exercises the type-partitioned shared-shell path.
foreach (array(
    'shared-shell' => array('index' => 'page', 'about' => 'page', 'shirt' => 'product', 'news' => 'post'),
    'product-shell' => array('index' => 'page', 'about' => 'page', 'shirt' => 'product', 'hat' => 'product'),
    'mixed' => array('index' => 'page', 'about' => 'page', 'shirt' => 'product'),
    'partitioned' => array('index' => 'page', 'about' => 'page', 'shirt' => 'product', 'news' => 'post'),
    'shared-products' => array('index' => 'page', 'about' => 'page', 'shirt' => 'product', 'hat' => 'product'),
    'posts' => array('first' => 'post', 'second' => 'post'),
    'override-products' => array('index' => 'page', 'a' => 'page', 'b' => 'page', 'c' => 'product', 'd' => 'product', 'e' => 'page', 'news' => 'post'),
) as $case => $types) {
    $cases['post types: ' . $case] = array(
        $postTypeArtifact($case, $types),
        static fn (TransformerResult $result, Closure $assert) => $checkPostTypes($result, $assert, $case, $types),
    );
}

/**
 * A section's descendant routes (/shop/audio/ under /shop/) mark the section
 * link current in the source, though the link does not name the route. The
 * navigation runtime marks that longest-ancestor item current on the served
 * route, so the section state is route state like an exact current item: the
 * routes share one header part instead of each descendant keeping its own.
 */
$css = '<style>:root{--muted:#777;--fg:#111;--primary:#c60}a{color:inherit;text-decoration:inherit}.nav{display:flex;gap:2rem;color:var(--muted)}@media (hover:hover){.link:hover{color:var(--fg)}}.text-primary{color:var(--primary)}</style>';
$page = static function (string $current, string $body) use ($css): string {
    $link = static fn (string $key, string $href, string $label): string => '<a class="link' . ($key === $current ? ' text-primary" aria-current="page' : '') . '" href="' . $href . '">' . $label . '</a>';
    return '<!doctype html><html lang="en"><head><title>' . $body . '</title>' . $css . '</head><body><header class="site-header"><div class="bar"><a class="brand" href="/">Atelier</a><nav class="nav">'
        . $link('shop', '/shop', 'Shop') . $link('about', '/about', 'About') . $link('help', '/help', 'Help')
        . '</nav><a class="cart" href="/cart">Cart <span class="text-primary">(0)</span></a></div></header><main><h1>' . $body . '</h1><p>' . $body . ' copy for this route.</p></main>'
        . '<footer class="site-footer"><p>Atelier footer</p></footer></body></html>';
};
$files = array(
    'index.html' => $page('', 'Home'),
    'shop/index.html' => $page('shop', 'Shop'),
    'shop/audio/index.html' => $page('shop', 'Audio'),
    'shop/care/index.html' => $page('shop', 'Care'),
    'about/index.html' => $page('about', 'About'),
    'help/index.html' => $page('help', 'Help'),
);

$cases += array(
    'descendant routes do not freeze section current state' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];

            $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
            $assert(1 === count($headers), 'Section descendants share the one header part: ' . json_encode(array_column($headers, 'slug')));
            foreach ($plan['templates'] as $template) {
                if (!str_contains($template['canonical_block_markup'], '"area":"header"')) continue;
                $assert(str_contains($template['canonical_block_markup'], '"slug":"' . $headers[0]['slug'] . '"'), 'Template ' . $template['slug'] . ' renders the shared header.');
            }
            foreach ($plan['pages'] as $document) {
                $assert(!str_contains($document['canonical_block_markup'], 'wp:navigation'), 'Route ' . $document['source_path'] . ' keeps no header copy of its own.');
            }
            $menus = implode('', array_column($plan['menus'], 'block_markup')) . $headers[0]['canonical_block_markup'];
            preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $menus, $links);
            $assert(array() !== $links[1], 'The shared header renders its menu items.');
            foreach ($links[1] as $json) $assert(!str_contains((string) (json_decode($json, true)['className'] ?? ''), 'text-primary'), 'The shared header does not freeze a route\'s section state: ' . $json);
        },
    ),
);

/**
 * A shared header is compiled under only the ancestor context its routes
 * share, so its support states the route-free value of the chrome. A route
 * whose own <body> class selects another value publishes that value under the
 * same selector. The route's support must load after the shared baseline, or
 * the baseline overrides it at equal specificity: a home route styled by
 * `.home-route header nav a{font-size:13px}` rendered its menu at the 11px
 * every other route uses.
 */
$page = static fn(string $title, string $bodyClass): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head>'
    . '<body class="' . $bodyClass . '"><header><a class="brand" href="/">Brand</a><nav>'
    . '<a href="/">Home</a><a href="/about.html">About</a><a href="/shop.html">Shop</a>'
    . '</nav></header><main><h1>' . $title . '</h1><p>Body copy for ' . $title . '.</p></main></body></html>';
$css = 'header{display:flex;justify-content:space-between}header nav{display:flex;gap:24px}header nav a{font-size:11px;color:#222222;text-decoration:none}'
    . '.home-route header nav a{font-size:13px}@media(max-width:900px){.home-route header nav a{font-size:11px}}';

/** Unconditional menu item font sizes a route loads, in delivery order. */
$menuFontSizes = static function (array $plan, string $route): array {
    $sizes = array();
    foreach ( $plan['assets'] ?? array() as $asset ) {
        if ( 'css' !== ($asset['kind'] ?? null) || 'after-author' !== ($asset['stylesheet_placement'] ?? null) || ! is_string($asset['content'] ?? null) ) continue;
        $owners = array_column($asset['scopes'] ?? array(), 'source_path');
        if ( ! in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true) && ! in_array($route, $owners, true) ) continue;
        $depth = 0;
        preg_match_all('/@[^{;]*\{|\}|([^{}@]+)\{([^{}]*)\}/', $asset['content'], $tokens, PREG_SET_ORDER);
        foreach ( $tokens as $token ) {
            if ( '@' === $token[0][0] ) { ++$depth; continue; }
            if ( '}' === $token[0] ) { --$depth; continue; }
            if ( 0 === $depth && 1 === preg_match('/^\s*\.wp-block-navigation\.[\w-]+ \.wp-block-navigation-item__content\s*$/', $token[1])
                && 1 === preg_match('/font-size:(?:var\([^,]+,)?([0-9.]+px)/', $token[2], $size) ) {
                $sizes[] = $size[1];
            }
        }
    }
    return $sizes;
};

$cases += array(
    'route menu CSS refines shared baseline in delivery order' => array(
        array( 'entrypoint' => 'index.html', 'files' => array(
            'index.html' => $page('Home', 'home-route'),
            'about.html' => $page('About', 'editorial-route'),
            'shop.html'  => $page('Shop', 'editorial-route'),
            'site.css'   => $css,
        ) ),
        static function (TransformerResult $result, Closure $assert) use ($menuFontSizes): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'] ?? array();

            $assert(array() !== ($plan['template_parts'] ?? array()), 'the routes share one header part');
            $home = $menuFontSizes($plan, 'index.html');
            $assert('13px' === end($home), 'the home route menu resolves to its route-selected size', json_encode($home));
            $about = $menuFontSizes($plan, 'about.html');
            $assert(array() !== $about && '11px' === end($about) && ! in_array('13px', $about, true), 'other routes keep the shared size and never load the home route value', json_encode($about));
        },
    ),
);

// A pass can rewrite a page and its candidates together and leave the recorded
// range behind. The route still takes the header whose menu another route opened.
$opened = str_replace(array('tagName":"footer', '<footer', '</footer>'), array('tagName":"header', '<header', '</header>'), $landmark('opened-menu'));
$resting = str_replace('opened-menu', 'at-rest', $opened);
$rest = '<!-- wp:paragraph --><p>Page copy</p><!-- /wp:paragraph -->';
$ranged = array();
foreach (array('opened.html' => array($opened, 0), 'current.html' => array($resting, 0), 'stale.html' => array($resting, 16)) as $path => [$markup, $drift]) {
    $ranged[] = array('source_path' => $path, 'canonical_block_markup' => $markup . $rest, 'shell_candidates' => array(array('area' => 'header', 'markup' => $markup, 'identity_markup' => $markup, 'template_part_markup' => $markup, 'offset' => 0, 'length' => strlen($markup) - $drift)));
}
$openedArtifact = array('area' => 'header', 'canonical_block_markup' => $opened, 'placement' => array('equal_source_identity' => true, 'source_paths' => array_column($ranged, 'source_path'), 'evidence_source_path' => 'opened.html', 'resting_source_paths' => array('current.html', 'stale.html')));

$cases += array(
    'a stale header range still takes the opened menu' => array(
        array($ranged, array($openedArtifact)),
        static function (array $input, Closure $assert) use ($opened, $rest): void {
            [$pages, $artifacts] = $input;
            $result = (new ShellExtraction(new \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteLinks('', '', array(), array(), null, array(), array())))->withSourceSharedShellIdentity($pages, $artifacts);
            foreach ($result as $page) {
                if ($opened . $rest !== $page['canonical_block_markup']) throw new RuntimeException($page['source_path'] . ' must carry the header that opens its menu: ' . $page['canonical_block_markup']);
            }
        },
        'compile' => false,
    ),
);

$runCases($cases);
echo "shared-shell-reduction: ok\n";
