<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\SharedChromeCases;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DeadElementMarkers;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A utility shared with route copy must not strand the selected header
// control's instance-owned wrapper visibility in its originating stylesheet.
$document = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title>'
    . '<style>@layer utilities{.row{display:flex;gap:16px}.small{font-size:12px}@media(min-width:768px){.desktop-hidden{display:none}}}</style></head><body>'
    . '<header><nav><a href="index.html">Home</a><a href="about.html">About</a></nav><div class="row"><a href="cart.html">Cart</a><button class="desktop-hidden small">Menu</button></div></header>'
    . '<main><h1>' . $title . '</h1><p class="small">Content ' . $title . '</p></main></body></html>';

$cases['shared control wrapper visibility'] = array(
    'input' => array('files' => array(
        'index.html' => $document('Home'),
        'about.html' => $document('About'),
        'cart.html' => $document('Cart'),
    )),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $found = false;
        foreach ($plan['assets'] as $asset) {
            $css = (string) ($asset['content'] ?? '');
            if (!str_contains($css, ':only-child){display:none!important}')) continue;
            if (!str_ends_with((string) $asset['source_path'], '.shared-chrome')) {
                throw new RuntimeException('The shared control wrapper visibility must follow the header, despite its route-kept font-size utility.');
            }
            if (!str_contains($css, '@media(min-width:768px)')) throw new RuntimeException('The authored visibility breakpoint must survive.');
            $found = true;
        }
        if (!$found) throw new RuntimeException('Expected generated single-control wrapper visibility.');
    },
);

// One inline stylesheet appears under a different media on each page. Chrome
// is lifted once per media, and each lifted asset needs its own source identity.
$document = static fn(string $title, string $media): string => '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title>'
    . '<style media="' . $media . '">.site-header a{color:#fc0}</style></head><body>'
    . '<header class="site-header"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></main></body></html>';

$cases['inline projection source identity per media'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $document('Home', 'screen'),
            'about.html' => $document('About', 'all'),
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        WordPressSitePlan::assertValid($plan);

        // Materialization builds this from the plan and rejects shared source identities.
        new AssetReferenceCanonicalizer(array_map(static fn(array $asset): array => array('source_path' => (string) $asset['source_path'], 'token' => (string) $asset['token']), $plan['assets']));
        $sources = array_column($plan['assets'], 'source_path');
        $assert(count($sources) === count(array_unique($sources)), 'Every planned asset has a unique source identity.');
        $shared = array_values(array_filter($plan['assets'], static fn(array $asset): bool => str_contains((string) $asset['target_path'], '/shared-chrome-') && str_starts_with((string) ($asset['content'] ?? ''), '.site-header a{')));
        $assert(2 === count($shared), 'Each media condition keeps its own shared-chrome asset.');
        $assert(array('screen', 'all') === array_column($shared, 'media'), 'Shared-chrome assets keep their media conditions.');
        $assert(count($shared) === count(array_unique(array_column($shared, 'target_path'))), 'Shared-chrome assets keep distinct targets.');
        foreach ($shared as $asset) $assert(str_ends_with((string) $asset['source_path'], '.shared-chrome'), 'Shared-chrome source identities keep their suffix.');
    },
);

$page = static fn(string $title): string => '<!doctype html><html><head>'
    . '<link rel="stylesheet" href="/first.css"><link rel="stylesheet" href="/second.css"><link rel="stylesheet" href="/last.css">'
    . '</head><body><header class="banner masthead"><p>Site tagline</p></header>'
    . '<main><h1>' . $title . '</h1><p>Page content</p></main></body></html>';

// The first two sheets consolidate and change the shared target. The last
// lifts the same two rules, but its retained padding rule blocks consolidation.
$first = '.banner{padding:12px}';
$second = '.masthead{border-radius:6px}';

$cases['consolidation deduplicates final targets'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $page('Home'),
            'about/index.html' => $page('About'),
            'first.css' => array('path' => 'first.css', 'kind' => 'css', 'content' => $first),
            'second.css' => array('path' => 'second.css', 'kind' => 'css', 'content' => $second),
            'last.css' => array('path' => 'last.css', 'kind' => 'css', 'content' => $first . $second . 'main p{padding:4px}'),
        ),
    ),
    'expected' => static function (TransformerResult $compiled, Closure $assert): void {
        $result = $compiled->toArray();
        if (!in_array($result['status'], array('success', 'success_with_warnings'), true)) {
            throw new RuntimeException('Shared-chrome site compilation failed: ' . implode(' | ', array_column($result['diagnostics'], 'message')));
        }
        $targets = array_column($result['source_reports']['wordpress_site_plan']['assets'], 'target_path');
        if (count($targets) !== count(array_unique($targets))) {
            throw new RuntimeException('Site plan asset targets must be unique.');
        }

        $shared = array_filter($targets, static fn(string $target): bool => str_starts_with($target, 'assets/css/shared-chrome-'));
        if (1 !== count($shared)) {
            throw new RuntimeException('Identical shared-chrome styles with the same contract and reference origin must be emitted once.');
        }
    },
);

$mediaInput = static function (bool $mobile): array {
    // A later chrome stylesheet declares type="text/css", the same condition as none.
    $links = '<link rel="stylesheet" href="/assets/css/nav.css">'
        . ($mobile ? '<link rel="stylesheet" href="/assets/css/nav.css" media="(max-width:1000px)">' : '')
        . '<link type="text/css" rel="stylesheet" href="/assets/css/links.css">';
    $document = static fn(string $title): string => '<!doctype html><html><head>' . $links . '</head><body>'
        . '<header class="site-header"><nav class="pill" aria-label="Site"><a href="/">Home</a><a href="/about/">About</a><a href="/#contact">Contact</a></nav></header>'
        . '<main><h1>' . $title . '</h1><section id="contact"><p>' . $title . ' content</p></section></main></body></html>';
    // Each sheet keeps a page rule, so its instances stay as ordering
    // evidence; a sheet whose rules all move to shared chrome is not written.
    return array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $document('Home'),
            'about/index.html' => $document('About'),
            'assets/css/nav.css' => array('path' => 'assets/css/nav.css', 'kind' => 'css', 'content' => '.pill{display:flex;gap:24px;background:#ffdac4;border-radius:20px;padding:8px 24px;width:max-content} .pill a{color:#222;text-decoration:none} main h1{margin-top:0}'),
            'assets/css/links.css' => array('path' => 'assets/css/links.css', 'kind' => 'css', 'content' => '.pill a:hover{color:#900} main p{margin-top:0}'),
        ),
    );
};

foreach (array(
    'repeated link with conditional media' => array(true, array('(max-width:1000px)', 'all')),
    'links with equivalent unconditional media' => array(false, array('all')),
) as $name => [$mobile, $media]) {
    $cases[$name] = array(
        'input' => $mediaInput($mobile),
        'options' => $media,
        'expected' => static function (TransformerResult $result, Closure $assert, array $expected): void {
            $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
            $isCss = static fn(string $type): bool => in_array(strtolower($type), array('', 'text/css'), true);
            WordPressSitePlan::assertValid($plan);
            $shared = array_values(array_filter($plan['assets'], static fn(array $asset): bool => str_contains((string) $asset['target_path'], '/shared-chrome-') && str_starts_with((string) ($asset['content'] ?? ''), '.pill{')));
            $assert(1 === count($shared), 'The shared header pill rules live in one shared-chrome asset.');
            $asset = $shared[0];
            foreach (array('index.html', 'about/index.html') as $document) {
                $instances = array_values(array_filter($asset['stylesheet_instances'] ?? array(), static fn(array $instance): bool => $document === $instance['source_path']));
                $media = array_map(static fn(array $instance): string => in_array($instance['media'], array('', 'all'), true) ? 'all' : $instance['media'], $instances);
                $assert(in_array('all', $media, true), 'Shared-chrome .pill rules retain an unconditional instance on ' . $document . '.');
                // Each slot follows its condition's last contributing link (links.css is last for all).
                $assert($expected === $media, 'Each distinct source media has exactly one shared projection instance on ' . $document . '.');
                $enqueues = array_values(array_filter(ThemeBootstrap::documentStylesheets($plan, $document), static fn(array $row): bool => $asset['target_path'] === $row['target_path']));
                $assert(count($expected) === count($enqueues) && count($expected) === count(array_unique(array_column($enqueues, 'handle'))), 'Projection instances publish separate enqueue handles on ' . $document . '.');
                $assert(array_column($instances, 'media') === array_column($enqueues, 'media'), 'Enqueues preserve each projection instance media.');
                foreach ($instances as $instance) {
                    $origins = array();
                    foreach ($plan['assets'] as $source) {
                        if (str_contains((string) $source['target_path'], '/shared-chrome-')) continue;
                        foreach ($source['stylesheet_instances'] ?? array() as $origin) {
                            if ($document === $origin['source_path'] && $instance['media'] === $origin['media'] && $isCss($instance['type']) === $isCss($origin['type'])) $origins[] = $origin['order'];
                        }
                    }
                    $assert(array() !== $origins && max($origins) + 1 === $instance['order'], 'Each projection follows its last contributing media/type instance.');
                }
            }
            $positions = array();
            foreach ($plan['assets'] as $source) foreach ($source['stylesheet_instances'] ?? array() as $instance) $positions[] = $instance['source_path'] . "\0" . $instance['order'];
            $assert(count($positions) === count(array_unique($positions)), 'Document stylesheet orders remain unique after projection placement.');
        },
    );
}

// Routes compile their own copy of one source-equal header; the shared part
// keeps one capture's content-addressed native navigation toggle marker.
// That marker's collapse rules are emitted by the chosen route's stylesheet,
// so they must follow the part to every route adopting it. Otherwise those
// routes render the menu expanded below the collapse boundary.
$toggle = 'blocks-engine-native-navigation-toggle-9438c8046c0d';
$overlay = 'blocks-engine-navigation-overlay-cf09a55b0598';
$host = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation.' . $toggle;
$css = '@media(max-width:1023px){' . $host . '>.wp-block-navigation__responsive-container-open{display:flex!important}'
    . $host . ' .wp-block-navigation__responsive-container:not(.is-menu-open){display:none!important}}'
    . '.wp-block-navigation.' . $overlay . ' .wp-block-navigation__responsive-container.is-menu-open{background:#fdfdfd!important}'
    . '.about-intro{color:red}';
$assets = array(array('kind' => 'css', 'content' => $css, 'source_path' => 'about.css', 'path' => 'about.css', 'target_path' => 'assets/about.css', 'scopes' => array('about.html')));
$parts = array(array(
    'slug' => 'header',
    'area' => 'header',
    'placement' => array('kind' => 'shared_shell', 'source_paths' => array('about.html', 'privacy-policy.html')),
    'canonical_block_markup' => '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:navigation {"overlayMenu":"mobile","className":"blocks-engine-list-navigation blocks-engine-native-responsive-navigation ' . $toggle . ' ' . $overlay . '"} /--></header><!-- /wp:group -->',
));

$cases['live navigation toggle and overlay follow the shared header'] = array(
    'input' => $assets,
    'options' => $parts,
    'actual' => SharedChromeStylesheets::project(...),
    'expected' => static function (array $projected, Closure $assert) use ($toggle, $overlay): void {
        $shared = array_values(array_filter($projected, static fn(array $asset): bool => str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome')));
        if (1 !== count($shared)) throw new RuntimeException('Shared header toggle rules must be lifted into shared chrome');
        $sharedCss = (string) $shared[0]['content'];
        if (!str_contains($sharedCss, $toggle . '>.wp-block-navigation__responsive-container-open') || !str_contains($sharedCss, 'max-width:1023px')) throw new RuntimeException('The collapse rules of the part\'s toggle marker must render on every adopting route: ' . $sharedCss);
        if (!str_contains($sharedCss, $overlay)) throw new RuntimeException('The part\'s overlay marker rules must render on every adopting route: ' . $sharedCss);
        $route = (string) $projected[0]['content'];
        if (str_contains($route, $toggle) || str_contains($route, $overlay) || !str_contains($route, '.about-intro')) throw new RuntimeException('Only route content keeps route-scoped rules: ' . $route);
    },
);

// The adopting routes compiled their own toggle markers, which no emitted
// markup carries once the part renders instead: their rules are dead weight.
$routeToggle = 'blocks-engine-native-navigation-toggle-406954d54743';
$routeCss = str_replace($toggle, $routeToggle, $css);

$cases['dead navigation toggle is pruned without removing the route rule'] = array(
    'input' => array(array('kind' => 'css', 'content' => $routeCss, 'source_path' => 'privacy.css')),
    'options' => array($toggle => true),
    'actual' => DeadElementMarkers::withoutDeadSelectors(...),
    'expected' => static function (array $pruned, Closure $assert) use ($routeToggle): void {
        if (str_contains((string) $pruned[0]['content'], $routeToggle) || !str_contains((string) $pruned[0]['content'], '.about-intro')) throw new RuntimeException('Rules for a toggle marker no markup carries must be pruned: ' . $pruned[0]['content']);
    },
);
$cases['live navigation toggle is not pruned'] = array(
    'input' => $assets,
    'options' => array($toggle => true),
    'actual' => DeadElementMarkers::withoutDeadSelectors(...),
    'expected' => $assets,
);

// A control class addresses its complete rule sequence, so a header part's
// skip link and a page's own inlined copy of that link carry one class. The
// page's copy keeps the control's rules in that route's stylesheet, in their
// cascade position. Every other route renders the same header from a
// template without that stylesheet, so the part needs a copy of the rules
// that those routes see and the owning route does not.
$control = 'blocks-engine-control-37614c30b62d-0';
$rule = '.' . $control . '.' . $control . '>.wp-block-button__link{border-radius:0!important;text-align:start!important}';
$button = static fn(string $label): string => '<!-- wp:buttons {"className":"' . $control . '"} --><div class="wp-block-buttons ' . $control . '"><!-- wp:button {"className":"' . $control . '"} --><div class="wp-block-button ' . $control . '"><a class="wp-block-button__link wp-element-button" href="#main">' . $label . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
$assets = array(array(
    'kind' => 'css',
    'content' => $rule . '.founder-intro{color:red}',
    'source_path' => 'founder.css',
    'path' => 'founder.css',
    'target_path' => 'assets/founder.css',
    'scopes' => array(array('kind' => 'page', 'source_path' => 'founder.html')),
));
$parts = array(array(
    'slug' => 'header',
    'area' => 'header',
    'placement' => array('kind' => 'shared_shell', 'source_paths' => array('founder.html', 'mare.html')),
    'canonical_block_markup' => '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group">' . $button('Skip to content') . '</header><!-- /wp:group -->',
));
$page = static fn(string $path, string $route, string $markup): array => array(
    'source_path' => $path,
    'canonical_block_markup' => $markup,
    'document_metadata' => array('root_attributes' => array('class' => $route)),
);
$pages = array(
    $page('founder.html', 'be-r-aaaaaaaa', $button('Skip to content') . '<!-- wp:paragraph {"className":"founder-intro"} --><p class="founder-intro">Founder</p><!-- /wp:paragraph -->'),
    $page('mare.html', 'be-r-bbbbbbbb', '<!-- wp:paragraph --><p>Mare</p><!-- /wp:paragraph -->'),
);

$project = static fn (array $assets, array $options): array => SharedChromeStylesheets::project($assets, ...$options);
$cases['route-owned control gets a gated shared copy'] = array(
    'input' => $assets,
    'options' => array($parts, $pages),
    'actual' => $project,
    'expected' => static function (array $projected, Closure $assert) use ($rule, $control): void {
        $route = (string) $projected[0]['content'];
        if (!str_contains($route, $rule) || !str_contains($route, '.founder-intro')) throw new RuntimeException('The owning route keeps the control rules in its own cascade: ' . $route);
        $shared = array_values(array_filter($projected, static fn(array $asset): bool => str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome')));
        if (1 !== count($shared)) throw new RuntimeException('Routes adopting the part without the owning route stylesheet need the control rules in shared chrome');
        $sharedCss = (string) $shared[0]['content'];
        $gated = ':where(:root:not(.be-r-aaaaaaaa)) .' . $control . '.' . $control . '>.wp-block-button__link{border-radius:0!important;text-align:start!important}';
        if (!str_contains($sharedCss, $gated)) throw new RuntimeException('The shared copy keeps the control specificity and is gated away from the owning route: ' . $sharedCss);
        if (str_contains($sharedCss, 'founder-intro')) throw new RuntimeException('Only the part\'s control rules follow the part: ' . $sharedCss);
    },
);

// A control class is content-addressed, so a route keeping its own inline header
// can carry the shared header's control without being one of the part's routes.
// Lifting the control's rules must not gate that route out.
$markup = '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button {"className":"' . $control . '"} --><div class="wp-block-button ' . $control . '"><a class="wp-block-button__link wp-element-button">Contact</a></div><!-- /wp:button --></div><!-- /wp:buttons --></header><!-- /wp:group -->';
$cases['shared control rules still reach the route keeping its own header'] = array(
    'input' => array(array(
        'kind' => 'css',
        'content' => ':where(.' . $control . '):not(.be-c-0)>:where(.wp-block-button__link):where(:root:not(.be-rs-dddddddd) *){font-size:1.1rem}.intro{margin:0}',
        'source_path' => 'site.css',
        'path' => 'site.css',
        'target_path' => 'assets/site.css',
        'scopes' => array(array('kind' => 'global')),
    )),
    'options' => array(
        array(array('slug' => 'header', 'area' => 'header', 'placement' => array('kind' => 'inline_shared_shell', 'source_paths' => array('about.html', 'privacy.html')), 'canonical_block_markup' => $markup)),
        array(
            $page('about.html', 'be-r-aaaaaaaa', '<!-- wp:paragraph --><p>About</p><!-- /wp:paragraph -->'),
            $page('privacy.html', 'be-r-bbbbbbbb', '<!-- wp:paragraph --><p>Privacy</p><!-- /wp:paragraph -->'),
            $page('contact.html', 'be-r-cccccccc', $markup),
            $page('news.html', 'be-r-dddddddd', '<!-- wp:paragraph --><p>News</p><!-- /wp:paragraph -->'),
        ),
    ),
    'actual' => $project,
    'expected' => static function (array $projected, Closure $assert): void {
        $css = implode("\n", array_column($projected, 'content'));
        $assert(1 === preg_match('/:where\(:root:is\(([^)]*)\)[^{]*\{font-size:1\.1rem\}/', $css, $gate), 'The control rule keeps one route gate: ' . $css);
        $routes = explode(',', $gate[1]);
        sort($routes);
        $assert(array('.be-r-aaaaaaaa', '.be-r-bbbbbbbb', '.be-r-cccccccc') === $routes, 'The gate names every route carrying the control, in the part or inline: ' . $gate[1]);
    },
);

$singleHeader = $cases['shared control rules still reach the route keeping its own header'];
$singleHeader['options'][0][] = array(
    'slug' => 'header-contact',
    'area' => 'header',
    'placement' => array('kind' => 'inline_shared_shell', 'source_paths' => array('contact.html')),
    'canonical_block_markup' => $markup,
);
$singleHeader['options'][1][2] = $page('contact.html', 'be-r-cccccccc', '<!-- wp:template-part {"slug":"header-contact"} /-->');
$cases['shared control rules reach a single-route inline header part'] = $singleHeader;

// A route stylesheet without a stamped route cannot be gated, so its control
// keeps its current route ownership instead of being restated globally.
// An editor static-state capture holds rules only for the routes it covered;
// lifting them for every other route would widen that capture.
foreach (array(
    'unstamped owning route' => array($assets, array($page('founder.html', '', $pages[0]['canonical_block_markup']), $pages[1]), 'An unstamped route control must not be promoted globally'),
    'editor static-state capture' => array(array(array('source' => 'editor-static-state') + $assets[0]), $pages, 'A route-scoped editor static-state capture must not be promoted globally'),
) as $name => [$input, $routes, $message]) {
    $cases[$name] = array(
        'input' => $input,
        'options' => array($parts, $routes),
        'actual' => $project,
        'expected' => static function (array $projected, Closure $assert) use ($control, $message): void {
            foreach ($projected as $asset) {
                $assert(!str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome') || !str_contains((string) ($asset['content'] ?? ''), $control), $message . ': ' . ($asset['content'] ?? ''));
            }
        },
    );
}

// A detached header's menu box carries rules each route declares differently
// (`#menu`), so its hooks stay on the route. A rule reaching the inner nav
// through the ancestor the header was hoisted out of names that route-kept
// `.menu` and the still-shared `.navbar`. It supplies the nav's gap, so a
// re-anchored copy must follow the part to every route rendering it.
$markup = '<!-- wp:group {"anchor":"top","tagName":"header"} --><header id="top" class="wp-block-group"><!-- wp:group {"anchor":"menu","className":"menu"} --><div id="menu" class="wp-block-group menu">'
    . '<!-- wp:group {"tagName":"nav","className":"navbar"} --><nav class="wp-block-group navbar"><!-- wp:paragraph --><p>Home</p><!-- /wp:paragraph --></nav><!-- /wp:group --></div><!-- /wp:group --></header><!-- /wp:group -->';
$parts = array(array(
    'slug' => 'header',
    'area' => 'header',
    'placement' => array('kind' => 'shared_shell', 'source_paths' => array('about.html', 'privacy.html')),
    'canonical_block_markup' => $markup,
    'ancestor_context' => array('ids' => array('frame'), 'classes' => array()),
));
$routeSheet = static fn(string $route, string $height): array => array(
    'kind' => 'css',
    'content' => '#frame .menu .navbar{--gap:20px}.navbar{display:flex;column-gap:var(--gap)}#menu{min-height:' . $height . '}',
    'source_path' => $route . '.css',
    'path' => $route . '.css',
    'target_path' => 'assets/' . $route . '.css',
    'scopes' => array(array('kind' => 'page', 'source_path' => $route . '.html')),
);
$pages = array(
    $page('about.html', 'be-r-aaaaaaaa', '<!-- wp:paragraph --><p>About</p><!-- /wp:paragraph -->'),
    $page('privacy.html', 'be-r-bbbbbbbb', '<!-- wp:paragraph --><p>Privacy</p><!-- /wp:paragraph -->'),
);
$cases['ancestor rule naming route-kept and shared chrome hooks follows the detached part'] = array(
    'input' => array($routeSheet('about', '10px'), $routeSheet('privacy', '20px')),
    'options' => array($parts, $pages),
    'actual' => $project,
    'expected' => static function (array $projected, Closure $assert): void {
        $shared = implode('', array_map(static fn(array $asset): string => (string) $asset['content'], array_filter($projected, static fn(array $asset): bool => str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome'))));
        foreach (array('about' => 'be-r-aaaaaaaa', 'privacy' => 'be-r-bbbbbbbb') as $route => $class) {
            $assert(str_contains($shared, ':where(:root:is(.' . $class . ')) :is(#frame,:where(:has(> #top),:has(> .blocks-engine-editor-anchor-top))) .menu .navbar{--gap:20px}'), 'The ' . $route . ' rule reaches the detached nav through a re-anchored copy gated to its route: ' . $shared);
        }
        foreach (array_filter($projected, static fn(array $asset): bool => !str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome')) as $route) {
            $assert(str_contains((string) $route['content'], '#frame .menu .navbar{--gap:20px}'), 'The route keeps its rule for content still carrying the hooks inline: ' . $route['content']);
        }
    },
);

// Exercise the canonical capture through the library, and the two smaller
// captures through the real CLI. The CLI sets its own memory limit, so keep
// those invocations in subprocesses rather than requiring the CLI script here.
$fixture = __DIR__ . '/../fixtures/canonical-shared-chrome/';
$artifactFiles = array();
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile()) continue;
    $path = 'website/' . substr($file->getPathname(), strlen($fixture));
    $artifactFiles[$path] = array('path' => $path, 'content' => (string) file_get_contents($file->getPathname()));
}
$cases['canonical corpus emits header and footer'] = array(
    'input' => array('entrypoint' => 'website/index.html', 'files' => $artifactFiles),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $partSlugs = array_values(array_unique(array_column($plan['template_parts'], 'slug')));
        sort($partSlugs);
        $assert(array('footer', 'header') === $partSlugs, 'Canonical shared-chrome emits its expected header and footer parts.');
    },
);

$runCorpus = static function (array $files, int $runs): array {
    $temp = sys_get_temp_dir() . '/be-shared-chrome-' . getmypid();
    if (!mkdir($temp)) throw new RuntimeException('Could not create a temporary corpus capture.');
    try {
        foreach ($files as $path => $html) {
            file_put_contents($temp . '/' . $path, $html);
        }
        // Keep diagnostics out of the JSON channel on PHP versions that
        // report deprecations in the CLI subprocess.
        $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg(__DIR__ . '/../../tools/shared-chrome-corpus/run.php') . ' --capture ' . escapeshellarg($temp) . ' --json';
        $outputs = array();
        for ($run = 0; $run < $runs; ++$run) {
            $outputs[] = shell_exec($command);
        }
        return $outputs;
    } finally {
        array_map('unlink', glob($temp . '/*.html'));
        rmdir($temp);
    }
};
$cases['corpus CLI reports deterministic route counts without false residue'] = array(
    'input' => array(
        'index.html' => '<header><p>Shared</p></header><main><h1>Home</h1></main>',
        'about.html' => '<header><p>Shared</p></header><main><h1>About</h1></main>',
    ),
    'options' => 2,
    'actual' => $runCorpus,
    'expected' => static function (array $outputs, Closure $assert): void {
        [$first, $second] = $outputs;
        $assert(is_string($first) && $first !== '' && $first === $second, 'Harness JSON is byte-identical across repeated runs.');
        $report = json_decode($first, true);
        $assert('compiled' === ($report['results'][0]['status'] ?? null) && 2 === ($report['results'][0]['route_count'] ?? null), 'Harness route count comes from the compiled plan pages.');
        $assert(0 === ($report['results'][0]['routes_with_repeated_edge_residue'] ?? null), 'Distinct page content does not produce false repeated-edge residue after shared chrome is extracted.');
    },
);

// The language utility bar belongs to each route; the header below it is shared.
$langFiles = array();
foreach (array('index', 'about', 'index.fr', 'about.fr') as $route) {
    $page = str_replace('.fr', '', $route);
    $label = str_ends_with($route, '.fr') ? '<p>Langue</p>' : '<p>Language</p>';
    $langFiles[$route . '.html'] = '<html><body><div class="utility-bar">' . $label . '<nav class="lang-switch" aria-label="Language"><ul><li><a href="' . $page . '.html">English</a></li><li><a href="' . $page . '.fr.html">Français</a></li></ul></nav></div>'
        . '<header class="site-header"><a href="index.html">Harbor</a><nav class="primary"><ul><li><a href="index.html">Home</a></li><li><a href="about.html">About</a></li></ul></nav></header>'
        . '<main><h1>' . $route . '</h1><p>' . $route . ' copy.</p></main></body></html>';
}
$cases['corpus CLI distinguishes route-owned language menus from edge residue'] = array(
    'input' => $langFiles,
    'options' => 1,
    'actual' => $runCorpus,
    'expected' => static function (array $outputs, Closure $assert): void {
        $report = json_decode((string) $outputs[0], true);
        $lang = $report['results'][0] ?? array();
        $assert(array(4) === array_map(static fn (array $part): int => count($part['routes']), $lang['parts'] ?? array()), 'The header below the utility bar is shared by every route: ' . json_encode($lang['parts'] ?? null));
        $assert(0 === ($lang['routes_with_repeated_edge_residue'] ?? null), 'Utility bars naming different language menus are not repeated residue: ' . json_encode($lang['route_residue'] ?? null));
    },
);

// Each page loads its own framework stylesheet, which repeats one menu link
// rule, and then the header stylesheet, whose id-scoped link colour wins on
// equal specificity by loading later. Lifting both into one shared-chrome
// asset must keep the header's colour after the framework's on every page.
$framework = '.menu__item a,#page .menu__item a{text-decoration:none;color:#000}'
    . '.menu{display:flex;gap:30px;list-style:none;margin:0;padding:0}@media screen and (max-width:960px){.menu{flex-direction:column}}';
$menuPage = static fn(string $title, string $sheet): string => '<!doctype html><html><head><title>' . $title . '</title>'
    . '<link rel="stylesheet" href="' . $sheet . '"><link rel="stylesheet" href="header.css"></head><body><div id="page">'
    . '<header id="header"><nav><ul class="menu"><li class="menu__item"><a class="menu__link" href="index.html">Home</a></li>'
    . '<li class="menu__item"><a class="menu__link" href="about.html">About</a></li></ul></nav></header>'
    . '<main><h1>' . $title . '</h1><p>Body of ' . $title . '</p></main></div></body></html>';
$cases['header link colour outranks the page stylesheets loaded before it'] = array(
    'input' => array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => $menuPage('Home', 'home.css'),
            'about.html' => $menuPage('About', 'about.css'),
            'home.css' => $framework . '.home-intro{margin:0}',
            'about.css' => $framework . '.about-intro{margin:0}',
            'header.css' => '#header a.menu__link{font-weight:600;color:#fff}#header{background:#701030;padding:20px}',
        ),
    ),
    'expected' => static function (TransformerResult $result, Closure $assert): void {
        $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
        $contents = array_column($plan['assets'], 'content', 'target_path');
        foreach (array('index.html', 'about.html') as $document) {
            // The unconditional link colour rules this page applies, ranked
            // by specificity and then load order: the last one wins.
            $winner = null;
            $order = 0;
            foreach (ThemeBootstrap::documentStylesheets($plan, $document) as $row) {
                if ('editor' === $row['stylesheet_target']) continue;
                (new CssStylesheetTransformer())->visitStyleRules((string) ($contents[$row['target_path']] ?? ''), static function (string $prelude, string $body, array $ancestors) use (&$winner, &$order): void {
                    ++$order;
                    if (array() !== $ancestors || !str_contains($prelude, 'wp-block-navigation-item__content') || !preg_match('/(?:^|;)color:/', $body)) return;
                    foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                        $rank = array_merge(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector)), array($order));
                        if (null === $winner || $rank > $winner[0]) $winner = array($rank, $body);
                    }
                });
            }
            $assert(null !== $winner && str_contains($winner[1], 'font-weight:600'), 'The header link colour wins on ' . $document . ', got ' . ($winner[1] ?? 'none'));
        }
    },
);

SharedChromeCases::run($cases);
