<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\ContentRoundTripReporter;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RestingNavigation;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$runCases = require dirname(__DIR__) . '/Support/shared-shell-cases.php';
$cases = array();

// Base reports for rows that inject different block trees at the plan boundary.
$homeAndAbout = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'about.html' => '<main><h1>About</h1></main>'));
$homeAndBlog = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><h1>Home</h1></main>', 'blog.html' => '<main><h1>Blog</h1></main>'));

$rawPages = static function (array $plan): array { $rows = array(); foreach ($plan['pages'] as $page) $rows[$page['source_path']] = $page; return $rows; };
// A page whose layout frame was hoisted renders as its template with the page
// content in the post-content slot. Most checks below are about that composed
// document, so $pages returns it; $rawPages returns the stored page content.
$pages = static function (array $plan) use ($rawPages): array {
    $templates = ThemeTemplates::rendered($plan);
    $rows = $rawPages($plan);
    foreach ($rows as $source => $page) {
        $template = !empty($page['entrypoint']) ? 'front-page' : ($page['route_template'] ?? (isset($templates['page-' . $page['slug']]) ? 'page-' . $page['slug'] : 'page'));
        if (!isset($templates[$template]) || !str_contains($templates[$template], 'blocks-engine-frame-content')) continue;
        $rows[$source]['canonical_block_markup'] = preg_replace('/<!-- wp:post-content \{"className":"blocks-engine-frame-content"\} \/-->/', addcslashes($page['canonical_block_markup'], '\\$'), $templates[$template], 1);
    }
    return $rows;
};
$writes = static function (array $plan): array { $rows = array(); foreach ($plan['writes'] as $write) $rows[$write['target_path']] = $write; return $rows; };

$sharedHeader = static function (string $home, string $about): string {
    return '<header id="site-chrome" class="site-header" style="border-top:3px solid #111"><nav><a href="' . $home . '">Home</a><a href="' . $about . '">About</a></nav></header>';
};
// The skip link targets the page heading: one that targets <main> is left
// to the block template's own skip link.
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><html><head><style>.site-header{background:#111;color:#fff}</style></head><body><a class="skip-link" href="#content">Skip to content</a>' . $sharedHeader('index.html', 'guides/about.html') . '<main><h1 id="content">Home</h1><article><header><p>Home article header</p></header><footer><p>Home article footer</p></footer></article></main><footer><p>Home footer</p></footer></body></html>',
    'guides/about.html' => '<!doctype html><html><body><a class="skip-link" href="#content">Skip to content</a><div id="site-chrome" class="site-header" style="border-top:3px solid #111" role="banner"><nav><a href="../index.html">Home</a><a href="about.html">About</a></nav></div><main><h1 id="content">About</h1><article><header><p>About article header</p></header><footer><p>About article footer</p></footer></article></main><footer><p>About footer</p></footer></body></html>',
    'guides/team.html' => '<!doctype html><html><body><a class="skip-link" href="#content">Skip to content</a>' . $sharedHeader('../index.html', 'about.html') . '<main><h1 id="content">Team</h1><article><header><p>Team article header</p></header><footer><p>Team article footer</p></footer></article></main><footer><p>Team footer</p></footer></body></html>',
));

$onePage = static fn(string $header, string $footer): array => array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Acme Home &mdash; Design</title></head><body><header>' . $header . '</header><main><section id="work">Work <a class="logo" href="#">Acme Home</a></section></main><footer>' . $footer . '</footer></body></html>'));
$signup = static fn(string $note): string => '<form action="/subscribe" method="post"><label>Email <input type="email" name="email"></label><button type="submit">Subscribe</button><p>' . $note . '.</p></form>';
/** @return list<string> Every link of the shared footer, header and menus. */
$shellLinks = static function (array $plan): array {
    $parts = array_map(static fn(array $link): string => HtmlTagScanner::attribute($link['tag'], 'href'), HtmlTagScanner::scan(implode('', array_column($plan['template_parts'], 'canonical_block_markup')), 'a'));
    preg_match_all('~"url":"([^"]*)"~', implode('', array_column($plan['menus'], 'block_markup')), $menu);
    return array_merge($parts, $menu[1]);
};

$cases += array(
    'route-edge header and skip link' => array(
        $artifact,
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $documents = $pages($plan); $declaredWrites = $writes($plan);
            $header = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $diagnostics = array_column($plan['diagnostics'], 'code');

            $assert('header' === ($header['slug'] ?? null) && 1 === count(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && 'extracted' === ($header['provenance']['decision'] ?? null) && 'route_edge' === ($header['provenance']['reason'] ?? null), 'One route-edge header template part is generated with accepted extraction provenance for semantically equivalent source shells.');
            $assert(!array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)), 'Differing document footers remain page-local rather than becoming an ambiguous shared part.');
            $assert(str_contains($header['canonical_block_markup'] ?? '', '{{wordpress-site-plan:navigation:' . $plan['menus'][0]['token'] . '}}') && str_contains($plan['menus'][0]['block_markup'], '"url":"/guides/about"') && str_contains($plan['menus'][0]['block_markup'], '"url":"/"'), 'The shared header references navigation whose route-relative destinations are canonicalized before shell identity comparison.');
            $assert(str_contains($header['canonical_block_markup'] ?? '', '"anchor":"site-chrome"') && str_contains($header['canonical_block_markup'] ?? '', 'site-header') && str_contains($header['canonical_block_markup'] ?? '', 'border'), 'Shared shell preserves its canonical landmark wrapper anchor, class, and style attributes.');
            $assert(str_contains($header['canonical_block_markup'] ?? '', 'Skip to content') && strpos($header['canonical_block_markup'], 'Skip to content') < strpos($header['canonical_block_markup'], '"anchor":"site-chrome"'), 'The shared header part holds the skip link ahead of the landmark, in source order.');
            foreach (array('index.html', 'guides/about.html', 'guides/team.html') as $source) {
                $markup = $documents[$source]['canonical_block_markup'] ?? '';
                // The skip link opens every route with the header, so it moves with it
                // and still renders before the header.
                // Only the article footer becomes a plain group; its header is unchanged.
                $assert(1 === substr_count($markup, '"tagName":"header"') && !str_contains($markup, 'Skip to content') && str_contains($markup, 'article header') && str_contains($markup, 'article footer') && 1 === substr_count($markup, '"tagName":"footer"'), "{$source} removes the shared header with its skip link and retains the article header and footer and its footer: {$markup}");
            }
            $assert(1 === substr_count(ThemeTemplates::rendered($plan)['front-page'], '"slug":"header"') && 1 === substr_count($declaredWrites['templates/page.html']['payload']['data'], '"slug":"header"') && 1 === substr_count($declaredWrites['templates/index.html']['payload']['data'], '"slug":"header"'), 'All base templates bind the shared header exactly once.');
            $assert(1 === substr_count(ThemeTemplates::rendered($plan)['search'] ?? '', '"slug":"header","area":"header"'), 'The search template binds the shared header wherever index is bound, so search results do not render headerless.');
            $assert(array() !== array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['content'] ?? ''), '.site-header')), 'Scoped shell styling is represented as a normal declared CSS asset write.');
            $assert(in_array('wordpress_site_plan_shell_extracted', $diagnostics, true) && in_array('wordpress_site_plan_shell_retained_ambiguous', $diagnostics, true), 'Shell planning emits bounded extracted and retained reason-coded diagnostics.');
            $assert(array_values(array_unique($diagnostics)) === array_values(array_unique($plan['reporting']['diagnostic_codes'])), 'Every shell diagnostic is linked through plan reporting.');
        },
    ),

    // Two routes with different headers always tie 1:1. The entry route's
    // header becomes the site header; the other route gets its own variant.
    'near-match headers on two routes' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<header class="site-header"><nav><a href="index.html">Home</a></nav></header><main>Home</main>',
            'about.html' => '<header class="site-header"><nav><a href="index.html">Home</a></nav><a href="#contact">Contact us</a></header><main>About</main>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($rawPages): void {
            $nearMatch = $result->toArray()['source_reports']['wordpress_site_plan'];
            $nearPages = $rawPages($nearMatch);
            $headers = array_column(array_filter($nearMatch['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)), null, 'slug');
            $assert(array('index.html') === array_keys($headers['header']['provenance']['sources'] ?? array()) && !str_contains($headers['header']['canonical_block_markup'], 'Contact us'), 'The entry route establishes the shared header.', array_keys($headers));
            $assert(!str_contains($nearPages['index.html']['canonical_block_markup'], '"tagName":"header"') && !str_contains($nearPages['about.html']['canonical_block_markup'], '"tagName":"header"') && 2 === count($headers) && str_contains(end($headers)['canonical_block_markup'], 'Contact us') && 1 === substr_count((ThemeTemplates::rendered($nearMatch)['page-about'] ?? '') . $nearPages['about.html']['canonical_block_markup'], '"slug":"' . array_key_last($headers) . '"'), 'The other route renders its own header variant exactly once.');
            $assert(!str_contains(ThemeTemplates::rendered($nearMatch)['page-about'] ?? '', '"slug":"header"'), 'The other route does not also render the shared header.');
        },
    ),

    // #8059: a landing page masthead and a compact article masthead.
    'distinct shells on two routes' => array(
        array('files' => array(
            'website/index.html' => '<!DOCTYPE html><html><head><title>Brand</title><link rel="stylesheet" href="/styles.css"></head><body><header class="masthead"><a href="/" class="brand">BRAND</a><nav><a href="/#one">One</a><a href="/#two">Two</a></nav></header><main><h1>Home</h1><p>Welcome home.</p><a href="/story/">Read the story</a></main><footer class="footer"><a href="/" class="brand">BRAND</a><nav><a href="/#one">One</a></nav><small>© 2026 Brand</small></footer></body></html>',
            'website/story/index.html' => '<!DOCTYPE html><html><head><title>Story · Brand</title><link rel="stylesheet" href="/styles.css"></head><body><header class="masthead"><a href="/" class="brand">BRAND</a><a href="/#explore">Explore</a></header><main><h1>Story</h1><p>A story.</p></main><footer class="footer"><a href="/">Brand</a><a href="mailto:a@example.com">Write to us</a></footer></body></html>',
            'website/styles.css' => '.masthead{display:flex;justify-content:space-between;border-bottom:1px solid #ccc}.footer{display:flex;background:#111;color:#fff}',
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $templates = ThemeTemplates::rendered($plan);
            foreach (array('header', 'footer') as $area) {
                $parts = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']), null, 'slug');
                $sources = array_map(static fn(array $part): array => array_keys($part['provenance']['sources'] ?? array()), $parts);
                $variant = (string) array_key_last($parts);
                $assert(2 === count($parts) && array('website/index.html') === ($sources[$area] ?? null) && array('website/story/index.html') === $sources[$variant], "The entry {$area} is the site {$area} and the story route has its own variant.", $sources);
                $assert(str_contains($templates['page'], '"slug":"' . $area . '"') && str_contains($templates['page-story'] ?? '', '"slug":"' . $variant . '"') && !str_contains($templates['page-story'] ?? '', '"slug":"' . $area . '"'), "Generic templates bind the site {$area}; the story template binds its variant.");
            }
            foreach ($plan['pages'] as $page) $assert(!preg_match('/"tagName":"(?:header|footer)"/', $page['canonical_block_markup']), "{$page['source_path']} keeps no header or footer landmark in content.");
        },
    ),

    // The same 1:1 tie beside a route with no shell at all (a sign-in card),
    // with the chrome directly in the body or inside an app root's layout
    // wrappers: the bare route casts no vote, and a header or footer outside
    // any content region is still the page's banner or contentinfo.
);

foreach (array('in the body' => array('', ''), 'inside app layout wrappers' => array('<div id="root"><div class="app">', '</div></div>')) as $placement => [$open, $close]) {
    $cases["distinct shells on two routes beside a bare route, {$placement}"] = array(
        array('files' => array(
            'website/index.html' => '<!DOCTYPE html><html><head><title>Brand</title><link rel="stylesheet" href="/styles.css"></head><body>' . $open . '<header class="masthead"><a href="/" class="brand">BRAND</a><nav><a href="/#one">One</a><a href="/#two">Two</a></nav></header><main><h1>Home</h1><p>Welcome home.</p><a href="/story/">Read the story</a></main><footer class="footer"><a href="/" class="brand">BRAND</a><nav><a href="/#one">One</a></nav><small>© 2026 Brand</small></footer>' . $close . '</body></html>',
            'website/story/index.html' => '<!DOCTYPE html><html><head><title>Story · Brand</title><link rel="stylesheet" href="/styles.css"></head><body>' . $open . '<header class="masthead"><a href="/" class="brand">BRAND</a><a href="/#explore">Explore</a></header><main><h1>Story</h1><p>A story.</p></main><footer class="footer"><a href="/">Brand</a><a href="mailto:a@example.com">Write to us</a></footer>' . $close . '</body></html>',
            'website/sign-in/index.html' => '<!DOCTYPE html><html><head><title>Sign in · Brand</title><link rel="stylesheet" href="/styles.css"></head><body>' . $open . '<main class="card"><h1>Sign in</h1><form><label>Email <input type="email" name="email"></label><button type="submit">Continue</button></form></main>' . $close . '</body></html>',
            'website/styles.css' => '.masthead{display:flex;justify-content:space-between;border-bottom:1px solid #ccc}.footer{display:flex;background:#111;color:#fff}.card{max-width:20rem;margin:4rem auto}.app{min-height:100vh}',
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $templates = ThemeTemplates::rendered($plan);
            foreach (array('header', 'footer') as $area) {
                $parts = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => $area === $part['area']), null, 'slug');
                $sources = array_map(static fn(array $part): array => array_keys($part['provenance']['sources'] ?? array()), $parts);
                $variant = (string) array_key_last($parts);
                $assert(2 === count($parts) && array('website/index.html') === ($sources[$area] ?? null) && array('website/story/index.html') === $sources[$variant], "The entry {$area} is the site {$area} and the story route has its own variant.", array('sources' => $sources, 'codes' => array_column($plan['diagnostics'], 'code')));
                $assert(str_contains($templates['page'], '"slug":"' . $area . '"') && str_contains($templates['page-story'] ?? '', '"slug":"' . $variant . '"') && !str_contains($templates['page-story'] ?? '', '"slug":"' . $area . '"'), "Generic templates bind the site {$area}; the story template binds its variant.", array_map(static fn(string $t): array => preg_match_all('/"slug":"([^"]+)"/', $t, $m) ? $m[1] : array(), $templates));
                $assert(isset($templates['page-sign-in']) && !preg_match('/"slug":"' . $area . '(?:-[^"]*)?"/', $templates['page-sign-in']), "The bare route renders without a {$area} part.", array_keys($templates));
            }
            foreach ($plan['pages'] as $page) $assert(!preg_match('/"tagName":"(?:header|footer)"/', $page['canonical_block_markup']), "{$page['source_path']} keeps no header or footer landmark in content.");
        },
    );
}

$variantHeader = static fn(string $appearance, string $title): string => '<header class="site-header ' . $appearance . '"><p>Company brand</p><nav><a href="/">Home</a><a href="/about">About</a></nav></header><main><h1>' . $title . '</h1></main>';

$cases += array(
    'repeated light and dark route variants' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $variantHeader('light', 'Homepage'),
            'team.html' => $variantHeader('light', 'Team'),
            'about.html' => $variantHeader('dark', 'About'),
            'events.html' => $variantHeader('dark', 'Events'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $variantPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $variantParts = array_values(array_filter($variantPlan['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $variantPages = $pages($variantPlan);
            $assert(2 === count($variantParts) && count(array_unique(array_column($variantParts, 'slug'))) === 2 && 2 === count(array_filter($variantParts, static fn(array $part): bool => 'inline_shared_shell' === ($part['placement']['kind'] ?? null))), 'Two distinct, repeated source header appearances become two editable shared variants.');
            foreach (array('index.html' => 'Homepage', 'team.html' => 'Team', 'about.html' => 'About', 'events.html' => 'Events') as $source => $title) {
                $markup = $variantPages[$source]['canonical_block_markup'] ?? '';
                $assert(1 === substr_count($markup, '<!-- wp:template-part') && !str_contains($markup, 'Company brand') && str_contains($markup, $title), "{$source} binds only its corresponding header variant and keeps page content.");
            }
            $assert(1 === count(array_filter($variantParts, static fn(array $part): bool => str_contains((string) ($part['canonical_block_markup'] ?? ''), 'site-header light'))) && 1 === count(array_filter($variantParts, static fn(array $part): bool => str_contains((string) ($part['canonical_block_markup'] ?? ''), 'site-header dark'))), 'Route variants retain their independently authored appearance.');
            WordPressSitePlan::assertValid($variantPlan);
            $variantBootstrap = $writes($variantPlan)['functions.php']['payload']['data'] ?? '';
            $routeVariantParts = array_values(array_filter($variantPlan['template_parts'], static fn(array $part): bool => 'route_variant' === ($part['provenance']['reason'] ?? null)));
            $assert(2 === count($routeVariantParts) && array() === array_filter($routeVariantParts, static fn(array $part): bool => 'div' !== ($part['tag_name'] ?? null) || 1 !== preg_match('/^<!-- wp:group \{[^\n]*"tagName":"header"/', (string) $part['canonical_block_markup']) || 1 !== substr_count((string) $part['canonical_block_markup'], '<header') || !str_contains($variantBootstrap, ':where(.blocks-engine-shell-transport){display:contents}')) && array() === array_filter($variantPages, static fn(array $page): bool => str_contains((string) ($page['canonical_block_markup'] ?? ''), '"tagName":"header"} /-->')), 'Route variants retain their landmark group and use boxless transport styling, not runtime unwrapping.');
        },
    ),

    'single-page entry header and footer' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header id="solo-shell" class="solo" style="border-top:2px solid #111"><p>Solo</p></header><main>Home</main><footer>Solo footer</footer>')),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $singleResult = $result->toArray();
            $single = $singleResult['source_reports']['wordpress_site_plan'];
            $singleWrites = $writes($single);
            $assert(2 === count(array_filter($single['template_parts'], static fn(array $part): bool => 'entry_shell' === ($part['placement']['kind'] ?? null))) && str_contains(ThemeTemplates::rendered($single)['front-page'], '"slug":"header","area":"header","tagName":"div"') && str_contains(ThemeTemplates::rendered($single)['front-page'], '"slug":"footer","area":"footer","tagName":"div"') && str_contains($singleWrites['templates/page.html']['payload']['data'], '"slug":"header","area":"header","tagName":"div"') && str_contains($singleWrites['templates/index.html']['payload']['data'], '"slug":"header","area":"header","tagName":"div"'), 'A single-page artifact binds entry-shell template parts through div transport references to native templates.');
            $singleHeader = array_values(array_filter($single['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $assert(str_contains($singleHeader['canonical_block_markup'] ?? '', '"tagName":"header"') && 1 === substr_count($singleHeader['canonical_block_markup'] ?? '', '<header') && str_contains($singleHeader['canonical_block_markup'] ?? '', '"className":"solo ') && str_contains($singleHeader['canonical_block_markup'] ?? '', '"anchor":"solo-shell"') && str_contains($singleHeader['canonical_block_markup'] ?? '', '"border":{"top":{"width":"2px","style":"solid","color":"#111"}}') && str_contains($singleHeader['canonical_block_markup'] ?? '', 'Solo') && !str_contains($pages($single)['index.html']['canonical_block_markup'] ?? '', 'Solo</p>'), 'Single-page entry chrome preserves source presentation on the part\'s one header landmark group.');
            $compiledHeader = array_values(array_filter($singleResult['source_reports']['compiled_site']['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $compiledPage = $singleResult['source_reports']['compiled_site']['pages'][0] ?? array();
            $assert('entry_shell' === ($compiledHeader['placement']['kind'] ?? null) && str_contains($compiledHeader['block_markup'] ?? '', '"tagName":"header"') && 1 === substr_count($compiledHeader['block_markup'] ?? '', '<header') && str_contains($compiledHeader['block_markup'] ?? '', '"className":"solo ') && str_contains($compiledHeader['block_markup'] ?? '', '"anchor":"solo-shell"') && str_contains($compiledHeader['block_markup'] ?? '', '"border":{"top":{"width":"2px","style":"solid","color":"#111"}}') && str_contains($compiledHeader['block_markup'] ?? '', 'Solo') && 1 === substr_count($compiledPage['block_markup'] ?? '', 'Solo</p>'), 'The compiled-site compatibility report retains exactly one entry shell until the plan accepts extraction.');
        },
    ),

    'entry chrome and content fragment links' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>.logo{display:inline-flex;align-items:center;padding:8px;border-radius:16px}</style><header><a class="logo" href="#top" aria-label="Brand home"><svg role="img" aria-label="Brand logo" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></a><a href="#site-nav">Skip to navigation</a><nav id="site-nav"><ul><li><a href="#menu">Menu</a></li><li><a href="#visit">Visit</a></li></ul></nav></header><main><section id="menu"><a href="#visit">Find us</a></section><section id="visit">Visit</section></main><footer>Footer</footer>')),
        static function (TransformerResult $result, Closure $assert): void {
            $fragmentSingle = $result->toArray()['source_reports']['wordpress_site_plan'];
            $fragmentChrome = implode("\n", array_merge(array_column($fragmentSingle['template_parts'], 'canonical_block_markup'), array_map(static fn(array $menu): string => (string) ($menu['block_markup'] ?? ''), array_filter($fragmentSingle['menus'], static fn(array $menu): bool => str_contains((string) $menu['source_path'], '#')))));
            $assert(str_contains($fragmentChrome, 'href="/#top"') && str_contains(str_replace('\\/', '/', $fragmentChrome), '"href":"/#top"') && str_contains(str_replace('\\/', '/', $fragmentChrome), '"url":"/#menu"') && str_contains(str_replace('\\/', '/', $fragmentChrome), '"url":"/#visit"') && str_contains($fragmentChrome, 'href="#site-nav"') && 1 === preg_match_all('/href="#|"(?:url|href)":"#/', $fragmentChrome), 'Entry chrome qualifies same-page fragment links, including a block\'s href attribute, to the route that owns the target section, keeping targets inside the chrome itself: ' . $fragmentChrome);
            $pageMenus = implode('', array_map(static fn(array $menu): string => (string) ($menu['block_markup'] ?? ''), array_filter($fragmentSingle['menus'], static fn(array $menu): bool => 'index.html' === $menu['source_path'])));
            $assert(str_contains($pageMenus, '"url":"#visit"'), 'Fragment links inside page content stay same-page links.');
        },
    ),

    'entry chrome brand link to the page itself' => array(
        array_merge_recursive($onePage(
            '<a class="brand" href="#"><h2>Acme <span>Home</span></h2></a><a class="wordmark" title=\'Not href="#"\' aria-label="Acme Home home" href=\'#\'>A</a><a class="brand" href="#\'s">Acme Home</a><nav><ul><li><a class="nav-logo" href="#">Acme Home</a></li><li><a class="brand" href=#work>Acme</a></li><li><a href="#">Blog</a></li></ul></nav>',
            '<a class="footer-logo-link" href="#"><img src="https://example.com/logo.png" alt="Acme Home logo"></a><a class="logo" href="#"><img src="https://example.com/design.png" alt="Design logo"></a>'
        ), array('files' => array('parts/note.html' => '<p>A part file is not a page.</p>'))),
        static function (TransformerResult $result, Closure $assert, array $input) use ($shellLinks): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $links = $shellLinks($plan);
            // The footer's logo and a partner; the header's name, wordmark and a longer fragment; then the menu.
            $assert(array('/', '#', '/', '/', "#'s", '/', '/#work', '#') === $links, 'Only the brand links go to the source page on every route.', $links);
            $assert(str_contains($plan['pages'][0]['canonical_block_markup'], '<a class="logo" href="#">Acme Home</a>'), 'A link in the content of the page stays on its page.');
            $header = array_column($plan['template_parts'], 'canonical_block_markup', 'area')['header'] ?? '';
            $assert(str_contains($header, '"href":"/"'), 'A brand wrapper saves the link its markup has, so the editor keeps the block valid.', $header);
            $compiler = new ArtifactCompiler();
            $encoded = array('entrypoint' => 'index.html', 'files' => array_map(static fn(string $path, string $html): array => array('path' => $path, 'encoding' => 'base64', 'content_base64' => base64_encode($html)), array_keys($input['files']), $input['files']));
            $shared = $compiler->prepareShared($encoded);
            $staged = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($encoded, $shared)))->toArray();
            $assert($links === $shellLinks($staged['source_reports']['wordpress_site_plan']), 'A staged compile of a base64 page gives the same links.');
        },
    ),

    'entry chrome brand names that are not the brand link' => array(
        $onePage(
            '<a class="brand" href="#">Menu</a><a class="logo" href="#"><svg viewBox="0 0 1 1"></svg></a><a class="brand" href="#" id="site-menu">Acme Home</a><a class="brand" href="#" aria-expanded="false">Acme Home</a><a class="brand" href="#" data-bs-toggle="dropdown">Acme Home</a>',
            '<p class="brand"><a href="#">Acme Home</a></p><a class="social-logo" href="#">Acme Home</a><a class="brand-600" href="#">Acme Home</a><a class="logo" href="#">Acme</a><a class="logo" href="#" aria-label="Acme Home on Instagram">IG</a><a class="footer-logo-link" href="#">Acme Home Press Kit</a><a class="logo" href="#"><img src="https://example.com/co.png" alt="Design Co"></a>'
        ),
        static function (TransformerResult $result, Closure $assert) use ($shellLinks): void {
            $links = $shellLinks($result->toArray()['source_reports']['wordpress_site_plan']);
            $assert(12 === count($links) && array('#') === array_values(array_unique($links)), 'A brand class without the whole site name, the site name without its own brand class, and a link that opens something stay inert.', $links);
        },
    ),

    'entry chrome logo on a page without a title' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head></head><body><header><a class="logo" href="#"><svg viewBox="0 0 1 1"><title>Instagram</title></svg></a></header><main>Home</main><footer>Foot</footer></body></html>')),
        static function (TransformerResult $result, Closure $assert) use ($shellLinks): void {
            $links = $shellLinks($result->toArray()['source_reports']['wordpress_site_plan']);
            $assert(array('#') === $links, 'The title of an icon is not the name of the site.', $links);
        },
    ),

    'entry chrome form keeps its runtime binding when its links change' => array(
        $onePage('Site', $signup('By <a class="logo" href="#">Acme Home</a>, see <a data-url="/#work" href="#work">our work</a>') . $signup('By <a class="logo" href="#">Acme Home</a>, see <a data-url="#work" href="#work">our work</a>')),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $footer = array_column($plan['template_parts'], 'canonical_block_markup', 'area')['footer'] ?? '';
            $assert(2 === substr_count($footer, '<a class="logo" href="/">Acme Home</a>, see <a data-url="/#work" href="/#work">'), 'Links inside a bound form change with the rest of the footer.', $footer);
            $bindings = array_merge(...array_column(array_merge(...array_column(array_column($plan['runtime_declarations'], 'payload'), 'entities')), 'bindings'));
            $assert(2 === count($bindings) && array(1, 2) === array_column($bindings, 'occurrence'), 'Each form keeps its binding and its place.', $bindings);
            foreach ($bindings as $binding) {
                $assert($binding['search_block_markup'] === substr($footer, $binding['position']['offset'], $binding['position']['length']), 'A binding names the block the footer really has.', $binding);
            }
            $assert(!in_array('runtime_entity_binding_unanchored', array_column($plan['diagnostics'], 'code'), true), 'No binding is dropped.', $plan['diagnostics']);
        },
    ),

    'brand placeholder in a capture with a copy per device' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Acme Home</title></head><body>' . implode('', array_map(
            static fn(string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><header><a class="brand" href="#">Acme Home</a>' . $signup('Hi') . '</header><main>' . $device . '</main><footer>Foot</footer></div>',
            array('desktop', 'mobile')
        )) . '</body></html>')),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'] ?? array('pages' => array(array('canonical_block_markup' => '')));
            $assert(2 === substr_count($plan['pages'][0]['canonical_block_markup'], 'href="#"'), 'Both copies stay as captured, so they still match and the page compiles.', $result->toArray()['diagnostics']);
        },
    ),

    'brand placeholder on a site with more pages' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $onePage('<a class="brand" href="#">Acme Home</a>', 'Foot')['files']['index.html'],
            '2025/01/hello.html' => $onePage('Site', '<p>Post foot</p><a class="brand" href="#">Acme Home</a><a href="#work">More</a>')['files']['index.html'],
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $markup = json_encode($result->toArray()['source_reports']['wordpress_site_plan'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $assert(str_contains($markup, 'class=\"brand\" href=\"#\"') && !str_contains($markup, 'class=\"brand\" href=\"/'), 'With more pages in the source, a bare # is the page\'s own choice.');
        },
    ),

    'entry chrome stylesheet delivery' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css"><header class="bar"><a href="/">Brand</a></header><main>Home</main><footer>Footer</footer>', 'style.css' => '.bar{background:#111}')),
        static function (TransformerResult $result, Closure $assert) use ($writes): void {
            $styledSingle = $result->toArray()['source_reports']['wordpress_site_plan'];
            $styledBootstrap = (string) ($writes($styledSingle)['functions.php']['payload']['data'] ?? '');
            $assert(array() !== array_filter(explode("\n", $styledBootstrap), static fn(string $line): bool => str_contains($line, 'if ( ! $blocks_engine_route_styles ) wp_enqueue_style( \'blocks-engine-') && str_contains($line, "get_theme_file_uri( 'assets/style.css' )")), 'Entry chrome brings the entry page stylesheet to routes without styles of their own: the only document links it, so it is site-wide.');
        },
    ),

    'native blockquote citation selector' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css"><main><blockquote class="quote"><p>Quoted.</p><cite>Source</cite></blockquote></main>', 'style.css' => '.quote cite{display:block;margin-top:12px;font-size:15px;font-style:normal}')),
        static function (TransformerResult $result, Closure $assert): void {
            $quoteCitationPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $quoteCitationCss = implode("\n", array_map(static fn(array $write): string => str_ends_with((string) $write['target_path'], '.css') ? (string) ($write['payload']['data'] ?? '') : '', $quoteCitationPlan['writes']));
            $assert(str_contains($quoteCitationCss, '.quote cite{') && !str_contains($quoteCitationCss, 'inline-layout-carrier > cite') && !str_contains($quoteCitationCss, 'wp-block-navigation-item__content > cite'), 'A blockquote citation keeps its authored selector on the native core/quote cite instead of an absent inline carrier.');
        },
    ),

    'responsive footer margin' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><style>@layer utilities{.mt-8{margin-top:32px}@media(min-width:48rem){.md\\:mt-16{margin-top:64px}}}</style></head><body><main>Home</main><footer class="mt-8 md:mt-16"><p>Colophon</p></footer></body></html>')),
        static function (TransformerResult $result, Closure $assert): void {
            $responsiveFooter = $result->toArray()['source_reports']['wordpress_site_plan'];
            $responsiveFooterPart = array_values(array_filter($responsiveFooter['template_parts'] ?? array(), static fn(array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
            $responsiveFooterMarkup = (string) ($responsiveFooterPart['canonical_block_markup'] ?? '');
            $assert(1 === preg_match('/blocks-engine-responsive-margin-top-[0-9a-f]{12}/', $responsiveFooterMarkup, $responsiveFooterMarker) && substr_count($responsiveFooterMarkup, $responsiveFooterMarker[0]) >= 2 && str_contains($responsiveFooterMarkup, '"tagName":"footer"') && 1 === substr_count($responsiveFooterMarkup, '<footer'), 'The extracted part\'s footer landmark group retains a rendered responsive margin class.');
        },
    ),
);

// CSS-owned wrappers must continue to contain their shared editable shell parts.
$nestedViewportHtml = '<!doctype html><html><head><style>.viewport-shell{display:flex;flex-direction:column;height:100vh}.viewport-shell main{flex:1}</style></head><body><div class="viewport-shell"><header class="site-header"><h1>Brand</h1></header><main><p>Middle</p></main><section><p>Details</p></section><footer class="site-footer"><p>Colophon</p></footer></div></body></html>';

$cases += array(
    'viewport frame contains editable parts' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $nestedViewportHtml)),
        static function (TransformerResult $result, Closure $assert) use ($rawPages): void {
            $nestedViewportPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $nestedViewportPage = $rawPages($nestedViewportPlan)['index.html']['canonical_block_markup'] ?? '';
            $nestedViewportParts = array_column($nestedViewportPlan['template_parts'], null, 'slug');
            $nestedViewportFront = ThemeTemplates::rendered($nestedViewportPlan)['front-page'] ?? '';
            $headerRef = strpos($nestedViewportFront, '"slug":"header"');
            $main = strpos($nestedViewportFront, 'wp:post-content');
            $footerRef = strpos($nestedViewportFront, '"slug":"footer"');
            $assert(isset($nestedViewportParts['header'], $nestedViewportParts['footer']) && false !== $headerRef && false !== $main && false !== $footerRef && $headerRef < $main && $main < $footerRef && 1 === substr_count($nestedViewportFront, 'className":"viewport-shell') && !str_contains($nestedViewportPage, 'wp:template-part') && !str_contains($nestedViewportPage, 'viewport-shell') && str_contains($nestedViewportPage, '>Middle</p>') && str_contains($nestedViewportPage, '>Details</p>'), 'A viewport-height CSS-owned wrapper sits in the front-page template around the two editable template parts and the page content.');
            WordPressSitePlan::assertValid($nestedViewportPlan);
        },
    ),
);

// A projected modal dialog mounts as the last child of its document. It
// renders in the top layer, so the generic nested footer is still the last
// sibling before it, and the dialog stays page content.
$dialogShell = static function (string $title, string $dialogAttrs = '{"dialogId":"menu","triggerIds":["opener"]}'): string {
    return '<!-- wp:group {"className":"shell"} --><div class="wp-block-group shell">'
        . '<!-- wp:group {"className":"top"} --><div class="wp-block-group top"><!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /--><!-- wp:navigation-link {"label":"About","url":"/about","kind":"custom"} /--><!-- /wp:navigation --></div><!-- /wp:group -->'
        . '<!-- wp:group {"className":"body"} --><div class="wp-block-group body"><!-- wp:paragraph --><p>' . $title . ' body</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
        . '<!-- wp:group {"className":"foot"} --><div class="wp-block-group foot"><!-- wp:paragraph --><p>Colophon</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Contact</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
        . '<!-- wp:site/captured-dialog ' . $dialogAttrs . ' --><dialog id="menu" data-blocks-engine-triggers="opener"><!-- wp:paragraph --><p>Menu panel</p><!-- /wp:paragraph --></dialog><!-- /wp:site/captured-dialog -->'
        . '</div><!-- /wp:group -->';
};

$cases += array(
    'trailing modal is not the footer edge' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($dialogShell, $pages): void {
            $dialogShellResult = $result->toArray();
            foreach ($dialogShellResult['source_reports']['compiled_site']['pages'] as &$dialogShellPage) $dialogShellPage['block_markup'] = $dialogShell($dialogShellPage['source_path']); unset($dialogShellPage);
            $dialogShellPlan = (new WordPressSitePlan())->fromResult($dialogShellResult);
            $dialogShellParts = array_column($dialogShellPlan['template_parts'], null, 'area');
            $assert(isset($dialogShellParts['header'], $dialogShellParts['footer']) && str_contains($dialogShellParts['footer']['canonical_block_markup'] ?? '', 'Colophon') && !str_contains($dialogShellParts['footer']['canonical_block_markup'] ?? '', 'captured-dialog'), 'A trailing projected dialog does not hide the nested footer row from shell extraction.');
            $assert(str_contains($pages($dialogShellPlan)['index.html']['canonical_block_markup'] ?? '', 'Menu panel'), 'The trailing projected dialog stays page content.');
        },
    ),
);

// A dropdown flows in its document like a source panel, so a trailing one is
// a real last sibling and is not stepped over.

$cases += array(
    'trailing dropdown is the footer edge' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($dialogShell): void {
            $dropdownShellResult = $result->toArray();
            foreach ($dropdownShellResult['source_reports']['compiled_site']['pages'] as &$dropdownShellPage) $dropdownShellPage['block_markup'] = $dialogShell($dropdownShellPage['source_path'], '{"dialogId":"menu","triggerIds":["opener"],"presentation":"dropdown","placement":"under-header"}'); unset($dropdownShellPage);
            $dropdownShellParts = array_column((new WordPressSitePlan())->fromResult($dropdownShellResult)['template_parts'], null, 'area');
            $assert(isset($dropdownShellParts['header']) && !isset($dropdownShellParts['footer']), 'A trailing dropdown dialog is not stepped over when looking for the nested footer row.');
        },
    ),

    'document heading stays page-owned hero' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header class="hero"><h1>Editable hero</h1><p>Page introduction</p></header><main><p>Content</p></main><footer>Footer</footer>')),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $heroResult = $result->toArray();
            $heroPlan = $heroResult['source_reports']['wordpress_site_plan'];
            $heroPage = $pages($heroPlan)['index.html'] ?? array();
            $assert(!array_filter($heroPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)) && str_contains($heroPage['canonical_block_markup'] ?? '', 'Editable hero') && str_contains($heroPage['canonical_block_markup'] ?? '', '"tagName":"header"'), 'A top-level header carrying the document heading is page-owned hero content rather than a template part.');
        },
    ),

    'repeated site title and navigation extract' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header><h1>Site title</h1><nav><a href="/">Home</a></nav></header><main>Home</main>', 'about.html' => '<header><h1>Site title</h1><nav><a href="/">Home</a></nav></header><main>About</main>')),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $siteTitleResult = $result->toArray();
            $siteTitlePlan = $siteTitleResult['source_reports']['wordpress_site_plan'];
            $assert(1 === count(array_filter($siteTitlePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && !str_contains(($pages($siteTitlePlan)['index.html']['canonical_block_markup'] ?? ''), 'Site title'), 'A repeated header with both a site title and navigation remains eligible shared chrome.');
        },
    ),
);

$documentHeader = static fn(string $hero): string => '<header class="site-header"><h1>Lake Country Players</h1><nav><a href="/">Home</a><a href="/about">About</a></nav></header><main><header class="hero"><h2>' . $hero . '</h2></header><p>Page content</p></main>';

$cases += array(
    'root header extracts without the article hero' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $documentHeader('Home production'),
            'about.html' => $documentHeader('About the company'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $documentHeaderResult = $result->toArray()['source_reports']['wordpress_site_plan'];
            $documentHeaderPages = $pages($documentHeaderResult);
            $documentHeaderPart = current(array_filter($documentHeaderResult['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $assert(is_array($documentHeaderPart) && str_contains($documentHeaderPart['canonical_block_markup'] ?? '', 'Lake Country Players') && str_contains($documentHeaderPart['canonical_block_markup'] ?? '', 'wp:navigation'), 'An equivalent root-level site header becomes one editable shared template part with navigation.');
            foreach (array('index.html' => 'Home production', 'about.html' => 'About the company') as $source => $hero) {
                $markup = $documentHeaderPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'Lake Country Players') && !str_contains($markup, 'wp:navigation') && str_contains($markup, $hero), "{$source} leaves shared header markup out of page content while retaining its page-owned hero.");
            }
            $documentHeaderWrites = $writes($documentHeaderResult);
            $assert(1 === substr_count(ThemeTemplates::rendered($documentHeaderResult)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($documentHeaderWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"'), 'Front-page and page templates each bind the editable shared header once.');
        },
    ),

    'role=banner is a header landmark' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main>Home</main>', 'about.html' => '<main>About</main>')),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $ariaBannerResult = $result->toArray();
            foreach ($ariaBannerResult['source_reports']['compiled_site']['pages'] as &$ariaBannerPage) {
                $title = 'index.html' === $ariaBannerPage['source_path'] ? 'Home' : 'About';
                $ariaBannerPage['block_markup'] = '<!-- wp:group {"tagName":"div","wrappers":[{"tagName":"div","attributes":{"role":"banner","class":"site-header"}}]} --><div class="wp-block-group site-header" role="banner"><!-- wp:navigation --><!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:navigation-link {"label":"About","url":"/about"} /--><!-- /wp:navigation --></div><!-- /wp:group --><!-- wp:group {"tagName":"main"} --><main><h1>' . $title . '</h1></main><!-- /wp:group -->';
            }
            unset($ariaBannerPage);
            $ariaBannerPlan = (new WordPressSitePlan())->fromResult($ariaBannerResult);
            $ariaBannerPages = $pages($ariaBannerPlan);
            $ariaBannerPart = current(array_filter($ariaBannerPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $assert(is_array($ariaBannerPart) && str_contains($ariaBannerPart['canonical_block_markup'] ?? '', 'wp:navigation'), 'An identical role=banner landmark on every route becomes one shared header with navigation.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $ariaBannerPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && str_contains($markup, $title), "{$source} leaves the shared ARIA banner out of page content.");
            }
        },
    ),
);

$boundForm = '<form method="post"><input type="email" name="email"><button type="submit">Join</button></form>';

$cases += array(
    'footer form repeated in content moves with the footer' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<div id="siteWrapper" class="site-wrapper"><header><nav><a href="/">Home</a><a href="/about">About</a></nav></header><main><h1>Home</h1>' . $boundForm . '</main><footer>' . $boundForm . '</footer></div>',
            'about.html' => '<div id="siteWrapper" class="site-wrapper"><header><nav><a href="/">Home</a><a href="/about">About</a></nav></header><main><h1>About</h1>' . $boundForm . '</main><footer>' . $boundForm . '</footer></div>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $duplicateBoundFormResult = $result->toArray()['source_reports']['wordpress_site_plan'];
            $duplicateBoundFormPages = $pages($duplicateBoundFormResult);
            foreach (array('header' => 0, 'footer' => 1) as $area => $forms) {
                $areaParts = array_values(array_filter($duplicateBoundFormResult['template_parts'], static fn(array $part): bool => $area === ($part['area'] ?? null)));
                $assert(1 === count($areaParts) && $forms === substr_count($areaParts[0]['canonical_block_markup'], 'Join'), "The {$area} is one shared part; a footer form that each page repeats in its content moves with the footer.");
            }
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $duplicateBoundFormPages[$source]['canonical_block_markup'] ?? '';
                $assert(1 === substr_count($markup, 'Join') && str_contains($markup, $title), "{$source} keeps its own runtime form and its unique page body after shared-shell extraction.");
            }
        },
    ),

    'dominant shell excludes missing and divergent routes' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header>Shared</header><main>Home</main><footer>Shared footer</footer>', 'about.html' => '<header>Shared</header><main>About</main><footer>Shared footer</footer>', 'contact.html' => '<main>Contact</main><footer>Shared footer</footer>', 'services.html' => '<header>Services</header><main>Services</main><footer>Shared footer</footer>')),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $incomplete = $result->toArray()['source_reports']['wordpress_site_plan'];
            $incompletePages = $pages($incomplete); $incompleteWrites = $writes($incomplete);
            $incompleteTemplate = $incompletePages['contact.html']['metadata']['post_meta']['_wp_page_template'] ?? '';
            $assert('' !== $incompleteTemplate && $incompleteTemplate === ($incompletePages['services.html']['metadata']['post_meta']['_wp_page_template'] ?? null), 'Identical exclusion overrides share one custom template even when their local chrome differs.');
            $incompleteHeader = current(array_filter($incomplete['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $incompleteDiagnostic = current(array_filter($incomplete['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_shell_extracted' === ($diagnostic['code'] ?? null) && 'header' === ($diagnostic['area'] ?? null)));
            $assert('header' === ($incompleteHeader['slug'] ?? null) && !str_contains($incompletePages['index.html']['canonical_block_markup'] ?? '', 'Shared') && !str_contains($incompletePages['about.html']['canonical_block_markup'] ?? '', 'Shared') && str_contains($incompletePages['contact.html']['canonical_block_markup'] ?? '', 'Contact') && str_contains($incompletePages['services.html']['canonical_block_markup'] ?? '', 'Services') && 1 === substr_count($incompleteWrites['templates/' . $incompleteTemplate . '.html']['payload']['data'] ?? '', '"slug":"footer"') && !str_contains($incompleteWrites['templates/' . $incompleteTemplate . '.html']['payload']['data'] ?? '', '"slug":"header"') && 2 === ($incompleteDiagnostic['page_count'] ?? null) && 4 === ($incompleteDiagnostic['applicable_page_count'] ?? null) && array(array('source_path' => 'contact.html', 'reason' => 'missing'), array('source_path' => 'services.html', 'reason' => 'non_equivalent')) === ($incompleteDiagnostic['exclusions'] ?? null), 'A dominant shell cluster extracts only for proven routes while missing and divergent shells remain local through deterministic route templates.');
        },
    ),

    'several header landmarks form one edge' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header>One</header><header>Two</header><main>Home</main>', 'about.html' => '<header>One</header><header>Two</header><main>About</main>')),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $multiple = $result->toArray()['source_reports']['wordpress_site_plan'];
            // No single landmark is the header, but both open every route: the route
            // edge holds both, so they become one part instead of page-local copies.
            $multipleHeaders = array_values(array_filter($multiple['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $multiplePages = $pages($multiple);
            $assert(1 === count($multipleHeaders) && str_contains((string) $multipleHeaders[0]['canonical_block_markup'], 'One') && str_contains((string) $multipleHeaders[0]['canonical_block_markup'], 'Two') && 'route_edge' === ($multipleHeaders[0]['provenance']['reason'] ?? null), 'Several header landmarks that open every route form one shared header part.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) $assert(!str_contains($multiplePages[$source]['canonical_block_markup'] ?? '', 'One') && str_contains($multiplePages[$source]['canonical_block_markup'] ?? '', $title), "{$source} drops both repeated header landmarks and keeps its content.");
        },
    ),

    'divergent post uses WordPress-specific exclusion template' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header>Shared</header><main>Home</main>', 'notes/first.html' => '<header>Shared</header><main><article><time itemprop="datePublished" datetime="2026-08-01">First</time></article></main>', 'notes/second.html' => '<header>Shared</header><main><article><time itemprop="datePublished" datetime="2026-08-02">Second</time></article></main>', 'notes/variant.html' => '<header>Variant</header><main><article><time itemprop="datePublished" datetime="2026-08-03">Variant</time></article></main>')),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $postCluster = $result->toArray()['source_reports']['wordpress_site_plan'];
            $postWrites = $writes($postCluster); $postPages = $pages($postCluster);
            $assert('post' === ($postPages['notes/first.html']['post_type'] ?? null) && 'post' === ($postPages['notes/second.html']['post_type'] ?? null) && 'post' === ($postPages['notes/variant.html']['post_type'] ?? null) && !str_contains($postWrites['templates/single-post-variant.html']['payload']['data'] ?? '', '"slug":"header"') && str_contains($postWrites['templates/index.html']['payload']['data'] ?? '', '"slug":"header"') && !isset($postWrites['templates/single-variant.html']) && !isset($postWrites['templates/single-post.html']), 'A divergent standard post receives the WordPress-specific single-post-{post_name} exclusion template without suppressing the shared shell for the clustered posts.');
        },
    ),

    'footer-only exclusion retains global header' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => '<header>Shared header</header><main>Home</main><footer>Shared footer</footer>', 'about.html' => '<header>Shared header</header><main>About</main><footer>Shared footer</footer>', 'contact.html' => '<header>Shared header</header><main>Contact</main><footer>Contact footer</footer>')),
        static function (TransformerResult $result, Closure $assert) use ($writes): void {
            $mixedShells = $result->toArray()['source_reports']['wordpress_site_plan'];
            $mixedWrites = $writes($mixedShells);
            $assert(str_contains($mixedWrites['templates/page-contact.html']['payload']['data'] ?? '', '"slug":"header"') && !str_contains($mixedWrites['templates/page-contact.html']['payload']['data'] ?? '', '"slug":"footer"') && str_contains($mixedWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && str_contains($mixedWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"footer"'), 'A footer-only exclusion creates a route template that retains the globally shared header and excludes only the divergent footer.');
            $assert(str_contains(ThemeTemplates::rendered($mixedShells)['search'] ?? '', '"slug":"header"') && str_contains(ThemeTemplates::rendered($mixedShells)['search'] ?? '', '"slug":"footer"'), 'The search template rides along with index for both the shared header and the shared footer, not only the header.');
        },
    ),
);

// Authored visibility belongs around each route's shared part reference, not
// inside the owner-editable part (where it would affect unrelated routes).
$footerPage = static fn(string $title, string $wrapper): string => '<!doctype html><html><body><main><h1>' . $title . '</h1></main>' . str_replace('%s', '<footer class="site-footer"><p>Shared colophon</p></footer>', $wrapper) . '</body></html>';

$footerArtifact = static function (array $routes) use ($footerPage): array {
    $files = array();
    foreach ($routes as $source => $wrapper) $files[$source] = $footerPage(ucfirst(pathinfo($source, PATHINFO_FILENAME)), $wrapper);
    return array('entrypoint' => 'index.html', 'files' => $files);
};

$planWithFooterWrappers = static function (TransformerResult $compiled, array $routes): array {
    $result = $compiled->toArray();
    // Supply the authored block tree at the plan boundary: the HTML converter
    // may fold a sole ancestor into its footer group before planning begins.
    foreach ($result['source_reports']['compiled_site']['pages'] as &$page) {
        $title = ucfirst(pathinfo($page['source_path'], PATHINFO_FILENAME));
        $footer = '<!-- wp:group {"className":"site-footer","tagName":"footer"} --><footer class="wp-block-group site-footer"><!-- wp:paragraph --><p>Shared colophon</p><!-- /wp:paragraph --></footer><!-- /wp:group -->';
        $wrapper = $routes[$page['source_path']];
        preg_match('/class="([^"]+)"/', $wrapper, $class);
        $wrapped = '%s' === $wrapper ? $footer : '<!-- wp:group {"className":"' . $class[1] . '"} --><div class="wp-block-group ' . $class[1] . '">' . $footer . '</div><!-- /wp:group -->';
        $page['block_markup'] = '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->' . $wrapped;
    }
    unset($page);
    return (new WordPressSitePlan())->fromResult($result);
};

$uniformWrappers = array(
    'index.html' => '<div class="hidden lg:block">%s</div>',
    'about.html' => '<div class="hidden lg:block">%s</div>',
    'team.html' => '<div class="hidden lg:block">%s</div>',
);

$cases += array(
    'identical footer wrapper belongs to the part' => array(
        $footerArtifact($uniformWrappers),
        static function (TransformerResult $result, Closure $assert) use ($planWithFooterWrappers, $uniformWrappers, $rawPages): void {
            $footerPlan = $planWithFooterWrappers($result, $uniformWrappers);
            $footerTemplates = ThemeTemplates::rendered($footerPlan);
            $footerParts = array_values(array_filter($footerPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['slug'] ?? null)));
            $assert(1 === count($footerParts) && 'inline_shared_shell' === ($footerParts[0]['placement']['kind'] ?? null) && in_array('hidden', $footerParts[0]['ancestor_context']['classes'] ?? array(), true) && in_array('lg:block', $footerParts[0]['ancestor_context']['classes'] ?? array(), true), 'The repeated footer has one shared owner and retains authored ancestor evidence.');
            foreach (array('front-page', 'page') as $slug) {
                $markup = $footerTemplates[$slug] ?? '';
                $assert(1 === substr_count($markup, '<!-- wp:template-part {"slug":"footer"') && !str_contains($markup, 'hidden lg:block'), "The {$slug} template keeps one footer reference without repeating the shared responsive wrapper: {$markup}");
            }
            foreach (array('index.html', 'about.html', 'team.html') as $source) $assert(!str_contains($rawPages($footerPlan)[$source]['canonical_block_markup'] ?? '', 'hidden lg:block'), "{$source} keeps only its own content.");
            // Every template frame repeats the same wrapper after its content, so the
            // wrapper is footer chrome and the part owns it once.
            $assert(str_starts_with($footerParts[0]['canonical_block_markup'], '<!-- wp:group {"className":"hidden lg:block"} --><div class="wp-block-group hidden lg:block">') && str_contains($footerParts[0]['canonical_block_markup'], 'Shared colophon'), 'An identical visibility wrapper in every frame folds into the footer part around its content.');
            WordPressSitePlan::assertValid($footerPlan);
        },
    ),
);

$variantWrappers = array(
    'index.html' => '<div class="hidden lg:block">%s</div>',
    'about.html' => '<div class="hidden lg:block">%s</div>',
    'contact.html' => '<div class="lg:hidden">%s</div>',
);

$cases += array(
    'different footer wrappers belong to route templates' => array(
        $footerArtifact($variantWrappers),
        static function (TransformerResult $result, Closure $assert) use ($planWithFooterWrappers, $variantWrappers, $rawPages): void {
            $variantFooterPlan = $planWithFooterWrappers($result, $variantWrappers);
            $variantTemplates = ThemeTemplates::rendered($variantFooterPlan);
            $variantPages = $rawPages($variantFooterPlan);
            $assert(1 === substr_count($variantTemplates['page'] ?? '', '"slug":"footer"') && str_contains($variantTemplates['page'] ?? '', 'hidden lg:block') && !isset($variantTemplates['page-about']) && 1 === substr_count($variantTemplates['page-contact'] ?? '', '"slug":"footer"') && str_contains($variantTemplates['page-contact'] ?? '', 'lg:hidden') && !str_contains($variantTemplates['page-contact'] ?? '', 'hidden lg:block') && !str_contains($variantPages['about.html']['canonical_block_markup'], '"slug":"footer"') && !str_contains($variantPages['contact.html']['canonical_block_markup'], '"slug":"footer"') && 1 === count(array_filter($variantFooterPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['slug'] ?? null))), 'The generic page template takes the first wrapper; the route with a distinct visibility wrapper gets its own template; the footer remains one shared editable part.');
            WordPressSitePlan::assertValid($variantFooterPlan);
        },
    ),
);

// Layers ahead of the wrapper that holds the header (a scrim, a search
// overlay) repeat in every frame, so they join the header part in source
// order; each template keeps only its wrappers and the references. An inert
// holder opening the frame paints nothing and stays page-owned.

$cases += array(
    'site-wide leading layers move with header' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert): void {
            $leadingResult = $result->toArray();
            foreach ($leadingResult['source_reports']['compiled_site']['pages'] as &$leadingPage) {
                $title = ucfirst(pathinfo($leadingPage['source_path'], PATHINFO_FILENAME));
                $leadingPage['block_markup'] = '<!-- wp:group {"className":"page-inner"} --><div class="wp-block-group page-inner">'
                    . '<!-- wp:group {"className":"embed-holder"} --><div class="wp-block-group embed-holder"></div><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"scrim blocks-engine-empty-visual-group"} --><div class="wp-block-group scrim blocks-engine-empty-visual-group"></div><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"search-layer"} --><div class="wp-block-group search-layer"><!-- wp:paragraph --><p>Search this site</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"app"} --><div class="wp-block-group app">'
                    . '<!-- wp:group {"className":"site-header","tagName":"header"} --><header class="wp-block-group site-header"><!-- wp:paragraph --><p>Shared masthead</p><!-- /wp:paragraph --></header><!-- /wp:group -->'
                    . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"site-footer","tagName":"footer"} --><footer class="wp-block-group site-footer"><!-- wp:paragraph --><p>Shared colophon</p><!-- /wp:paragraph --></footer><!-- /wp:group -->'
                    . '</div><!-- /wp:group --></div><!-- /wp:group -->';
            }
            unset($leadingPage);
            $leadingPlan = (new WordPressSitePlan())->fromResult($leadingResult);
            $leadingHeader = array_values(array_filter($leadingPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0]['canonical_block_markup'] ?? '';
            $leadingTemplates = array_column($leadingPlan['templates'], 'canonical_block_markup', 'slug');
            $assert(str_contains($leadingHeader, '"className":"scrim') && !str_contains($leadingHeader, 'embed-holder') && strpos($leadingHeader, '"className":"scrim') < strpos($leadingHeader, 'Search this site') && strpos($leadingHeader, 'Search this site') < strpos($leadingHeader, 'Shared masthead'), 'Leading frame chrome joins the header part in source order: ' . $leadingHeader);
            $assert(array() !== $leadingTemplates, 'The frame is hoisted into templates.');
            foreach ($leadingTemplates as $slug => $markup) $assert(!str_contains($markup, 'Search this site') && !str_contains($markup, '"className":"scrim') && str_contains($markup, '"className":"app"') && str_contains($markup, 'embed-holder') && 1 === substr_count($markup, '"slug":"header"'), "The {$slug} template keeps its wrappers and one header reference instead of repeating leading chrome: {$markup}");
            WordPressSitePlan::assertValid($leadingPlan);
        },
    ),
);

// Site-wide layers after the footer (a consent banner) repeat in every frame,
// so they join the footer part; each template keeps only its references.

$cases += array(
    'site-wide trailing consent layer moves with footer' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert): void {
            $trailingResult = $result->toArray();
            foreach ($trailingResult['source_reports']['compiled_site']['pages'] as &$trailingPage) {
                $title = ucfirst(pathinfo($trailingPage['source_path'], PATHINFO_FILENAME));
                $trailingPage['block_markup'] = '<!-- wp:group {"className":"page-inner"} --><div class="wp-block-group page-inner">'
                    . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"footer-wrap"} --><div class="wp-block-group footer-wrap"><!-- wp:group {"className":"site-footer","tagName":"footer"} --><footer class="wp-block-group site-footer"><!-- wp:paragraph --><p>Shared colophon</p><!-- /wp:paragraph --></footer><!-- /wp:group --></div><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"consent"} --><div class="wp-block-group consent"><!-- wp:paragraph --><p>Cookie notice</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
                    . '</div><!-- /wp:group -->';
            }
            unset($trailingPage);
            $trailingPlan = (new WordPressSitePlan())->fromResult($trailingResult);
            $trailingFooter = array_values(array_filter($trailingPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)))[0]['canonical_block_markup'] ?? '';
            $trailingTemplates = array_column($trailingPlan['templates'], 'canonical_block_markup', 'slug');
            $assert(str_contains($trailingFooter, 'footer-wrap') && str_contains($trailingFooter, 'Cookie notice') && strpos($trailingFooter, 'Shared colophon') < strpos($trailingFooter, 'Cookie notice'), 'Trailing frame chrome joins the footer part in source order: ' . $trailingFooter);
            foreach ($trailingTemplates as $slug => $markup) $assert(!str_contains($markup, 'Cookie notice') && !str_contains($markup, 'footer-wrap') && 1 === substr_count($markup, '"slug":"footer"'), "The {$slug} template keeps one footer reference instead of repeating trailing chrome: {$markup}");
            WordPressSitePlan::assertValid($trailingPlan);
        },
    ),
);

$responsiveLandmark = static function (string $area, string $id, string $class, string $content): string {
    return '<!-- wp:group {"anchor":"' . $id . '","className":"site-' . $area . ' ' . $class . '","tagName":"' . $area . '"} --><' . $area . ' id="' . $id . '" class="wp-block-group site-' . $area . ' ' . $class . '"><!-- wp:paragraph --><p>' . $content . '</p><!-- /wp:paragraph --></' . $area . '><!-- /wp:group -->';
};
$responsiveMarkup = static function (string $title, string $mobileHeader = 'Mobile header') use ($responsiveLandmark): string {
    $document = static function (string $variant, string $title, string $header, string $footer) use ($responsiveLandmark): string {
        return '<!-- wp:group {"className":"' . $variant . '-document"} --><div class="wp-block-group ' . $variant . '-document">'
            . $responsiveLandmark('header', $variant . '-header', $variant . '-header', $header)
            . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->'
            . $responsiveLandmark('footer', $variant . '-footer', $variant . '-footer', $footer)
            . '</div><!-- /wp:group -->';
    };
    return $document('desktop', $title, 'Desktop header', 'Desktop footer') . $document('mobile', $title . ' mobile', $mobileHeader, 'Mobile footer');
};

$cases += array(
    'responsive block landmarks produce distinct parts' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($responsiveMarkup, $pages, $writes): void {
            $responsiveResult = $result->toArray();
            foreach ($responsiveResult['source_reports']['compiled_site']['pages'] as &$responsivePage) $responsivePage['block_markup'] = $responsiveMarkup('index.html' === $responsivePage['source_path'] ? 'Home' : 'About'); unset($responsivePage);
            $responsive = (new WordPressSitePlan())->fromResult($responsiveResult);
            $responsivePages = $pages($responsive); $responsiveWrites = $writes($responsive);
            $responsiveParts = array_column($responsive['template_parts'], null, 'slug');
            $assert(array('header-1', 'header-2', 'footer-1', 'footer-2') === array_keys($responsiveParts) && array() === array_filter($responsiveParts, static fn(array $part): bool => 'inline_shared_shell' !== ($part['placement']['kind'] ?? null)), 'Nested desktop and mobile landmarks become distinct inline shared template parts.');
            foreach ($responsivePages as $source => $page) {
                $markup = $page['canonical_block_markup'] ?? '';
                $assert(1 === substr_count($markup, '"slug":"header-1"') && 1 === substr_count($markup, '"slug":"header-2"') && 1 === substr_count($markup, '"slug":"footer-1"') && 1 === substr_count($markup, '"slug":"footer-2"') && !str_contains($markup, 'desktop-header') && !str_contains($markup, 'mobile-header') && str_contains($markup, $source === 'index.html' ? '>Home</h2>' : '>About</h2>'), "{$source} retains route content and exact inline shell reference cardinality.");
            }
            $assert(str_contains($responsiveParts['header-1']['canonical_block_markup'] ?? '', 'desktop-header') && str_contains($responsiveParts['header-2']['canonical_block_markup'] ?? '', 'mobile-header') && str_contains($responsiveParts['footer-1']['canonical_block_markup'] ?? '', 'desktop-footer') && str_contains($responsiveParts['footer-2']['canonical_block_markup'] ?? '', 'mobile-footer'), 'Every responsive template part retains its authored landmark wrapper and presentation hooks.');
            $assert(array() === array_filter($responsive['templates'], static fn(array $template): bool => str_contains($template['canonical_block_markup'] ?? '', '"slug":"header-1"')) && str_contains($responsiveWrites['functions.php']['payload']['data'] ?? '', ':where(.blocks-engine-shell-transport){display:contents}') && !str_contains($responsiveWrites['functions.php']['payload']['data'] ?? '', '$slugs ='), 'Inline shell references remain page-positioned and transport styling replaces the slug-based runtime unwrapping.');
            $responsiveTheme = json_decode($responsiveWrites['theme.json']['payload']['data'] ?? '', true);
            $assert(array('header-1', 'header-2', 'footer-1', 'footer-2') === array_column($responsiveTheme['templateParts'] ?? array(), 'name') && array('header', 'header', 'footer', 'footer') === array_column($responsiveTheme['templateParts'] ?? array(), 'area'), 'Generated theme metadata exposes responsive shell parts in their Site Editor header and footer areas.');
            $responsiveDiagnostic = current(array_filter($responsive['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_shell_inline_extracted' === ($diagnostic['code'] ?? null) && 'header' === ($diagnostic['area'] ?? null)));
            $assert(2 === ($responsiveDiagnostic['variant_count'] ?? null) && 2 === ($responsiveDiagnostic['page_count'] ?? null) && array('about.html', 'index.html') === array_keys($responsiveParts['header-1']['provenance']['sources'] ?? array()), 'Inline extraction reports bounded variant counts and non-empty source provenance.');
        },
    ),
);

$sourceResponsiveHtml = static fn(string $title): string => '<div class="desktop-document"><header class="desktop-header"><nav><a href="/">Home</a></nav></header><main><h1>' . $title . '</h1></main><footer class="desktop-footer">Desktop footer</footer></div><div class="mobile-document"><header class="mobile-header">Mobile header</header><main><h1>' . $title . ' mobile</h1></main><footer class="mobile-footer">Mobile footer</footer></div>';

$cases += array(
    'responsive source landmarks produce distinct artifacts' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $sourceResponsiveHtml('Home'), 'about.html' => $sourceResponsiveHtml('About'))),
        static function (TransformerResult $result, Closure $assert): void {
            $sourceResponsiveResult = $result->toArray();
            $sourceResponsiveArtifacts = $sourceResponsiveResult['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array();
            $assert(array('header-1', 'header-2', 'footer-1', 'footer-2') === array_column($sourceResponsiveArtifacts, 'slug'), 'Source-identical nested shell variants are compiled once before route-specific page projection.');
            $assert(array() === array_filter($sourceResponsiveArtifacts, static fn(array $artifact): bool => array('index.html', 'about.html') !== ($artifact['source_paths'] ?? array())), 'Canonical source-level shell artifacts retain every contributing route.');
        },
    ),
);

// A runtime form inside responsive shared chrome moves with the chrome into
// the shared part as one entity, while each page-local form keeps its own
// binding. Every binding resolves exactly once in the document it names.
$bindingChrome = static function (string $title): string {
    return '<div class="desktop-shell"><header class="desktop-header"><nav><a href="/">Home</a></nav><form method="post" id="shared-signup" action="/signup"><input type="email" name="email"><button type="submit">Join</button></form></header><main><h1>' . $title . '</h1><form method="post" id="local-' . strtolower($title) . '" action="/contact"><input type="email" name="message"><button type="submit">Contact</button></form></main></div><div class="mobile-shell"><header class="mobile-header"><nav>Mobile</nav></header><main><p>' . $title . ' mobile</p></main></div>';
};

$cases += array(
    'responsive chrome and local forms each own their bindings' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $bindingChrome('Home'),
            'about.html' => $bindingChrome('About'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $bindingResult = $result->toArray();
            $bindingPlan = $bindingResult['source_reports']['wordpress_site_plan'] ?? array();
            $bindingDocuments = array_column(array_merge($bindingPlan['pages'] ?? array(), $bindingPlan['template_parts'] ?? array()), null, 'source_path');
            $bindingAnchors = array();
            foreach ($bindingPlan['runtime_declarations'] ?? array() as $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
                $source = $binding['source_path'] ?? '';
                $markup = $bindingDocuments[$source]['canonical_block_markup'] ?? '';
                $search = $binding['search_block_markup'] ?? '';
                $bindingAnchors[] = is_string($search) && '' !== $search && 1 === substr_count($markup, $search);
            }
            $bindingHeaders = array_column(array_filter($bindingPlan['template_parts'] ?? array(), static fn(array $part): bool => 'header' === ($part['area'] ?? null)), null, 'slug');
            $assert(array('header-1', 'header-2') === array_keys($bindingHeaders) && 'inline_shared_shell' === ($bindingHeaders['header-1']['placement']['kind'] ?? null) && str_contains((string) ($bindingHeaders['header-1']['canonical_block_markup'] ?? ''), 'shared-signup') && !str_contains((string) ($bindingHeaders['header-2']['canonical_block_markup'] ?? ''), 'shared-signup'), 'Responsive shared chrome whose form is the same on every page extracts each viewport header, with the form in its own variant.');
            $assert(3 === count($bindingAnchors) && array() === array_filter($bindingAnchors, static fn(bool $resolved): bool => !$resolved), 'The shared form resolves once in the part and each page-local form once on its page.');
            WordPressSitePlan::assertValid($bindingPlan);
        },
    ),
);

$styledShellHtml = static fn(string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><div><header><p>Shared header</p></header><main><h1>' . $title . '</h1></main><footer><p>Shared footer</p></footer></div></body></html>';

$cases += array(
    'shell landmark class CSS remains in plan' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $styledShellHtml('Home'),
            'about.html' => $styledShellHtml('About'),
            'site.css' => 'p{margin:0}',
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $styledShellResult = $result->toArray();
            $styledShellParts = $styledShellResult['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array();
            $styledShellClasses = array();
            foreach ($styledShellParts as $part) {
                if (preg_match_all('/blocks-engine-source-p-[a-f0-9]+-\d+/', (string) ($part['block_markup'] ?? ''), $matches)) $styledShellClasses = array_merge($styledShellClasses, $matches[0]);
            }
            $styledShellCss = implode("\n", array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? null) ? (string) ($asset['content'] ?? '') : '', $styledShellResult['source_reports']['wordpress_site_plan']['assets'] ?? array()));
            $assert(array() !== $styledShellClasses && array() === array_filter(array_unique($styledShellClasses), static fn(string $class): bool => !str_contains($styledShellCss, '.' . $class)), 'Shared-shell selector projections are materialized for the native classes emitted inside extracted template parts.');
        },
    ),

    'divergent source mobile header is not shared' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $sourceResponsiveHtml('Home'), 'about.html' => str_replace('Mobile header', 'Different mobile header', $sourceResponsiveHtml('About')))),
        static function (TransformerResult $result, Closure $assert): void {
            $sourceDivergentResult = $result->toArray();
            $sourceDivergentArtifacts = $sourceDivergentResult['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array();
            $assert(1 === count(array_filter($sourceDivergentArtifacts, static fn(array $artifact): bool => 'header' === ($artifact['area'] ?? null))) && 2 === count(array_filter($sourceDivergentArtifacts, static fn(array $artifact): bool => 'footer' === ($artifact['area'] ?? null))), 'A divergent source variant remains unshared without rejecting the other shared area/variant groups.');
        },
    ),
);

$unicodeResponsiveHtml = static function (string $title, string $current): string {
    $link = static function (string $name, string $label, string $current): string {
        return '<a class="site-link' . ($name === $current ? ' current" aria-current="page' : '') . '" href="/' . $name . '">' . $label . '</a>';
    };
    return '<div class="desktop-document"><header id="κεφαλίδα-🧭" class="desktop-header"><nav>' . $link('home', 'Αρχική σελίδα', $current) . $link('about', 'Σχετικά', $current) . '</nav></header><main><h1>' . $title . '</h1></main><footer id="υποσέλιδο-©" class="desktop-footer"><p>© 2026 Café ☕</p></footer></div>'
        . '<div class="mobile-document"><header id="μενού-📱" class="mobile-header"><p>Μενού 📱</p></header><main><h1>' . $title . ' mobile</h1></main><footer id="δικαιώματα-😀" class="mobile-footer"><p>Δικαιώματα © 😀</p></footer></div>';
};
$unicodeArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => $unicodeResponsiveHtml('Home', 'home'), 'about.html' => $unicodeResponsiveHtml('About', 'about')));

$cases += array(
    'Unicode responsive parts preserve content and hashes' => array(
        $unicodeArtifact,
        static function (TransformerResult $result, Closure $assert, array $input) use ($unicodeResponsiveHtml, $writes): void {
            $unicodeResult = $result->toArray();
            $unicodeArtifacts = array_column($unicodeResult['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array(), null, 'slug');
            $unicodeRepeatArtifacts = array_column((new ArtifactCompiler())->compile($input)->toArray()['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array(), null, 'slug');
            $assert(array('header-1', 'header-2', 'footer-1', 'footer-2') === array_keys($unicodeArtifacts) && array_column($unicodeArtifacts, 'source_hash') === array_column($unicodeRepeatArtifacts, 'source_hash'), 'Unicode responsive shells retain deterministic identity across routes and current-navigation variants.');
            $unicodeExpected = array(
                'header-1' => array('Αρχική σελίδα', 'Σχετικά', '"anchor":"κεφαλίδα-🧭"'),
                'header-2' => array('Μενού 📱', '"anchor":"μενού-📱"'),
                'footer-1' => array('© 2026 Café ☕', '"anchor":"υποσέλιδο-©"'),
                'footer-2' => array('Δικαιώματα © 😀', '"anchor":"δικαιώματα-😀"'),
            );
            $unicodeSource = $unicodeResponsiveHtml('Home', 'home');
            $unicodeRoundTrip = new ContentRoundTripReporter();
            foreach ($unicodeExpected as $slug => $fragments) {
                $markup = (string) ($unicodeArtifacts[$slug]['block_markup'] ?? '');
                $roundTrip = $unicodeRoundTrip->report($markup, $unicodeSource);
                $assert(1 === preg_match('//u', $markup) && 1 === preg_match('/^[a-f0-9]{64}$/', (string) ($unicodeArtifacts[$slug]['source_hash'] ?? '')) && !str_contains($markup, 'Îœ') && !str_contains($markup, 'Â©') && 'pass' === ($roundTrip['status'] ?? null) && array() === array_filter($fragments, static fn(string $fragment): bool => !str_contains($markup, $fragment)), "{$slug} preserves Unicode text, non-breaking spaces, emoji, symbols, and landmark attributes through shared-shell compilation: {$markup}");
            }
            $assert(!str_contains($unicodeArtifacts['header-1']['block_markup'] ?? '', 'aria-current') && !str_contains($unicodeArtifacts['header-1']['block_markup'] ?? '', ' current'), 'Unicode shell identity normalization removes only route-current navigation state.');
            foreach ($unicodeResult['source_reports']['compiled_site']['pages'] ?? array() as $unicodeCompiledPage) {
                $markup = (string) ($unicodeCompiledPage['block_markup'] ?? '');
                $assert(1 === preg_match('//u', $markup) && !str_contains($markup, 'Îœ') && !str_contains($markup, 'Â©'), ($unicodeCompiledPage['source_path'] ?? 'page') . ' keeps page-owned UTF-8 after shared-shell extraction.');
            }

            foreach ($unicodeResult['source_reports']['compiled_site']['pages'] as &$unicodePage) {
                $title = 'index.html' === ($unicodePage['source_path'] ?? null) ? 'Home' : 'About';
                $unicodePage['block_markup'] = '<!-- wp:group {"className":"desktop-document"} --><div class="wp-block-group desktop-document">' . $unicodeArtifacts['header-1']['block_markup'] . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->' . $unicodeArtifacts['footer-1']['block_markup'] . '</div><!-- /wp:group -->'
                    . '<!-- wp:group {"className":"mobile-document"} --><div class="wp-block-group mobile-document">' . $unicodeArtifacts['header-2']['block_markup'] . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . ' mobile</h2><!-- /wp:heading --></main><!-- /wp:group -->' . $unicodeArtifacts['footer-2']['block_markup'] . '</div><!-- /wp:group -->';
            }
            unset($unicodePage);
            $unicodePlan = (new WordPressSitePlan())->fromResult($unicodeResult);
            $unicodeParts = array_column($unicodePlan['template_parts'] ?? array(), null, 'slug');
            $unicodeWrites = $writes($unicodePlan);
            $assert(array_keys($unicodeArtifacts) === array_keys($unicodeParts), 'Every compiled Unicode responsive shell materializes as a template part.');
            foreach ($unicodeParts as $slug => $part) {
                $content = (string) ($unicodeWrites['parts/' . $slug . '.html']['payload']['data'] ?? '');
                $assert(1 === preg_match('//u', $content) && !str_contains($content, 'Îœ') && !str_contains($content, 'Â©') && ($part['canonical_block_markup'] ?? null) === $content && hash('sha256', $content) === ($unicodeWrites['parts/' . $slug . '.html']['payload_hash'] ?? null) && 'pass' === ($unicodeRoundTrip->report($content, $unicodeSource)['status'] ?? null), "{$slug} remains byte-identical and valid UTF-8 through template-part materialization.");
                $ownedContent = $content;
                foreach ($unicodePlan['menus'] as $menu) if (str_contains($content, '{{wordpress-site-plan:navigation:' . $menu['token'] . '}}')) $ownedContent .= $menu['block_markup'];
                foreach ($unicodeExpected[$slug] as $fragment) $assert(str_contains($ownedContent, $fragment), "{$slug} materialization preserves {$fragment} through its owned navigation entity.");
            }
        },
    ),
);

$styledSvg = '<svg viewBox="0 0 16 16"><path fill="#123456" d="M1 1h14v14H1z"/></svg>';
$styledSvgDocument = static fn(string $title): string => '<style>.logo svg{width:24px;height:24px}</style><div class="desktop-document"><header class="desktop-header"><div class="logo">' . $styledSvg . '</div></header><main><h1>' . $title . '</h1></main></div><div class="mobile-document"><header class="mobile-header"><div class="logo">' . $styledSvg . '</div></header><main><h1>' . $title . ' mobile</h1></main></div>';

$cases += array(
    'identical responsive SVG sizing shares an asset' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $styledSvgDocument('Home'), 'about.html' => $styledSvgDocument('About'))),
        static function (TransformerResult $result, Closure $assert): void {
            $styledSvgResult = $result->toArray();
            $styledSvgCompiled = $styledSvgResult['source_reports']['compiled_site'] ?? array();
            $styledSvgAssetPaths = array_column(array_filter($styledSvgCompiled['assets'] ?? array(), static fn(array $asset): bool => 'inline-svg' === ($asset['source'] ?? null)), 'path');
            $styledSvgShellPaths = array();
            foreach ($styledSvgCompiled['inline_shell_artifacts'] ?? array() as $artifact) if (preg_match_all('@assets/materialized-svg/[^" ]+@', $artifact['block_markup'] ?? '', $matches)) $styledSvgShellPaths = array_merge($styledSvgShellPaths, $matches[0]);
            $assert('failed' !== ($styledSvgResult['status'] ?? null) && 1 === count($styledSvgAssetPaths) && 2 === count($styledSvgShellPaths) && array() === array_diff($styledSvgShellPaths, $styledSvgAssetPaths), 'Shared shells with identical CSS-baked SVG payloads share one declared materialized asset without unresolved local browser references.');
        },
    ),
);

$distinctSvgDocument = static fn(string $title): string => str_replace('</style>', '.mobile-header .logo svg{width:32px;height:32px}</style>', $styledSvgDocument($title));

$cases += array(
    'distinct responsive SVG sizing keeps distinct assets' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $distinctSvgDocument('Home'), 'about.html' => $distinctSvgDocument('About'))),
        static function (TransformerResult $result, Closure $assert): void {
            $distinctSvgResult = $result->toArray();
            $distinctSvgCompiled = $distinctSvgResult['source_reports']['compiled_site'] ?? array();
            $distinctSvgAssetPaths = array_column(array_filter($distinctSvgCompiled['assets'] ?? array(), static fn(array $asset): bool => 'inline-svg' === ($asset['source'] ?? null)), 'path');
            $distinctSvgShellPaths = array();
            foreach ($distinctSvgCompiled['inline_shell_artifacts'] ?? array() as $artifact) if (preg_match_all('@assets/materialized-svg/[^" ]+@', $artifact['block_markup'] ?? '', $matches)) $distinctSvgShellPaths = array_merge($distinctSvgShellPaths, $matches[0]);
            $assert('failed' !== ($distinctSvgResult['status'] ?? null) && 2 === count($distinctSvgAssetPaths) && 2 === count(array_unique($distinctSvgShellPaths)) && array() === array_diff($distinctSvgShellPaths, $distinctSvgAssetPaths), 'Shared shells with distinct CSS-baked SVG payloads declare both context-specific assets without unresolved local browser references.');
        },
    ),

    'divergent compiled mobile header stays inline' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($responsiveMarkup, $pages): void {
            $responsiveDivergentResult = $result->toArray();
            foreach ($responsiveDivergentResult['source_reports']['compiled_site']['pages'] as &$divergentPage) $divergentPage['block_markup'] = $responsiveMarkup('index.html' === $divergentPage['source_path'] ? 'Home' : 'About', 'about.html' === $divergentPage['source_path'] ? 'Different mobile header' : 'Mobile header'); unset($divergentPage);
            $responsiveDivergent = (new WordPressSitePlan())->fromResult($responsiveDivergentResult);
            $assert(!array_filter($responsiveDivergent['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)) && str_contains($pages($responsiveDivergent)['index.html']['canonical_block_markup'] ?? '', 'desktop-header') && str_contains($pages($responsiveDivergent)['about.html']['canonical_block_markup'] ?? '', 'Different mobile header'), 'A divergent responsive variant keeps every header variant page-owned instead of partially extracting the bundle.');
        },
    ),
);

$waveShell = static function (string $identity, string $current, string $content): string {
    $sourceClass = 'blocks-engine-source-div-' . $identity . '-4';
    return '<input class="nav-trigger" type="checkbox" id="navTrigger"><div id="wrapper" class="site-frame ' . $sourceClass . '"><div id="header-wrapper-sticky-wrapper" class="' . $sourceClass . '"><div id="header-wrapper"><div class="logo">Brand</div><nav><a class="' . ('home' === $current ? 'current' : '') . '" href="index.html">Home</a><a class="' . ('about' === $current ? 'current' : '') . '" href="about.html">About</a><a class="' . ('contact' === $current ? 'current' : '') . '" href="contact.html">Contact</a></nav></div></div><div id="main-container"><main><h1>' . $content . '</h1></main></div></div>';
};

$cases += array(
    'generic nested chrome restores wrapper and content' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $waveShell('a1b2c3d4', 'home', 'Home'),
            'about.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $waveShell('b2c3d4e5', 'about', 'About'),
            'contact.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $waveShell('c3d4e5f6', 'contact', 'Contact'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $waveResult = $result->toArray();
            $wavePlan = $waveResult['source_reports']['wordpress_site_plan']; $wavePages = $pages($wavePlan); $waveWrites = $writes($wavePlan);
            $waveHeader = array_values(array_filter($wavePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $assert(1 === count(array_filter($wavePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && str_contains($waveHeader['canonical_block_markup'] ?? '', 'wp:navigation') && str_contains($waveHeader['canonical_block_markup'] ?? '', 'Brand') && !str_contains($waveHeader['canonical_block_markup'] ?? '', 'authored-input') && !str_contains($waveHeader['canonical_block_markup'] ?? '', 'blocks-engine-current-navigation-item'), 'A repeated generic wrapper with nested navigation extracts one chrome part while core/navigation supersedes its preceding checkbox toggle and route-current source state.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $source => $title) $assert(!str_contains($wavePages[$source]['canonical_block_markup'] ?? '', 'header-wrapper') && !str_contains($wavePages[$source]['canonical_block_markup'] ?? '', 'navTrigger') && str_contains($wavePages[$source]['canonical_block_markup'] ?? '', '>' . $title . '</h1>'), "{$source} retains only its page-content subtree after generic nested chrome extraction.");
            $indexMarkup = $waveWrites['templates/index.html']['payload']['data'] ?? '';
            $assert(1 === substr_count($indexMarkup, '"slug":"header"') && str_contains($indexMarkup, 'wp:query') && str_contains($indexMarkup, 'wp:post-template') && !str_contains($indexMarkup, 'wp:post-content') && str_contains($indexMarkup, '"anchor":"wrapper"'), 'Index restores the shared wrapper context around the header part and native Query Loop.');
            foreach (array('page', 'front-page') as $target) $assert(1 === substr_count(ThemeTemplates::rendered($wavePlan)[$target] ?? '', '"slug":"header"') && 1 === substr_count(ThemeTemplates::rendered($wavePlan)[$target] ?? '', 'wp:post-content') && str_contains(ThemeTemplates::rendered($wavePlan)[$target] ?? '', '"anchor":"wrapper"'), "{$target} restores the shared wrapper context around the header part and singular post content.");
        },
    ),
);

$statefulWaveShell = static function (string $current, string $content, bool $color = false): string {
    $link = static function (string $name, string $label, string $current): string {
        $active = $name === $current;
        return '<a class="site-link' . ($active ? ' current" id="' . $name . '-source" style="font-weight:700" aria-current="page"' : '"') . ' href="https://example.test/' . $name . '">' . $label . '</a>';
    };
    if ($color) $link = static function (string $name, string $label, string $current): string {
        $active = $name === $current;
        return '<a class="site-link' . ($active ? ' current" id="' . $name . '-source" style="color:#aa1100;font-weight:700" aria-current="page"' : '"') . ' href="https://example.test/' . $name . '">' . $label . '</a>';
    };
    return '<input class="nav-trigger" type="checkbox" id="navTrigger"><div id="wrapper" class="site-frame blocks-engine-source-div-a1b2c3d4-4"><div id="header-wrapper-sticky-wrapper" class="blocks-engine-source-div-a1b2c3d4-4"><div id="header-wrapper"><div class="logo">Brand</div><nav>' . $link('home', 'Home', $current) . $link('about', 'About', $current) . $link('services', 'Services', $current) . '</nav></div></div><div id="main-container"><main><h1>' . $content . '</h1></main></div></div>';
};

$cases += array(
    'incidental route state versus authored paint' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $statefulWaveShell('home', 'Home', true),
            'about.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $statefulWaveShell('about', 'About', true),
            'services.html' => '<style>.nav-trigger{appearance:none;border:1px solid}.current{text-decoration:underline}</style>' . $statefulWaveShell('services', 'Services', true),
            // This responsive route has no extractable nested chrome candidate and stays page-owned.
            'contact.html' => '<div class="responsive-contact"><main><h1>Contact</h1></main></div>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $statefulResult = $result->toArray();
            $statefulPlan = $statefulResult['source_reports']['wordpress_site_plan']; $statefulPages = $pages($statefulPlan);
            $statefulHeader = array_values(array_filter($statefulPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $statefulDiagnostic = current(array_filter($statefulPlan['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_shell_extracted' === ($diagnostic['code'] ?? null) && 'header' === ($diagnostic['area'] ?? null)));
            $statefulMarkup = (string) ($statefulHeader['canonical_block_markup'] ?? '') . implode('', array_column($statefulPlan['menus'], 'block_markup'));
            $assert(1 === count(array_filter($statefulPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && !str_contains($statefulPages['index.html']['canonical_block_markup'] ?? '', 'header-wrapper') && !str_contains($statefulPages['about.html']['canonical_block_markup'] ?? '', 'header-wrapper') && !str_contains($statefulPages['services.html']['canonical_block_markup'] ?? '', 'header-wrapper'), 'Nested headers differing only by route-current navigation state produce one shared header and leave page content without its shell.');
            $statefulCss = implode('', array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $statefulPlan['assets']));
            $assert(!str_contains($statefulMarkup, 'blocks-engine-current-navigation-item') && !preg_match('/blocks-engine-navigation-current-(?:color|item)-/', $statefulMarkup) && 1 === preg_match('/blocks-engine-navigation-instance-[0-9a-f]{12}-\d+/', $statefulMarkup, $statefulScope) && str_contains($statefulCss, '.wp-block-navigation.' . $statefulScope[0] . '.' . $statefulScope[0] . ' .wp-block-navigation__container>.wp-block-navigation-item>.wp-block-navigation-item__content[aria-current="page"]{color:') && str_contains($statefulCss, '#aa1100);font-weight:700}') && !str_contains($statefulMarkup, 'blocks-engine-navigation--color-') && !str_contains($statefulMarkup, '"anchor":"home-source"') && str_contains($statefulMarkup, 'site-link'), 'The emitted header keeps the current colour and weight as one runtime-keyed rule under its navigation scope while removing child route state without corrupting tokens or non-state presentation.');
            $assert(str_contains($statefulPages['contact.html']['canonical_block_markup'] ?? '', 'Contact') && !str_contains($statefulPages['contact.html']['canonical_block_markup'] ?? '', 'header-wrapper') && array(array('source_path' => 'contact.html', 'reason' => 'missing')) === ($statefulDiagnostic['exclusions'] ?? null), 'A responsive route without an equivalent nested header candidate remains explicitly page-owned.');
        },
    ),
);

$variantShell = static function (string $current, bool $variant): string {
    $link = static function (string $name, string $current, bool $variant): string {
        $style = $variant && 'services' === $name ? ' style="letter-spacing:3px"' : '';
        return '<a class="site-link' . ($name === $current ? ' current' : '') . '"' . $style . ' href="https://example.test/' . $name . '">' . ucfirst($name) . '</a>';
    };
    return '<div id="wrapper"><div id="header-wrapper-sticky-wrapper"><div id="header-wrapper"><nav>' . $link('home', $current, $variant) . $link('about', $current, $variant) . $link('services', $current, $variant) . '</nav></div></div><div id="main-container"><main><h1>Content</h1></main></div></div>';
};

$cases += array(
    'authored navigation variants remain distinct' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<style>.current{text-decoration:underline}</style>' . $variantShell('home', false),
            'about.html' => '<style>.current{text-decoration:underline}</style>' . $variantShell('about', true),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $variantResult = $result->toArray();
            $variantPlan = $variantResult['source_reports']['wordpress_site_plan'];
            $variantDiagnostic = current(array_filter($variantPlan['diagnostics'], static fn(array $diagnostic): bool => 'wordpress_site_plan_shell_retained_ambiguous' === ($diagnostic['code'] ?? null) && 'header' === ($diagnostic['area'] ?? null)));
            $assert(array() === array_values(array_filter($variantPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && 'non_equivalent' === ($variantDiagnostic['provenance']['reason'] ?? null), 'A non-current navigation presentation difference prevents false shared-header equivalence.');
        },
    ),
);

// Restating inherited label typography is neutral; a different family is not.
$inheritedLabelShell = static fn(string $style): string => '<style>.rich-text-content { text-align:center }</style><header><div class="logo">Brand</div><nav style="font-family:&quot;Open Sans&quot;;font-size:15px"><a href="about.html"><div class="rich-text-element-content" style="font-family:&quot;Open Sans&quot;;font-size:15px"><div class="rich-text-content common-rich-content-style has-content"' . $style . '><div>Request Free Analysis<br></div></div></div></a><a href="index.html">Home</a></nav></header><main><h1>Content</h1></main>';

$cases += array(
    'inherited label typography is neutral' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $inheritedLabelShell(''),
            'about.html' => $inheritedLabelShell(' style="font-family: &quot;Open Sans&quot;"'),
            'different.html' => $inheritedLabelShell(' style="font-family:Georgia"'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $inheritedLabelResult = $result->toArray();
            $inheritedLabelPlan = $inheritedLabelResult['source_reports']['wordpress_site_plan'];
            $inheritedLabelHeaders = array_values(array_filter($inheritedLabelPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $inheritedLabelMarkup = ($inheritedLabelHeaders[0]['canonical_block_markup'] ?? '') . implode('', array_column($inheritedLabelPlan['menus'], 'block_markup'));
            $assert(2 === count($inheritedLabelHeaders) && !str_contains($inheritedLabelMarkup, 'blocks-engine-label-typography'), 'An absent and a restated inherited navigation-label font share one header without a label typography wrapper.');
            $assert(!preg_match('/<span\b[^>]*\bstyle=/', html_entity_decode($inheritedLabelMarkup, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'The shared navigation label carries no redundant inline style on its span.');
            $inheritedLabelPages = array_column($inheritedLabelResult['source_reports']['compiled_site']['pages'], null, 'source_path');
            $assert(str_contains($inheritedLabelPages['different.html']['block_markup'] ?? '', 'blocks-engine-label-typography') && str_contains($inheritedLabelPages['different.html']['block_markup'] ?? '', 'Georgia'), 'A navigation label that changes its inherited font remains wrapped in its own header variant.');
        },
    ),
);

// Shared preparation must see the same linked stylesheet occurrences as page
// workers, including repeated links with distinct media conditions.
$linkedShellDocument = static fn(string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="assets/site.css"><link rel="stylesheet" href="assets/site.css" media="print"></head><body><div class="site"><main><h1>' . $title . '</h1></main><footer class="site-footer"><div class="grid"><div><p>Contact</p></div><div><p>Social links</p></div></div></footer></div></body></html>';
$linkedShellArtifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $linkedShellDocument('Home')),
    array('path' => 'about.html', 'content' => $linkedShellDocument('About')),
    array('path' => 'assets/site.css', 'content' => '.grid{display:grid;gap:12px}', 'metadata' => array('compilation' => array('scope' => 'shared'))),
));
$nestedLinkedShellFiles = array_map(static function (array $file): array {
    $file['path'] = 'site/' . $file['path'];
    return $file;
}, $linkedShellArtifact['files']);

$checkLinkedStylesheets = static function (TransformerResult $result, Closure $assert, array $linkedVariant): void {
    $linkedShellCompiler = new ArtifactCompiler();
    $linkedShellWhole = $result->toArray()['source_reports']['compiled_site'];
    $linkedShellShared = $linkedShellCompiler->prepareShared($linkedVariant);
    $linkedShellPages = $linkedShellCompiler->preparePages($linkedVariant, $linkedShellShared);
    $linkedShellReceipts = $linkedShellCompiler->compilePreparedPages($linkedShellShared, $linkedShellPages);
    $linkedShellStaged = $linkedShellCompiler->compose($linkedShellShared, $linkedShellReceipts)->toArray()['source_reports']['compiled_site'];
    $linkedShellFooter = static fn(array $compiled): string => (string) ((array_values(array_filter($compiled['inline_shell_artifacts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array())['block_markup'] ?? '');
    $linkedWholeFooter = $linkedShellFooter($linkedShellWhole);
    $linkedStagedFooter = $linkedShellFooter($linkedShellStaged);
    $assert(str_contains($linkedWholeFooter, 'blocks-engine-css-owned-grid') && !str_contains($linkedWholeFooter, '"layout":{"type":"grid"}'), 'A linked one-column source grid stays CSS-owned instead of acquiring WordPress automatic columns.');
    $assert($linkedWholeFooter === $linkedStagedFooter, 'Staged shared-shell compilation must resolve linked stylesheets before classifying footer layout, matching whole compilation.');
};

$cases += array(
    'linked stylesheets repeat with distinct media' => array(
        $linkedShellArtifact,
        static function (TransformerResult $result, Closure $assert, array $input) use ($checkLinkedStylesheets): void {
            $checkLinkedStylesheets($result, $assert, $input);
        },
    ),

    'linked stylesheets with inferred entrypoint' => array(
        array('files' => $nestedLinkedShellFiles),
        static function (TransformerResult $result, Closure $assert, array $input) use ($checkLinkedStylesheets): void {
            $checkLinkedStylesheets($result, $assert, $input);
        },
    ),

    'linked stylesheets with missing requested entrypoint' => array(
        array('entrypoint' => 'missing.html', 'files' => $nestedLinkedShellFiles),
        static function (TransformerResult $result, Closure $assert, array $input) use ($checkLinkedStylesheets): void {
            $checkLinkedStylesheets($result, $assert, $input);
        },
    ),
);

$nestedThemeHeader = static function (string $title, string $docHash): string {
    return '<!-- wp:group {"className":"site-root"} --><div class="wp-block-group site-root">'
        . '<!-- wp:group {"anchor":"SITE_HEADER","className":"SITE_HEADER blocks-engine-attribute-' . $docHash . '-15","tagName":"header"} --><header id="SITE_HEADER" class="wp-block-group SITE_HEADER blocks-engine-attribute-' . $docHash . '-15"><!-- wp:paragraph --><p>Brand</p><!-- /wp:paragraph --><!-- wp:paragraph --><p><a href="/">Work</a> <a href="/about">About</a></p><!-- /wp:paragraph --></header><!-- /wp:group -->'
        . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->'
        . '</div><!-- /wp:group -->';
};

$cases += array(
    'nested theme header document markers normalize' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($nestedThemeHeader, $rawPages, $pages, $writes): void {
            $nestedThemeResult = $result->toArray();
            foreach ($nestedThemeResult['source_reports']['compiled_site']['pages'] as &$nestedThemePage) {
                $nestedThemePage['block_markup'] = $nestedThemeHeader('index.html' === $nestedThemePage['source_path'] ? 'Home' : 'About', 'index.html' === $nestedThemePage['source_path'] ? '62a405cae06c' : 'd27302898fe6');
            }
            unset($nestedThemePage);
            $nestedThemePlan = (new WordPressSitePlan())->fromResult($nestedThemeResult);
            $nestedThemePages = $pages($nestedThemePlan);
            $nestedThemeWrites = $writes($nestedThemePlan);
            $nestedThemeHeaderPart = array_values(array_filter($nestedThemePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $assert('inline_shared_shell' === ($nestedThemeHeaderPart['placement']['kind'] ?? null) && 1 === count(array_filter($nestedThemePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))), 'A repeated nested header has one shared owner with source-position references.');
            $assert(str_contains($nestedThemeHeaderPart['canonical_block_markup'] ?? '', 'Brand') && str_contains($nestedThemeHeaderPart['canonical_block_markup'] ?? '', 'SITE_HEADER') && 1 === substr_count($nestedThemeHeaderPart['canonical_block_markup'] ?? '', '<header'), 'The shared part retains its authored landmark and presentation beneath a boxless transport reference.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $nestedThemePages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'SITE_HEADER') && !str_contains($markup, 'Brand') && 1 === substr_count($markup, '"slug":"header"') && str_contains($markup, '>' . $title . '</h2>'), "{$source} replaces duplicated header content with one reference at the source position.");
            }
            $assert(1 === substr_count(ThemeTemplates::rendered($nestedThemePlan)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($nestedThemeWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && !str_contains($rawPages($nestedThemePlan)['index.html']['canonical_block_markup'], '"slug":"header"'), 'Singular templates hold the nested shared chrome once, in its source layout, and the page content holds none.');
        },
    ),

    // Nested in a layout wrapper, a header outside any content region is
    // still the page banner: two different ones tie 1:1 as body-level
    // headers do, so the entry header is the site header (#8059).
    'divergent nested theme headers on two routes' => array(
        $homeAndAbout,
        static function (TransformerResult $result, Closure $assert) use ($nestedThemeHeader, $pages): void {
            $nestedThemeDivergentResult = $result->toArray();
            foreach ($nestedThemeDivergentResult['source_reports']['compiled_site']['pages'] as &$divergentPage) {
                $divergentPage['block_markup'] = str_replace('Brand', 'index.html' === $divergentPage['source_path'] ? 'Brand' : 'Other brand', $nestedThemeHeader('index.html' === $divergentPage['source_path'] ? 'Home' : 'About', 'aaaaaa111111'));
            }
            unset($divergentPage);
            $nestedThemeDivergent = (new WordPressSitePlan())->fromResult($nestedThemeDivergentResult);
            $headers = array_column(array_filter($nestedThemeDivergent['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)), 'canonical_block_markup', 'slug');
            $about = $pages($nestedThemeDivergent)['about.html']['canonical_block_markup'] ?? '';
            $assert(str_contains($headers['header'] ?? '', 'Brand') && !str_contains($headers['header'], 'Other brand') && 1 === substr_count($about . implode('', $headers), 'Other brand'), 'The entry header is the site header and About keeps its own exactly once.', array_keys($headers));
        },
    ),
);

$styleNormalizedShell = static fn(string $title, string $none): string => '<div class="desktop-document"><header class="desktop-header"><nav><a href="/">Home</a></nav></header><main><h1>' . $title . '</h1></main></div><div class="mobile-document"><header class="mobile-header"><ul aria-hidden="true" style="' . $none . '"></ul></header><main><h1>' . $title . ' mobile</h1></main></div>';

$cases += array(
    'responsive inline style normalization' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $styleNormalizedShell('Home', 'display:none'),
            'about.html' => $styleNormalizedShell('About', 'display: none;'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $styleNormalizedArtifacts = $result->toArray()['source_reports']['compiled_site']['inline_shell_artifacts'] ?? array();
            $assert(array('header-1', 'header-2') === array_column($styleNormalizedArtifacts, 'slug'), 'Equivalent nested headers that differ only by style whitespace still compile as canonical shared shells.');
        },
    ),
);

// A nested shell candidate's block-tree position must be authoritative for
// removal. Regression for https://github.com/Automattic/blocks-engine/issues/1861:
// a page whose shared header fragment also happens to repeat byte-for-byte
// elsewhere on the page (here, duplicated inside <main>, which disqualifies
// it as a candidate but leaves its bytes in the page) must still extract the
// single legitimate candidate deterministically instead of a string search
// finding two byte-identical matches and bailing as "ambiguous".
$duplicateFragmentShell = static fn(string $title): string => '<div class="wrap"><header id="chrome" class="site-header"><nav><a href="index.html">Home</a></nav></header><main><h1>' . $title . '</h1><header id="chrome" class="site-header"><nav><a href="index.html">Home</a></nav></header></main></div>';

$cases += array(
    'duplicate fragment extraction uses block position' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<!doctype html><html><body>' . $duplicateFragmentShell('Home') . '</body></html>',
            'about.html' => '<!doctype html><html><body>' . $duplicateFragmentShell('About') . '</body></html>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $duplicateFragmentResult = $result->toArray();
            $duplicateFragmentPlan = $duplicateFragmentResult['source_reports']['wordpress_site_plan'];
            $duplicateFragmentPages = $pages($duplicateFragmentPlan);
            $duplicateFragmentHeaders = array_values(array_filter($duplicateFragmentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $duplicateFragmentDiagnostic = current(array_filter($duplicateFragmentPlan['diagnostics'], static fn(array $diagnostic): bool => 'header' === ($diagnostic['area'] ?? null)));
            $assert(1 === count($duplicateFragmentHeaders), 'A page whose shared header fragment repeats byte-for-byte elsewhere on the page still extracts exactly one template part.');
            $assert('wordpress_site_plan_shell_extracted' === ($duplicateFragmentDiagnostic['code'] ?? null), 'The duplicate-fragment page extracts its shared header rather than retaining it as ambiguous.');
            foreach (array('index.html', 'about.html') as $source) {
                $markup = $duplicateFragmentPages[$source]['canonical_block_markup'] ?? '';
                $assert(1 === substr_count($markup, '"tagName":"header"'), "{$source} retains only its unextracted duplicate header fragment inside main content, not the extracted shared shell instance.");
            }
        },
    ),
);

$multiColorNav = static function (string $current): string {
    $link = static function (string $name, string $label, string $current, string $class): string {
        $active = $name === $current && 'menu-link' === $class;
        return '<a class="' . $class . ($active ? ' current" aria-current="page"' : '"') . ' href="' . $name . '.html">' . $label . '</a>';
    };
    return '<header class="site-header"><a class="brand" href="index.html">Brand</a><nav>'
        . $link('index', 'Home', $current, 'menu-link')
        . $link('about', 'About', $current, 'menu-link')
        . $link('blog', 'Blog', $current, 'menu-link')
        . $link('index', 'Home', $current, 'overlay-link')
        . $link('about', 'About', $current, 'overlay-link')
        . $link('blog', 'Blog', $current, 'overlay-link')
        . '</nav></header>';
};
$multiColorStyle = '<style>.brand{color:#ec4899}.menu-link{color:#111111}.overlay-link{color:#ffffff}.current{text-decoration:underline}</style>';

$cases += array(
    'multi-menu colors survive native runtime lowering' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $multiColorStyle . $multiColorNav('') . '<main><h1>Home</h1></main><footer>Shared footer</footer>',
            'about.html' => $multiColorStyle . $multiColorNav('about') . '<main><h1>About</h1></main><footer>Shared footer</footer>',
            'blog.html' => $multiColorStyle . $multiColorNav('blog') . '<main><h1>Blog archive</h1></main><footer>Blog footer</footer>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $multiColorPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $multiColorWrites = $writes($multiColorPlan);
            $multiColorPages = $pages($multiColorPlan);
            $multiColorHeader = array_values(array_filter($multiColorPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $assert('header' === ($multiColorHeader['slug'] ?? null) && 'shared_shell' === ($multiColorHeader['placement']['kind'] ?? null), 'A shared header with brand, menu, and overlay link colors still extracts as one template part when pages differ only by current navigation state.');
            foreach (array('index.html', 'about.html', 'blog.html') as $source) {
                $markup = $multiColorPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && str_contains($markup, $source === 'blog.html' ? 'Blog archive' : ($source === 'about.html' ? 'About' : 'Home')), "{$source} keeps its content region and does not carry navigation after shared-header extraction.");
            }
            $assert(str_contains($multiColorWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && str_contains(ThemeTemplates::rendered($multiColorPlan)['front-page'] ?? '', '"slug":"header"'), 'Generic templates keep the shared header part.');
            $assert(str_contains($multiColorWrites['templates/page-blog.html']['payload']['data'] ?? '', '"slug":"header"') && !str_contains($multiColorWrites['templates/page-blog.html']['payload']['data'] ?? '', '"slug":"footer"'), 'A page-specific template created for a divergent footer still references the shared header and carries no navigation of its own.');
        },
    ),
);

$nestedMultiColorShell = static function (string $current, string $title): string {
    $link = static function (string $name, string $label, string $current, string $class): string {
        $active = $name === $current && 'menu-link' === $class;
        return '<a class="' . $class . ($active ? ' current" aria-current="page"' : '"') . ' href="https://example.test/' . $name . '">' . $label . '</a>';
    };
    return '<input class="nav-trigger" type="checkbox" id="navTrigger"><div id="wrapper" class="site-frame blocks-engine-source-div-a1b2c3d4-4"><div id="header-wrapper-sticky-wrapper" class="blocks-engine-source-div-a1b2c3d4-4"><div id="header-wrapper"><a class="brand" href="https://example.test/home">Brand</a><nav>'
        . $link('home', 'Home', $current, 'menu-link')
        . $link('about', 'About', $current, 'menu-link')
        . $link('blog', 'Blog', $current, 'menu-link')
        . $link('home', 'Home', $current, 'overlay-link')
        . $link('about', 'About', $current, 'overlay-link')
        . $link('blog', 'Blog', $current, 'overlay-link')
        . '</nav></div></div><div id="main-container"><main><h1>' . $title . '</h1></main></div></div>';
};
$nestedMultiColorStyle = '<style>.nav-trigger{appearance:none;border:1px solid}.brand{color:#ec4899}.menu-link{color:#111111}.overlay-link{color:#ffffff}.current{text-decoration:underline}</style>';

$cases += array(
    'nested multi-menu colors and trigger survive extraction' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $nestedMultiColorStyle . $nestedMultiColorShell('home', 'Home'),
            'about.html' => $nestedMultiColorStyle . $nestedMultiColorShell('about', 'About'),
            'blog.html' => $nestedMultiColorStyle . $nestedMultiColorShell('blog', 'Blog'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $nestedMultiColorPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $nestedMultiColorWrites = $writes($nestedMultiColorPlan);
            $nestedMultiColorPages = $pages($nestedMultiColorPlan);
            $assert(1 === count(array_filter($nestedMultiColorPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))), 'Nested chrome whose links use more than one resting color still extracts one shared header when pages differ only by current navigation state.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About', 'blog.html' => 'Blog') as $source => $title) {
                $markup = $nestedMultiColorPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && str_contains($markup, $title) && !isset($nestedMultiColorWrites['templates/page-' . basename($source, '.html') . '.html']), "{$source} nested chrome stays in the shared header rather than a page-specific template, and page content has no navigation.");
            }
            $assert(str_contains($nestedMultiColorWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && str_contains(ThemeTemplates::rendered($nestedMultiColorPlan)['front-page'] ?? '', '"slug":"header"'), 'Nested multi-color chrome binds the shared header on generic templates.');
        },
    ),
);

$responsiveDuplicateShell = static function (string $title, bool $dual, bool $correspondence): string {
    $link = static function (string $href, string $label) use ($correspondence): string {
        $attrs = $correspondence
            ? ' class="nav-link data-blocks-engine-capture-responsive-counterpart-f0edc2abe43b" data-blocks-engine-capture-responsive-source="root:a:1"'
            : ' class="nav-link"';
        return '<a' . $attrs . ' href="' . $href . '">' . $label . '</a>';
    };
    $header = '<header class="site-header"><p>Brand</p><p>' . $link('/', 'Home') . $link('/about', 'About') . '</p></header>';
    $footer = '<footer class="site-footer"><p>Ticker</p></footer>';
    $body = $header . '<main><h1>' . $title . '</h1></main>' . $footer;
    if (!$dual) return '<div id="root"><div class="page">' . $body . '</div></div>';
    $document = static function (string $variant) use ($body): string {
        return '<div class="data-blocks-engine-capture-' . $variant . '-document"><div id="root"><div class="page">' . $body . '</div></div></div>';
    };
    return $document('desktop') . $document('mobile');
};

$cases += array(
    'responsive duplicate headers use distinct parts' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $responsiveDuplicateShell('Home', true, true),
            'about.html' => $responsiveDuplicateShell('About', false, false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($rawPages, $pages, $writes): void {
            $responsiveDuplicatePlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $responsiveDuplicateWrites = $writes($responsiveDuplicatePlan);
            $responsiveDuplicatePages = $pages($responsiveDuplicatePlan);
            $responsiveDuplicateParts = array_column($responsiveDuplicatePlan['template_parts'], null, 'slug');
            $assert(isset($responsiveDuplicateParts['header'], $responsiveDuplicateParts['footer']) && !isset($responsiveDuplicateParts['footer-content']) && 'inline_shared_shell' === ($responsiveDuplicateParts['header']['placement']['kind'] ?? null) && 'inline_shared_shell' === ($responsiveDuplicateParts['footer']['placement']['kind'] ?? null), 'Identical nested responsive chrome has one shared owner per region without redundant footer indirection.');
            $assert(str_contains($responsiveDuplicateWrites['parts/header.html']['payload']['data'] ?? '', 'site-header') && str_contains($responsiveDuplicateWrites['parts/footer.html']['payload']['data'] ?? '', 'Ticker'), 'Shared footer copy remains editable in its one owner.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $responsiveDuplicatePages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'site-header') && !str_contains($markup, 'Ticker') && str_contains($markup, '"slug":"header"') && str_contains($markup, '"slug":"footer"') && str_contains($markup, '>' . $title . '</h1>'), "{$source} replaces duplicated chrome with source-position references and keeps its page content.");
            }
            $assert(!str_contains(ThemeTemplates::rendered($responsiveDuplicatePlan)['front-page'] ?? '', 'wp:template-part') && 1 === substr_count($responsiveDuplicateWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"footer"') && !str_contains($rawPages($responsiveDuplicatePlan)['about.html']['canonical_block_markup'], 'wp:template-part'), 'The page template holds the shared chrome once. The responsive-pair home page has two references per region, so it stays in place.');
            $responsiveDuplicateTheme = json_decode($responsiveDuplicateWrites['theme.json']['payload']['data'] ?? '', true);
            $responsiveDuplicatePartNames = array_column($responsiveDuplicateTheme['templateParts'] ?? array(), 'name');
            sort($responsiveDuplicatePartNames, SORT_STRING);
            $assert(array('footer', 'header') === $responsiveDuplicatePartNames, 'Generated theme metadata exposes one shared owner per region.');
        },
    ),

    'responsive menu mismatch is not shared' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => str_replace('Ticker', 'Desktop ticker', $responsiveDuplicateShell('Home', true, false)),
            'about.html' => $responsiveDuplicateShell('About', false, false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $responsiveMismatchPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $assert(!array_filter($responsiveMismatchPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)) && str_contains($pages($responsiveMismatchPlan)['index.html']['canonical_block_markup'] ?? '', 'Desktop ticker') && str_contains($pages($responsiveMismatchPlan)['about.html']['canonical_block_markup'] ?? '', 'Ticker'), 'Divergent nested footers across a dual-document page and a single-document page stay page-owned.');
        },
    ),
);

$unlabeledChrome = static function (string $title, bool $dual): string {
    $frame = '<div class="frame"><div class="masthead"><p class="brand">Acme</p><nav><a href="/">Home</a><a href="/about">About</a></nav></div><main><h1>' . $title . '</h1></main><div class="colophon"><p>© 2026 Acme</p></div></div>';
    if (!$dual) return $frame;
    return '<div class="site-document-variant-default">' . $frame . '</div><div class="site-document-variant-mobile">' . $frame . '</div>';
};

$cases += array(
    'unlabeled responsive chrome extracts by position' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $unlabeledChrome('Home', true),
            'about.html' => $unlabeledChrome('About', true),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $unlabeledChromePlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $unlabeledChromeWrites = $writes($unlabeledChromePlan);
            $unlabeledChromePages = $pages($unlabeledChromePlan);
            $unlabeledChromeParts = array_column($unlabeledChromePlan['template_parts'], null, 'slug');
            $assert(isset($unlabeledChromeParts['header'], $unlabeledChromeParts['footer']) && 'inline_shared_shell' === ($unlabeledChromeParts['header']['placement']['kind'] ?? null) && 'inline_shared_shell' === ($unlabeledChromeParts['footer']['placement']['kind'] ?? null), 'Identical unlabeled responsive chrome shares content while retaining placement.');
            $assert(str_contains($unlabeledChromeWrites['parts/header.html']['payload']['data'] ?? '', 'Acme') && str_contains($unlabeledChromeWrites['parts/header.html']['payload']['data'] ?? '', 'wp:navigation') && str_contains($unlabeledChromeWrites['parts/footer.html']['payload']['data'] ?? '', '© 2026 Acme'), 'The copyright has one editable shared footer owner.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $unlabeledChromePages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'masthead') && !str_contains($markup, 'colophon') && !str_contains($markup, 'wp:navigation') && str_contains($markup, '"slug":"header"') && str_contains($markup, '"slug":"footer"') && str_contains($markup, '>' . $title . '</h1>'), "{$source} replaces duplicate dual-document content with shared references and keeps its title.");
            }
            $assert(!str_contains(ThemeTemplates::rendered($unlabeledChromePlan)['front-page'] ?? '', 'wp:template-part') && !str_contains($unlabeledChromeWrites['templates/page.html']['payload']['data'] ?? '', 'wp:template-part'), 'Generic templates do not move unlabeled chrome away from its source ancestors.');
        },
    ),

    'unlabeled single chrome on multiple routes' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $unlabeledChrome('Home', false),
            'about.html' => $unlabeledChrome('About', false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $unlabeledSinglePlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $unlabeledSingleParts = array_column($unlabeledSinglePlan['template_parts'], null, 'slug');
            $assert(isset($unlabeledSingleParts['header'], $unlabeledSingleParts['footer']) && 'inline_shared_shell' === ($unlabeledSingleParts['header']['placement']['kind'] ?? null), 'Identical unlabeled chrome without variants still shares header and footer content in place.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About') as $source => $title) {
                $markup = $pages($unlabeledSinglePlan)[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && str_contains($markup, '>' . $title . '</h1>'), "{$source} single-document unlabeled content loses the shared masthead navigation.");
            }
        },
    ),

    'divergent unlabeled chrome is retained' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => str_replace('Acme', 'Home brand', $unlabeledChrome('Home', true)),
            'about.html' => $unlabeledChrome('About', true),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $unlabeledDivergentPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $assert(!array_filter($unlabeledDivergentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)) && str_contains($pages($unlabeledDivergentPlan)['index.html']['canonical_block_markup'] ?? '', 'Home brand') && str_contains($pages($unlabeledDivergentPlan)['about.html']['canonical_block_markup'] ?? '', 'Acme'), 'Divergent unlabeled mastheads stay page-owned instead of becoming a false shared header.');
        },
    ),

    'unlabeled masthead with a single route' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $unlabeledChrome('Home', false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $unlabeledSoloPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            // One page is enough structural evidence: the leading navigation block is the
            // masthead. The theme recovers the current item at render time, so the shared
            // part serves the page the way the in-content marker did.
            $unlabeledSoloWrites = $writes($unlabeledSoloPlan);
            $assert(1 === count(array_filter($unlabeledSoloPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && !str_contains($pages($unlabeledSoloPlan)['index.html']['canonical_block_markup'] ?? '', 'wp:navigation') && str_contains($pages($unlabeledSoloPlan)['index.html']['canonical_block_markup'] ?? '', '>Home</h1>') && str_contains(ThemeTemplates::rendered($unlabeledSoloPlan)['front-page'] ?? '', '"slug":"header"') && str_contains($unlabeledSoloWrites['functions.php']['payload']['data'] ?? '', "render_block_core/navigation-link"), 'A single-page unlabeled masthead becomes the header part, and the theme restores its current item at render time.');
        },
    ),
);

$unlabeledClusterChrome = static function (string $title, string $current, bool $deep): string {
    $link = static function (string $name, string $label, string $current): string {
        $active = $name === $current;
        return '<a class="site-link' . ($active ? ' current" aria-current="page"' : '"') . ' href="/' . $name . '">' . $label . '</a>';
    };
    $masthead = '<div class="masthead"><p class="brand">Acme</p><nav>'
        . $link('index', 'Home', $current)
        . $link('about', 'About', $current)
        . $link('blog', 'Blog', $current)
        . '</nav></div>';
    $body = $deep
        ? '<main><article><time itemprop="datePublished" datetime="2026-08-01">' . $title . '</time><h1>' . $title . '</h1></article></main>'
        : '<main><h1>' . $title . '</h1></main>';
    $frame = $masthead . $body . '<div class="colophon"><p>© 2026 Acme</p></div>';
    if (!$deep) {
        return '<div class="frame">' . $frame . '</div>';
    }
    return '<div class="page-shell"><div class="article-frame">' . $frame . '</div></div>';
};

$cases += array(
    'unlabeled chrome clusters across route depths and types' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $unlabeledClusterChrome('Home', 'index', false),
            'about.html' => $unlabeledClusterChrome('About', 'about', false),
            'blog/index.html' => $unlabeledClusterChrome('Blog', 'blog', true),
            'blog/first.html' => $unlabeledClusterChrome('First post', 'blog', true),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $unlabeledClusterResult = $result->toArray();
            $assert(isset($unlabeledClusterResult['source_reports']['wordpress_site_plan']), 'Mixed page/post chrome produces a valid plan: ' . json_encode($unlabeledClusterResult['diagnostics']));
            $unlabeledClusterPlan = $unlabeledClusterResult['source_reports']['wordpress_site_plan'];
            $unlabeledClusterWrites = $writes($unlabeledClusterPlan);
            $unlabeledClusterPages = $pages($unlabeledClusterPlan);
            $unlabeledClusterParts = array_column($unlabeledClusterPlan['template_parts'], null, 'slug');
            $assert(isset($unlabeledClusterParts['header']) && 'inline_shared_shell' === ($unlabeledClusterParts['header']['placement']['kind'] ?? null) && 1 === count(array_filter($unlabeledClusterPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))), 'Post-like pages whose unlabeled chrome sits behind extra wrappers still join the shared header cluster.');
            foreach (array('index.html' => 'Home', 'about.html' => 'About', 'blog/index.html' => 'Blog', 'blog/first.html' => 'First post') as $source => $title) {
                $markup = $unlabeledClusterPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && str_contains($markup, '>' . $title . '</h1>'), "{$source} loses shared unlabeled chrome across wrapper-depth clusters and keeps its title.");
            }
            $assert(1 === substr_count(ThemeTemplates::rendered($unlabeledClusterPlan)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($unlabeledClusterWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && str_contains($unlabeledClusterWrites['templates/single.html']['payload']['data'] ?? '', '"slug":"header"'), 'Page and post templates hold shared chrome outside post content.');
        },
    ),
);

$transparentHeader = static function (string $title, bool $deep): string {
    $header = '<!-- wp:group {"className":"masthead"} --><div class="wp-block-group masthead"><!-- wp:navigation --><!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:navigation-link {"label":"Blog","url":"/blog"} /--><!-- /wp:navigation --></div><!-- /wp:group -->';
    if ($deep) {
        $header = '<!-- wp:custom/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"extra-depth"}}]} -->' . $header . '<!-- /wp:custom/layout-shell -->';
    }
    return $header
        . '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --></main><!-- /wp:group -->'
        . '<!-- wp:group {"className":"colophon"} --><div class="wp-block-group colophon"><!-- wp:paragraph --><p>© 2026 Acme</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
};

$cases += array(
    'transparent optional wrappers preserve header identity' => array(
        $homeAndBlog,
        static function (TransformerResult $result, Closure $assert) use ($transparentHeader, $pages): void {
            $transparentResult = $result->toArray();
            foreach ($transparentResult['source_reports']['compiled_site']['pages'] as &$transparentPage) {
                $transparentPage['block_markup'] = $transparentHeader('index.html' === $transparentPage['source_path'] ? 'Home' : 'Blog', 'blog.html' === $transparentPage['source_path']);
            }
            unset($transparentPage);
            $transparentPlan = (new WordPressSitePlan())->fromResult($transparentResult);
            $transparentPages = $pages($transparentPlan);
            $assert(1 === count(array_filter($transparentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && !str_contains($transparentPages['index.html']['canonical_block_markup'] ?? '', 'wp:navigation') && !str_contains($transparentPages['blog.html']['canonical_block_markup'] ?? '', 'wp:navigation'), 'Layout-transparent extra wrappers around the same unlabeled header still extract one shared part.');
        },
    ),
);

$nestedEmptyChrome = static function (string $title): string {
    return '<div class="frame"><div class="masthead"><p class="brand">Acme</p><nav><a href="/">Home</a><a href="/blog">Blog</a></nav></div><main><h1>' . $title . '</h1><div class="blocks-engine-empty-visual-group"></div></main><div class="colophon"><p>© 2026 Acme</p></div></div>';
};

$cases += array(
    'nested empty chrome does not hide masthead' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $nestedEmptyChrome('Home'),
            'blog.html' => $nestedEmptyChrome('Blog'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $nestedEmptyPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $nestedEmptyPages = $pages($nestedEmptyPlan);
            $assert(isset(array_column($nestedEmptyPlan['template_parts'], null, 'slug')['header']) && !str_contains($nestedEmptyPages['index.html']['canonical_block_markup'] ?? '', 'wp:navigation') && !str_contains($nestedEmptyPages['blog.html']['canonical_block_markup'] ?? '', 'wp:navigation'), 'An empty visual group inside page content does not hide unlabeled shared chrome.');
        },
    ),
);

$engineCarrierHeader = static function (string $title, bool $scroll): string {
    $header = '<!-- wp:group {"className":"masthead"} --><div class="wp-block-group masthead"><!-- wp:navigation --><!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:navigation-link {"label":"Blog","url":"/blog"} /--><!-- /wp:navigation --></div><!-- /wp:group -->';
    $header = $scroll
        ? '<!-- wp:custom/scroll-state {"className":"birdseye-header","config":"{\u0022thresholdPx\u0022:2}"} -->' . $header . '<!-- /wp:custom/scroll-state -->'
        : '<!-- wp:custom/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"birdseye-header"}}]} -->' . $header . '<!-- /wp:custom/layout-shell -->';
    return $header
        . '<!-- wp:group {"className":"main-wrap"} --><div class="wp-block-group main-wrap"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --><!-- wp:group {"className":"blocks-engine-empty-visual-group"} --><div class="wp-block-group blocks-engine-empty-visual-group"></div><!-- /wp:group --></div><!-- /wp:group -->';
};

$cases += array(
    'engine carrier wrappers preserve header identity' => array(
        $homeAndBlog,
        static function (TransformerResult $result, Closure $assert) use ($engineCarrierHeader, $pages): void {
            $engineCarrierResult = $result->toArray();
            foreach ($engineCarrierResult['source_reports']['compiled_site']['pages'] as &$engineCarrierPage) {
                $engineCarrierPage['block_markup'] = $engineCarrierHeader('index.html' === $engineCarrierPage['source_path'] ? 'Home' : 'Blog', 'index.html' === $engineCarrierPage['source_path']);
            }
            unset($engineCarrierPage);
            $engineCarrierPlan = (new WordPressSitePlan())->fromResult($engineCarrierResult);
            $engineCarrierPages = $pages($engineCarrierPlan);
            $assert(1 === count(array_filter($engineCarrierPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null))) && !str_contains($engineCarrierPages['index.html']['canonical_block_markup'] ?? '', 'wp:navigation') && !str_contains($engineCarrierPages['blog.html']['canonical_block_markup'] ?? '', 'wp:navigation'), 'Scroll-state and layout-shell carriers around the same unlabeled header still share one part, even when content contains an empty visual group.');
        },
    ),
);

// A menu authored as plain list links marks the served route with
// aria-current="page", so the same nested header differs on every route only by
// that page-scoped state. It must still cluster, and the shared part must not
// freeze any one route's selection.
$listMenu = static function (string $current): string {
    // A dropdown whose project links sit in a nested list beside a toggle: the
    // served project is marked current inside that nested list.
    $links = '';
    foreach (array('about.html' => 'About', 'team.html' => 'Team') as $href => $label) {
        $links .= '<li><a href="' . $href . '"' . ($href === $current ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
    }
    return '<div class="site"><header class="site-top"><div class="brand"><p>Studio Name</p></div><nav class="menu"><ul><li><a href="index.html"><div><p>Home</p></div></a></li><li><a href="index.html#work"><div><p>Work</p></div></a><button aria-label="More"><svg width="10" height="10" viewBox="0 0 16 11"><path d="M8 10.5L16 1.9 14.7.5 8 7.8 1.3.5 0 1.9z"></path></svg></button><ul>' . $links . '</ul></li></ul></nav></header><main><h1>' . $current . '</h1><p>Body for ' . $current . '</p></main></div>';
};

$cases += array(
    'plain list menu does not freeze current route' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $listMenu('index.html'),
            'about.html' => $listMenu('about.html'),
            'team.html' => $listMenu('team.html'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $listMenuPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $listMenuHeader = array_values(array_filter($listMenuPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $listMenuPages = $pages($listMenuPlan);
            $assert('inline_shared_shell' === ($listMenuHeader['placement']['kind'] ?? null) && str_contains($listMenuHeader['canonical_block_markup'] ?? '', 'Studio Name'), 'A nested header whose menu marks each route current still has one shared owner in place: ' . json_encode(array_column($listMenuPlan['diagnostics'], 'code')));
            $assert(1 !== preg_match('/\saria-current=/', $listMenuHeader['canonical_block_markup'] ?? ''), 'The shared part does not freeze one route\'s aria-current selection.');
            foreach (array('index.html', 'about.html', 'team.html') as $source) {
                $assert(!str_contains($listMenuPages[$source]['canonical_block_markup'] ?? '', 'Studio Name') && str_contains($listMenuPages[$source]['canonical_block_markup'] ?? '', 'Body for ' . $source), "{$source} keeps only its own content once the header is shared.");
            }
        },
    ),
);

// Hoisted into a template part, a nested footer leaves its page ancestors
// behind. An author rule that reached it through them keeps applying through
// the part wrapper, so the part keeps the containing block its layers rely on;
// a rule naming an ancestor the footer never sat under is not re-anchored.
$framed = static function (string $title): string {
    return '<!doctype html><html><head><style>#frame.mesh #site-foot{position:relative}.elsewhere #site-foot{color:red}#frame.mesh #content{padding:1px}</style></head><body>'
        . '<div id="frame" class="mesh"><header class="top"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>'
        . '<main id="content"><h1>' . $title . '</h1></main>'
        . '<footer id="site-foot"><div class="layer" style="position:absolute;inset:0;background:#333"></div><p>Shared footer</p></footer></div></body></html>';
};

$cases += array(
    'footer ancestor rules preserve containing block' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $framed('Home'),
            'about.html' => $framed('About'),
            'team.html' => $framed('Team'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $framedPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $framedFooter = array_values(array_filter($framedPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
            $contextCss = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($framedPlan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-'))));
            $assert('inline_shared_shell' === ($framedFooter['placement']['kind'] ?? null), 'The nested footer has a shared owner at its source position: ' . json_encode(array_column($framedPlan['diagnostics'], 'code')));
            $assert(str_contains($contextCss, '#frame.mesh #site-foot{position:relative}') && !str_contains($contextCss, ':has(> #site-foot)'), 'Ancestor selectors keep their original meaning without detached-context compensation: ' . $contextCss);
            $assert(!str_contains($contextCss, 'color:red') && !str_contains($contextCss, 'padding:1px'), 'Rules through ancestors the footer never sat under, or targeting other elements, are not re-anchored: ' . $contextCss);
        },
    ),
);

// A fixed page background that preceded the header in the source now renders
// after the header part, so the part restores the source paint order at zero
// specificity. A header that was first in its page needs no such rule.
$layered = static function (string $title, bool $backgroundFirst): string {
    $background = '<div class="page-bg" style="position:fixed;inset:0;background:#eee"></div>';
    return '<!doctype html><html><head><style>#frame #site-top{position:relative}</style></head><body><div id="frame">'
        . ($backgroundFirst ? $background : '')
        . '<header id="site-top"><nav><a href="index.html">Home</a><a href="about.html">About</a></nav></header>'
        . '<main id="content"><h1>' . $title . '</h1></main></div></body></html>';
};
$contextCssFor = static function (array $plan): string {
    return implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-context'))));
};

$cases += array(
    'background before header keeps paint order' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $layered('Home', true),
            'about.html' => $layered('About', true),
        )),
        static function (TransformerResult $result, Closure $assert) use ($contextCssFor): void {
            $layeredPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $layeredHeader = array_values(array_filter($layeredPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $layeredCss = $contextCssFor($layeredPlan);
            $assert('inline_shared_shell' === ($layeredHeader['placement']['kind'] ?? null), 'The layered header has one shared owner at the source position.');
            $assert(!str_contains($layeredCss, ':where(#site-top){z-index:1}'), 'Source paint order is retained without synthetic z-index compensation: ' . $layeredCss);
        },
    ),

    'header before background keeps paint order' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $layered('Home', false),
            'about.html' => $layered('About', false),
        )),
        static function (TransformerResult $result, Closure $assert) use ($contextCssFor): void {
            $layeredPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $layeredHeader = array_values(array_filter($layeredPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $layeredCss = $contextCssFor($layeredPlan);
            $assert('inline_shared_shell' === ($layeredHeader['placement']['kind'] ?? null), 'The layered header has one shared owner at the source position.');
            $assert(!str_contains($layeredCss, ':where(#site-top){z-index:1}'), 'Source paint order is retained without synthetic z-index compensation: ' . $layeredCss);
        },
    ),
);

// Shared chrome whose title size is restated by an id-targeted desktop media
// query. Each page's projection rewrites that rule onto a document-namespaced
// rich-text marker; identity strips those markers so the pages still cluster,
// and the last writer silently freezes the static 24px into the shared part.
// The part must keep the size each page actually rendered (23px at the
// desktop reference viewport), via stylesheet ownership rather than a frozen
// inline base.
$titleChrome = static function (string $title): string {
    return '<!doctype html><html><head><style>'
        . '.birdseye-header .logo a{font-size:24px;font-weight:600}'
        . '.birdseye-header .logo #site-title{display:block;max-width:400px;font-size:24px;font-weight:600}'
        . '@media screen and (min-width:767px){#site-title{font-size:23px !important}}'
        . '</style></head><body><div class="birdseye-header"><div class="nav-wrap"><div class="container">'
        . '<div class="logo"><a href="/index.html"><span id="site-title">Studio Name</span></a></div>'
        . '<div class="nav"><ul><li><a href="/index.html">Home</a></li><li><a href="/about.html">About</a></li></ul></div>'
        . '</div></div></div><main><h1>' . $title . '</h1><p>Body for ' . $title . '</p></main></body></html>';
};

$cases += array(
    'media-query title style stays global' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $titleChrome('Home'),
            'about.html' => $titleChrome('About'),
            'contact.html' => $titleChrome('Contact'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $titlePlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $titleHeader = array_values(array_filter($titlePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $titleMarkup = (string) ($titleHeader['canonical_block_markup'] ?? '');
            $assert('shared_shell' === ($titleHeader['placement']['kind'] ?? null) && str_contains($titleMarkup, 'Studio Name'), 'A repeated header whose title size is restated by a desktop media query still extracts as one shared part.');
            $assert(!preg_match('/font-size:24px/i', $titleMarkup), 'The shared part does not freeze the static 24px title size: ' . $titleMarkup);
            preg_match('/blocks-engine-richtext-[a-f0-9]+-\d+/', $titleMarkup, $titleMarker);
            $titleMarker = $titleMarker[0] ?? '';
            $titleGlobalCss = implode("\n", array_map(
                static fn(array $asset): string => (string) ($asset['content'] ?? ''),
                array_filter($titlePlan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && in_array('global', array_column($asset['scopes'] ?? array(), 'kind'), true))
            ));
            $assert('' !== $titleMarker && str_contains($titleGlobalCss, $titleMarker) && str_contains($titleGlobalCss, '23px'), 'The desktop-rendered 23px title rule is global and still addresses the shared part\'s rich-text marker: marker=' . $titleMarker . ' css=' . $titleGlobalCss);
            foreach (array('index.html', 'about.html', 'contact.html') as $source) {
                $assert(!str_contains($pages($titlePlan)[$source]['canonical_block_markup'] ?? '', 'Studio Name'), "{$source} keeps only its own content once the header is shared.");
            }
        },
    ),
);

$variantLinks = '<a href="/">Home</a><a href="/about">About</a><a href="/shop">Shop</a>';
$desktopVariantHeader = '<header id="site-header" class="site-header"><p class="brand">Example Band</p><details class="menu"><summary>Menu</summary>' . $variantLinks . '</details></header>';
$mobileVariantHeader = '<header id="site-header" class="site-header"><p class="brand">Example Band</p><nav aria-label="Site">' . $variantLinks . '</nav></header>';
$desktopVariantFooter = '<footer id="site-footer" class="site-footer"><p>Desktop colophon</p></footer>';
$mobileVariantFooter = '<footer id="site-footer" class="site-footer"><p>Mobile colophon</p></footer>';
$variantDocument = static function (string $title) use ($desktopVariantHeader, $mobileVariantHeader, $desktopVariantFooter, $mobileVariantFooter): string {
    $main = '<main><h1>' . $title . '</h1></main>';
    return '<div class="data-blocks-engine-capture-desktop-document"><div class="frame">' . $desktopVariantHeader . $main . $desktopVariantFooter . '</div></div>'
        . '<div class="data-blocks-engine-capture-mobile-document"><div class="frame">' . $mobileVariantHeader . $main . $mobileVariantFooter . '</div></div>';
};

$cases += array(
    'desktop and mobile variants stay in their source positions' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $variantDocument('Home'),
            'about.html' => $variantDocument('About'),
            'shop.html' => $variantDocument('Shop'),
            'notes.html' => '<main><h1>Notes</h1><p>Item 1</p></main>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $variantPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $variantWrites = $writes($variantPlan);
            $variantPages = $pages($variantPlan);
            $variantHeaderParts = array_values(array_filter($variantPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null) && in_array($part['placement']['kind'] ?? null, array('shared_shell', 'entry_shell'), true)));
            foreach (array('index.html' => 'front-page', 'about.html' => 'page', 'shop.html' => 'page') as $source => $template) {
                $markup = $variantPages[$source]['canonical_block_markup'] ?? '';
                $templateMarkup = ThemeTemplates::rendered($variantPlan)[$template] ?? '';
                $desktopAt = strpos($markup, 'data-blocks-engine-capture-desktop-document');
                $mobileAt = strpos($markup, 'data-blocks-engine-capture-mobile-document');
                $desktopMarkup = false !== $desktopAt ? substr($markup, $desktopAt, (false !== $mobileAt ? $mobileAt : strlen($markup)) - $desktopAt) : '';
                $mobileMarkup = false !== $mobileAt ? substr($markup, $mobileAt) : '';
                $templateBindsHeader = str_contains($templateMarkup, '"slug":"header"');
                $contentHeaderLandmarks = substr_count($markup, '"tagName":"header"') + substr_count($markup, '"area":"header"');
                $desktopHeaders = substr_count($desktopMarkup, '"tagName":"header"');
                $mobileHeaders = substr_count($mobileMarkup, '"tagName":"header"');
                $assert($templateBindsHeader && 0 === $contentHeaderLandmarks, "{$source} hoists viewport-partitioned header chrome into the template and leaves no header landmark in page content.");
                $assert(0 === $desktopHeaders && 0 === $mobileHeaders, "{$source} strips both variant header landmarks from page content.");
                $assert(str_contains($markup, '>' . ('index.html' === $source ? 'Home' : ('about.html' === $source ? 'About' : 'Shop')) . '</h1>'), "{$source} keeps its page title after chrome placement.");
            }
            $variantHeader = $variantHeaderParts[0] ?? array();
            $variantHeaderMarkup = (string) ($variantHeader['canonical_block_markup'] ?? '');
            $assert(1 === count($variantHeaderParts) && 'shared_shell' === ($variantHeader['placement']['kind'] ?? null) && 'responsive_variant_partition' === ($variantHeader['provenance']['reason'] ?? null), 'Divergent desktop and mobile headers that match across routes become one template-bound header part.');
            $assert(str_contains($variantHeaderMarkup, 'data-blocks-engine-capture-desktop-document') && str_contains($variantHeaderMarkup, 'data-blocks-engine-capture-mobile-document') && str_contains($variantHeaderMarkup, 'Menu') && str_contains($variantHeaderMarkup, 'Example Band'), 'The shared header part keeps each viewport\'s chrome behind the existing variant visibility class: ' . $variantHeaderMarkup);
            $assert(1 === substr_count(ThemeTemplates::rendered($variantPlan)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($variantWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && !str_contains($variantWrites['templates/page-notes.html']['payload']['data'] ?? '', '"slug":"header"'), 'Templates reference the shared header, and a route without that chrome stays excluded.');
            $assert(!str_contains($variantPages['notes.html']['canonical_block_markup'] ?? '', '"tagName":"header"'), 'A route without header chrome does not gain one.');
            $variantFooterParts = array_values(array_filter($variantPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null) && in_array($part['placement']['kind'] ?? null, array('shared_shell', 'entry_shell'), true)));
            $variantFooterMarkup = (string) (($variantFooterParts[0]['canonical_block_markup'] ?? ''));
            $assert(1 === count($variantFooterParts) && 'responsive_variant_partition' === ($variantFooterParts[0]['provenance']['reason'] ?? null) && str_contains($variantFooterMarkup, 'Desktop colophon') && str_contains($variantFooterMarkup, 'Mobile colophon') && str_contains($variantFooterMarkup, 'data-blocks-engine-capture-desktop-document') && str_contains($variantFooterMarkup, 'data-blocks-engine-capture-mobile-document'), 'Divergent desktop and mobile footers hoist into one visibility-partitioned footer part: ' . $variantFooterMarkup);
            foreach (array('index.html', 'about.html', 'shop.html') as $source) {
                $markup = $variantPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, '"tagName":"footer"') && !str_contains($markup, '"area":"footer"'), "{$source} keeps footer landmarks out of page content.");
            }
            $assert(1 === substr_count($variantWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"footer"') && !str_contains($variantWrites['templates/page-notes.html']['payload']['data'] ?? '', '"slug":"footer"'), 'The page template references the shared footer and the excluded route does not.');
        },
    ),
);

$partitionItem = static function (string $label, string $href, bool $paragraph): string {
    $inner = $paragraph ? '<div class="pad"><p class="label">' . $label . '</p></div>' : $label;
    return '<li class="item"><a href="' . $href . '">' . $inner . '</a></li>';
};
$partitionDocument = static function (string $title) use ($partitionItem): string {
    $desktop = '<header id="site-header" class="site-header"><p class="brand">Example Band</p><site-menu id="desktop-menu" class="desktop-menu"><nav aria-label="Site"><ul>'
        . $partitionItem('Home', '/', true) . $partitionItem('Journal', '/journal', true) . $partitionItem('Shop', '/shop#catalog', true)
        . '</ul></nav></site-menu></header>';
    $mobile = '<header id="site-header" class="site-header"><p class="brand">Example Band</p><nav class="mobile" aria-label="Site"><ul>'
        . $partitionItem('Home', '/', false) . $partitionItem('Journal', '/journal', false) . $partitionItem('Shop', '/shop', false)
        . '</ul></nav></header>';
    $main = '<main><h1>' . $title . '</h1></main>';
    return '<div class="data-blocks-engine-capture-desktop-document"><div class="frame">' . $desktop . $main . '<footer id="site-footer" class="site-footer"><p>Desktop colophon</p></footer></div></div>'
        . '<div class="data-blocks-engine-capture-mobile-document"><div class="frame">' . $mobile . $main . '<footer id="site-footer" class="site-footer"><p>Mobile colophon</p></footer></div></div>';
};

$cases += array(
    'viewport chrome partitions navigation by correspondence' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $partitionDocument('Home'),
            'journal.html' => $partitionDocument('Journal'),
            'shop.html' => $partitionDocument('Shop'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $partitionPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $partitionParts = array();
            foreach ($partitionPlan['template_parts'] as $part) $partitionParts[$part['area'] ?? ''] = $part;
            $partitionHeader = $partitionParts['header'] ?? array();
            $partitionFooter = $partitionParts['footer'] ?? array();
            $partitionHeaderMarkup = (string) ($partitionHeader['canonical_block_markup'] ?? '');
            $partitionMenus = array_values(array_filter($partitionPlan['menus'] ?? array(), static fn(array $menu): bool => is_string($menu['token'] ?? null) && is_string($menu['block_markup'] ?? null)));
            $assert('header' === ($partitionHeader['slug'] ?? null) && 'footer' === ($partitionFooter['slug'] ?? null) && 'responsive_variant_partition' === ($partitionHeader['provenance']['reason'] ?? null) && 'responsive_variant_partition' === ($partitionFooter['provenance']['reason'] ?? null), 'Viewport-partitioned chrome still extracts one shared header and footer when both viewports contain navigation: ' . json_encode(array_map(static fn(array $part): string => ($part['slug'] ?? '') . ':' . ($part['provenance']['reason'] ?? ''), $partitionPlan['template_parts'])));
            $assert(str_contains($partitionHeaderMarkup, 'data-blocks-engine-capture-desktop-document') && str_contains($partitionHeaderMarkup, 'data-blocks-engine-capture-mobile-document') && 2 <= substr_count($partitionHeaderMarkup, '<!-- wp:navigation '), 'The shared header keeps both viewport navigations.');
            $assert(2 === count($partitionMenus) && str_contains((string) ($partitionMenus[0]['block_markup'] ?? ''), '"label":"Home"') && str_contains((string) ($partitionMenus[0]['block_markup'] ?? ''), '"label":"Shop"'), 'Viewport menus preserve their distinct fragment destinations in separate navigation entities.');
            foreach ($partitionMenus as $menu) $assert(str_contains($partitionHeaderMarkup, '{{wordpress-site-plan:navigation:' . $menu['token'] . '}}'), 'Each viewport navigation binds its own declared content.');
            foreach (array('index.html', 'journal.html', 'shop.html') as $source) {
                $markup = $pages($partitionPlan)[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, '"tagName":"header"') && !str_contains($markup, '"tagName":"footer"'), "{$source} does not keep viewport chrome in page content.");
            }
            $partitionWrites = $writes($partitionPlan);
            $assert(1 === substr_count(ThemeTemplates::rendered($partitionPlan)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($partitionWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"footer"'), 'Templates bind the shared header and footer parts.');
        },
    ),
);

$equivalentDocument = static function (string $title, string $current, ?string $config, bool $markedLayer, string $brand = 'Acme'): string {
    $item = static function (string $href, string $label) use ($current): string {
        $classes = 'nav-item' . ('/' === $href ? ' nav-item--home' : '') . ($href === $current ? ' nav-item--active' : '');
        return '<a class="' . $classes . '" href="' . $href . '"' . ($href === $current ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    };
    $layer = '<div class="header-dropshadow" style="box-shadow:0px 19px 48px 41px"></div>';
    if ($markedLayer && null !== $config) $layer = '<div class="header-dropshadow" style="box-shadow:0px 19px 48px 41px" data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . htmlspecialchars($config, ENT_QUOTES) . '"></div>';
    $header = '<header id="header" class="site-header">' . $layer . '<a class="brand" href="/">' . $brand . '</a><nav class="header-nav-list">' . $item('/', 'Home') . $item('/services', 'Services') . $item('/contact', 'Contact') . '</nav><button class="burger" aria-label="Open Menu">Open Menu</button></header>';
    if (null !== $config) $header = str_replace('<header id="header" class="site-header">', '<header id="header" class="site-header" data-blocks-engine-scroll-state="true" data-blocks-engine-scroll-state-config="' . htmlspecialchars($config, ENT_QUOTES) . '">', $header);
    return '<!doctype html><html><body><div id="siteWrapper" class="site">' . $header . '<main><h1>' . $title . '</h1><p>Body for ' . $title . '</p></main><footer class="site-footer"><p>Shared colophon</p></footer></div></body></html>';
};
$equivalentConfig = static fn(string $height): string => '{"thresholdPx":2,"addClasses":["shrink"],"removeClasses":[],"styleTargets":[{"selector":":scope","properties":{"height":{"rest":"' . $height . '"}}}]}';

$cases += array(
    'equivalent stateful chrome shares resting part' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => $equivalentDocument('Home', '/', $equivalentConfig('161px'), true),
            'services.html' => $equivalentDocument('Services', '/services', $equivalentConfig('160px'), false),
            'contact.html' => $equivalentDocument('Contact', '/contact', null, false),
            'about.html' => $equivalentDocument('About', '/about', $equivalentConfig('161px'), false, 'Other brand'),
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages, $writes): void {
            $equivalentPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $equivalentWrites = $writes($equivalentPlan);
            $equivalentPages = $pages($equivalentPlan);
            $equivalentHeader = array_values(array_filter($equivalentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))[0] ?? array();
            $equivalentFooter = array_values(array_filter($equivalentPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)))[0] ?? array();
            $equivalentMenus = $equivalentPlan['menus'] ?? array();
            $equivalentHeaderMarkup = (string) ($equivalentHeader['canonical_block_markup'] ?? '');
            foreach ($equivalentMenus as $menu) if (str_contains($equivalentHeaderMarkup, '{{wordpress-site-plan:navigation:' . $menu['token'] . '}}')) $equivalentHeaderMarkup .= $menu['block_markup'];
            $assert('inline_shared_shell' === ($equivalentHeader['placement']['kind'] ?? null) && 'inline_shared_shell' === ($equivalentFooter['placement']['kind'] ?? null), 'An equivalent-document capture shares nested header and footer content in place even when a landmark is a scroll-state carrier on only some routes: ' . json_encode(array_column(array_filter($equivalentPlan['diagnostics'], static fn(array $diagnostic): bool => 'header' === ($diagnostic['area'] ?? null)), 'message')));
            // Delimiter JSON escapes `--` as WordPress core does; read it decoded.
            $equivalentHeaderMarkup = str_replace('\\u002d', '-', $equivalentHeaderMarkup);
            $assert(str_contains($equivalentHeaderMarkup, 'Acme') && str_contains($equivalentHeaderMarkup, 'Open Menu') && str_contains($equivalentHeaderMarkup, 'nav-item--home') && !str_contains($equivalentHeaderMarkup, 'nav-item--active') && !str_contains($equivalentHeaderMarkup, 'Other brand'), 'The shared header keeps the repeated brand, stable home marker, and menu toggle, not a divergent route\'s brand or one page\'s current flag.');
            $assert(1 === count($equivalentMenus) && str_contains((string) ($equivalentMenus[0]['block_markup'] ?? ''), '"label":"Home"') && str_contains((string) ($equivalentMenus[0]['block_markup'] ?? ''), '"url":"/services"'), 'Repeated equivalent header content becomes one shared navigation entity.');
            foreach (array('index.html' => 'Home', 'services.html' => 'Services', 'contact.html' => 'Contact') as $source => $title) {
                $markup = $equivalentPages[$source]['canonical_block_markup'] ?? '';
                $assert(!str_contains($markup, 'wp:navigation') && !str_contains($markup, 'Open Menu') && str_contains($markup, '>' . $title . '</h1>'), "{$source} keeps its content and does not duplicate the shared header navigation.");
            }
            $aboutHeader = array_values(array_filter($equivalentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null) && array('about.html') === ($part['placement']['source_paths'] ?? null)))[0] ?? array();
            // A header outside any content region is the page banner even
            // inside the site wrapper (#8746), so it is judged as a body-level
            // banner is: an anchored copy with the site header's layout that
            // differs only in what it shows stays route content; one whose
            // layout differs renders from its own variant part. Which member's
            // presentation the shared part adopts follows source-level shell
            // grouping, which differs across libxml versions, so either outcome
            // is valid here — but About's brand renders exactly once, and never
            // through the shared part.
            $aboutMarkup = (string) ($aboutHeader['canonical_block_markup'] ?? '');
            $aboutContent = (string) ($equivalentPages['about.html']['canonical_block_markup'] ?? '');
            $aboutTemplate = (string) ($equivalentWrites['templates/page-about.html']['payload']['data'] ?? '');
            $aboutDetail = array('header_parts' => array_map(static fn(array $part): array => array('slug' => $part['slug'] ?? null, 'sources' => $part['placement']['source_paths'] ?? null, 'reason' => $part['provenance']['reason'] ?? null), array_values(array_filter($equivalentPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)))));
            if (array() === $aboutHeader) {
                $assert(str_contains($aboutContent, 'Other brand') && !str_contains($aboutTemplate, 'wp:navigation'), 'A unique header with the site header\'s layout stays content without a single-use part or the shared navigation.', $aboutDetail);
            } else {
                $assert(str_contains($aboutMarkup, 'Other brand') && !str_contains($aboutMarkup, 'Acme') && str_contains($aboutMarkup, '{{wordpress-site-plan:navigation:' . ($equivalentMenus[0]['token'] ?? '') . '}}'), 'A unique header in another layout becomes the route\'s own variant part, rendering the shared navigation.', $aboutDetail);
                $assert(!str_contains($aboutContent, 'Other brand') && str_contains($aboutTemplate, '"slug":"' . ($aboutHeader['slug'] ?? '') . '"'), 'The About template binds its header variant and its content keeps no header.', $aboutDetail);
            }
            $assert(1 === substr_count(ThemeTemplates::rendered($equivalentPlan)['front-page'] ?? '', '"slug":"header"') && 1 === substr_count($equivalentWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"header"') && !isset($equivalentWrites['templates/page-services.html']) && 1 === substr_count($equivalentWrites['templates/page-about.html']['payload']['data'] ?? '', '"slug":"footer"') && !str_contains($equivalentWrites['templates/page-about.html']['payload']['data'] ?? '', '"slug":"header"') && 1 === substr_count($equivalentWrites['templates/page.html']['payload']['data'] ?? '', '"slug":"footer"'), 'The generic page template holds the shared chrome once for the routes that share it. The route with its own header gets its own template with its header variant and the shared footer.');
            $assert(!str_contains(ThemeTemplates::rendered($equivalentPlan)['front-page'] ?? '', 'data-blocks-engine-capture-desktop-document'), 'Equivalent-document extraction does not invent a responsive-variant partition.');
        },
    ),
);

// Footer copy is repeated inside two different authored wrappers. Keep both
// wrapper geometries in their source position while sharing only the identical
// paragraph; a genuinely different footer paragraph stays route-owned.
$footerVariant = static function (string $title, string $copy, bool $padded): string {
    $paragraph = '<!-- wp:paragraph {"style":{"spacing":{"margin":{"top":"0","right":"0","bottom":"0","left":"0"}}}} --><p style="margin-top:0;margin-right:0;margin-bottom:0;margin-left:0">' . $copy . '</p><!-- /wp:paragraph -->';
    $footerContent = $padded
        ? '<!-- wp:group {"tagName":"section","className":"footer-padding","style":{"spacing":{"padding":{"top":"32px","bottom":"32px"}}}} --><section class="wp-block-group footer-padding" style="padding-top:32px;padding-bottom:32px">' . $paragraph . '</section><!-- /wp:group -->'
        : '<!-- wp:group {"tagName":"section","className":"footer-standard"} --><section class="wp-block-group footer-standard">' . $paragraph . '</section><!-- /wp:group -->';
    return '<!-- wp:group --><div class="wp-block-group"><main><h1>' . $title . '</h1></main><!-- wp:consumer/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"widget-footer"}},{"tagName":"footer","attributes":{"class":"site-footer"}}]} -->'
        . '<div class="widget-footer"><footer class="site-footer">' . $footerContent . '</footer></div><!-- /wp:consumer/layout-shell --></div><!-- /wp:group -->';
};

$cases += array(
    'factor equal footer copy and keep differing wrappers' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<main><h1>Home</h1></main>',
            'about.html' => '<main><h1>About</h1></main>',
            'projects.html' => '<main><h1>Projects</h1></main>',
            'distinct.html' => '<main><h1>Distinct</h1></main>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($footerVariant, $pages): void {
            $footerFactorResult = $result->toArray();
            foreach ($footerFactorResult['source_reports']['compiled_site']['pages'] as &$page) {
                $page['block_markup'] = match ($page['source_path'] ?? '') {
                    'index.html' => $footerVariant('Home', 'Shared legal copy.', false),
                    'about.html' => $footerVariant('About', 'Shared legal copy.', false),
                    'projects.html' => $footerVariant('Projects', 'Shared legal copy.', true),
                    default => $footerVariant('Distinct', 'A genuinely different footer.', true),
                };
            }
            unset($page);
            $footerFactorPlan = (new WordPressSitePlan())->fromResult($footerFactorResult);
            $footerFactorPages = $pages($footerFactorPlan);
            $footerFactorPart = array_values(array_filter($footerFactorPlan['template_parts'], static fn(array $part): bool => 'footer-content' === ($part['slug'] ?? null)))[0] ?? array();
            $assert('inline_shared_shell' === ($footerFactorPart['placement']['kind'] ?? null) && 1 === substr_count($footerFactorPart['canonical_block_markup'] ?? '', 'Shared legal copy.'), 'One nested footer-content part owns the identical text across wrapper variants.');
            $assert(array() === array_filter(array('index.html', 'about.html', 'projects.html'), static fn(string $source): bool => !str_contains($footerFactorPages[$source]['canonical_block_markup'] ?? '', '"slug":"footer-content"')), 'Both shared-shell and page-owned footer wrappers reference the same editable inner part.');
            $assert(str_contains($footerFactorPages['projects.html']['canonical_block_markup'] ?? '', 'widget-footer') && str_contains($footerFactorPages['projects.html']['canonical_block_markup'] ?? '', 'site-footer'), 'Route-specific footer wrapper markup remains in page content around the shared part.');
            $assert(str_contains($footerFactorPages['projects.html']['canonical_block_markup'] ?? '', 'footer-padding') && str_contains($footerFactorPages['projects.html']['canonical_block_markup'] ?? '', 'padding-top:32px') && str_contains($footerFactorPages['projects.html']['canonical_block_markup'] ?? '', 'padding-bottom:32px'), 'Project footer wrapper retains its authored 32px vertical padding.');
            $assert(str_contains($footerFactorPages['distinct.html']['canonical_block_markup'] ?? '', 'A genuinely different footer.') && !str_contains($footerFactorPages['distinct.html']['canonical_block_markup'] ?? '', '"slug":"footer-content"'), 'A genuinely distinct footer remains page-owned.');
            WordPressSitePlan::assertValid($footerFactorPlan);
        },
    ),
);

// The combined SSI import can project one responsive footer into multiple
// wrapper-contract blocks in the same page document. Factor each matching
// inner paragraph while leaving those authored wrappers in place.
$combinedFooterArea = static function (string $copy, bool $padded): string {
    $paragraph = '<!-- wp:paragraph {"style":{"spacing":{"margin":{"top":"0","right":"0","bottom":"0","left":"0"}}}} --><p style="margin-top:0;margin-right:0;margin-bottom:0;margin-left:0">' . $copy . '</p><!-- /wp:paragraph -->';
    $inner = $padded
        ? '<!-- wp:group {"tagName":"section","className":"footer-padding","style":{"spacing":{"padding":{"top":"32px","bottom":"32px"}}}} --><section class="wp-block-group footer-padding" style="padding-top:32px;padding-bottom:32px">' . $paragraph . '</section><!-- /wp:group -->'
        : '<!-- wp:group {"tagName":"section","className":"footer-standard"} --><section class="wp-block-group footer-standard">' . $paragraph . '</section><!-- /wp:group -->';
    return '<!-- wp:ssi-stadimax-loop10/layout-shell {"wrappers":[{"tagName":"div","attributes":{"class":"widget widget-footer"}},{"tagName":"footer","attributes":{"class":"site-footer"}},{"tagName":"section","attributes":{"class":"footer-inner"}}]} -->'
        . '<div class="widget widget-footer"><footer class="site-footer"><section class="footer-inner">' . $inner . '</section></footer></div><!-- /wp:ssi-stadimax-loop10/layout-shell -->';
};

$cases += array(
    'factor matching footer copy inside each responsive wrapper' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<main><h1>Home</h1></main>',
            'about.html' => '<main><h1>About</h1></main>',
            'projects.html' => '<main><h1>Projects</h1></main>',
            'distinct.html' => '<main><h1>Distinct</h1></main>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($combinedFooterArea, $pages): void {
            $combinedFooterResult = $result->toArray();
            foreach ($combinedFooterResult['source_reports']['compiled_site']['pages'] as &$page) {
                $page['block_markup'] = '<!-- wp:group --><div class="wp-block-group"><main><h1>' . ($page['title'] ?? 'Page') . '</h1></main>'
                    . $combinedFooterArea('index.html' === ($page['source_path'] ?? '') || 'about.html' === ($page['source_path'] ?? '') || 'projects.html' === ($page['source_path'] ?? '') ? 'Shared responsive copy.' : 'A different responsive footer.', 'projects.html' === ($page['source_path'] ?? ''))
                    . $combinedFooterArea('index.html' === ($page['source_path'] ?? '') || 'about.html' === ($page['source_path'] ?? '') || 'projects.html' === ($page['source_path'] ?? '') ? 'Shared responsive copy.' : 'A different responsive footer.', 'projects.html' === ($page['source_path'] ?? ''))
                    . '</div><!-- /wp:group -->';
            }
            unset($page);
            $combinedFooterPlan = (new WordPressSitePlan())->fromResult($combinedFooterResult);
            $combinedFooterPages = $pages($combinedFooterPlan);
            $combinedFooterPart = array_values(array_filter($combinedFooterPlan['template_parts'], static fn(array $part): bool => 'footer-content' === ($part['slug'] ?? null)))[0] ?? array();
            $assert('inline_shared_shell' === ($combinedFooterPart['placement']['kind'] ?? null) && 'Shared responsive copy.' === trim(strip_tags($combinedFooterPart['canonical_block_markup'] ?? '')), 'Repeated responsive wrapper-contract regions share one editable inner-copy part.');
            foreach (array('index.html', 'about.html', 'projects.html') as $source) {
                $markup = $combinedFooterPages[$source]['canonical_block_markup'] ?? '';
                $assert(2 === substr_count($markup, '"slug":"footer-content"'), "{$source} replaces both equivalent responsive footer copies.");
            }
            $assert(str_contains($combinedFooterPages['projects.html']['canonical_block_markup'] ?? '', 'footer-padding') && str_contains($combinedFooterPages['projects.html']['canonical_block_markup'] ?? '', 'padding-top:32px') && str_contains($combinedFooterPages['projects.html']['canonical_block_markup'] ?? '', 'padding-bottom:32px'), 'Combined responsive factoring preserves project-specific footer section padding.');
            $assert(str_contains($combinedFooterPages['distinct.html']['canonical_block_markup'] ?? '', 'A different responsive footer.') && !str_contains($combinedFooterPages['distinct.html']['canonical_block_markup'] ?? '', '"slug":"footer-content"'), 'Distinct copy in repeated responsive footer regions remains page-owned.');
            WordPressSitePlan::assertValid($combinedFooterPlan);
        },
    ),
);

// A footer whose only child is a wrapper chain stays a footer group block:
// wrapper coalescing must not fold the landmark into a layout shell's wrapper
// list, where it loses its block identity and can no longer be shared.
$foldedFooterPage = static fn(string $title): string => '<div id="site-root"><main><h1>' . $title . '</h1></main><footer id="page-footer" class="page-footer"><section class="footer-band"><div class="footer-inner"><p>Shared colophon.</p><p>Second line.</p></div></section></footer></div>';

$cases += array(
    'footer landmark survives wrapper coalescing' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $foldedFooterPage('Home'), 'about.html' => $foldedFooterPage('About'), 'projects.html' => $foldedFooterPage('Projects'))),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $foldedFooterResult = $result->toArray();
            $foldedFooterPlan = $foldedFooterResult['source_reports']['wordpress_site_plan'];
            $foldedFooterPart = array_values(array_filter($foldedFooterPlan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null) && 'inline_shared_shell' === ($part['placement']['kind'] ?? null)))[0] ?? array();
            $assert(array() !== $foldedFooterPart && str_contains($foldedFooterPart['canonical_block_markup'] ?? '', 'footer-band'), 'A footer landmark wrapping a wrapper chain is extracted as the shared footer part.');
            foreach ($foldedFooterResult['source_reports']['compiled_site']['pages'] as $page) $assert(str_contains($page['block_markup'], '"anchor":"page-footer"') && str_contains($page['block_markup'], '"tagName":"footer"'), "{$page['source_path']} keeps its footer as a group block rather than a folded layout-shell wrapper.");
            foreach ($pages($foldedFooterPlan) as $source => $row) $assert(!str_contains($row['canonical_block_markup'] ?? '', 'Shared colophon.') && str_contains($row['canonical_block_markup'] ?? '', 'site-root'), "{$source} hands its footer to the shared part and keeps its own wrappers.");
            WordPressSitePlan::assertValid($foldedFooterPlan);
        },
    ),
);

$cases += array(
    'entry shell on fallback templates but not on the captured bare route' => array(
        require dirname(__DIR__) . '/fixtures/entry-only-shell.php',
        static function (TransformerResult $result, Closure $assert) use ($rawPages, $writes): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $parts = array_column($plan['template_parts'], null, 'slug');
            $fallbacks = array('index', 'search', 'archive', '404', 'single', 'front-page', 'page');
            foreach (array('header', 'footer') as $area) {
                $placement = $parts[$area]['placement'] ?? array();
                $assert('shared_shell' === ($placement['kind'] ?? null), "The entry {$area} is a shared shell part.");
                $assert(array() === array_diff($fallbacks, $placement['template_slugs'] ?? array()), "The plan binds the {$area} to all fallback lifecycles and the front page.", $placement);
                $assert(array('page-about') === ($placement['excluded_template_slugs'] ?? array()), "Only the bare About route is excluded from the {$area}.");
            }

            $themeWrites = $writes($plan);
            foreach (array_merge($fallbacks, array('authored-page')) as $slug) {
                $markup = $themeWrites["templates/{$slug}.html"]['payload']['data'] ?? null;
                // The theme can omit query/post templates and reuse page.html for the front page.
                if (null === $markup && in_array($slug, array('search', 'archive', 'single', 'front-page'), true)) continue;
                $assert(is_string($markup) && 1 === substr_count($markup, 'wp:template-part {"slug":"header"') && 1 === substr_count($markup, 'wp:template-part {"slug":"footer"'), "{$slug}.html references both shell parts once.");
            }
            $about = $themeWrites['templates/page-about.html']['payload']['data'] ?? '';
            $assert(str_contains($about, 'wp:post-content') && !str_contains($about, 'wp:template-part'), 'The captured About route has a shell-less override.');
            $aboutContent = $rawPages($plan)['about.html']['canonical_block_markup'] ?? '';
            $assert(str_contains($aboutContent, 'Bare about page without any site chrome.') && !str_contains($aboutContent, 'wp:template-part'), 'The captured About content also stays shell-less.');
            WordPressSitePlan::assertValid($plan);
        },
    ),
    'entry-only chrome inside an occurrence-owned wrapper' => array(
        array('entrypoint' => 'index.html', 'files' => array(
            'index.html' => '<!doctype html><html><body><div id="root"><div class="app"><header id="entry-head" class="entry-head" style="border-top:2px solid #111"><nav><a href="#top">Brand</a><a href="#story">Story</a><a href="notes/index.html">Notes</a></nav></header><main><h1>Entry home</h1><p>Entry body copy.</p></main><footer id="entry-foot" class="entry-foot" style="border-top:1px solid #333"><p>Entry footer copy.</p></footer></div></div></body></html>',
            'notes/index.html' => '<!doctype html><html><body><div id="root"><section><h2>Notes</h2><p>Bare notes page.</p></section></div></body></html>',
            'legal/index.html' => '<!doctype html><html><body><div id="root"><section><h2>Legal</h2><p>Bare legal page.</p></section></div></body></html>',
        )),
        static function (TransformerResult $result, Closure $assert) use ($pages): void {
            $entryOnlyResult = $result->toArray();
            $entryOnlyPlan = $entryOnlyResult['source_reports']['wordpress_site_plan'];
            $entryOnlyPages = $pages($entryOnlyPlan);
            $entryOnlyParts = array_values(array_filter($entryOnlyPlan['template_parts'], static fn(array $part): bool => in_array($part['area'] ?? null, array('header', 'footer'), true)));
            $assert(2 === count($entryOnlyParts), 'Entry-only header and footer chrome becomes two template parts.');
            $assert(2 === count(array_filter($entryOnlyParts, static fn(array $part): bool => 'inline_shared_shell' === ($part['placement']['kind'] ?? null))), 'The entry page is nested in a root wrapper, so both parts are bound at their source position.');
            $entryPageMarkup = $entryOnlyPages['index.html']['canonical_block_markup'] ?? '';
            $assert(str_contains($entryPageMarkup, '"slug":"header"') && str_contains($entryPageMarkup, '"slug":"footer"') && str_contains($entryPageMarkup, 'Entry body copy.') && !str_contains($entryPageMarkup, 'Entry footer copy.') && !str_contains($entryPageMarkup, 'Brand'), 'The entry page references the header and footer parts and keeps only the main content.');
            foreach ($entryOnlyParts as $part) $assert(str_contains($part['canonical_block_markup'] ?? '', 'entry-head') || str_contains($part['canonical_block_markup'] ?? '', 'Entry footer copy.'), 'Each extracted part holds the chrome that left the page.');
            foreach (array('notes/index.html', 'legal/index.html') as $barePath) $assert(!str_contains($entryOnlyPages[$barePath]['canonical_block_markup'] ?? '', 'wp:template-part'), "{$barePath} does not get chrome it never had.");
            WordPressSitePlan::assertValid($entryOnlyPlan);
        },
    ),
);

$document = static fn(string $title): string => '<!doctype html><html><head><style>body{margin:0}.frame{height:100vh;display:flex;flex-direction:column}.frame>main{flex:1}.frame>header{height:72px}.frame>footer{height:48px}</style></head><body><div class="frame"><header class="masthead"><nav><a href="/">Home</a><a href="/about">About</a></nav></header><main><h1>' . $title . '</h1></main><footer class="colophon"><p>Shared footer</p></footer></div></body></html>';

$cases += array(
    'flex frame contains shared parts and page content' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $document('Home'), 'about.html' => $document('About'), 'team.html' => $document('Team'))),
        static function (TransformerResult $result, Closure $assert): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $parts = array_column($plan['template_parts'], null, 'slug');
            $assert(isset($parts['header'], $parts['footer']) && 'inline_shared_shell' === $parts['header']['placement']['kind'] && 'inline_shared_shell' === $parts['footer']['placement']['kind'], 'Nested shared header and footer retain occurrence-owned placement.');
            $assert(3 === count($parts['header']['placement']['source_paths']) && 3 === count($parts['footer']['placement']['source_paths']), 'Shared ownership accounts for every applicable route.');
            $runtime = new Runtime();
            // The frame element stays the flex parent of header, main and footer. It lives
            // in the template now, so the page content holds only the main block.
            $templates = ThemeTemplates::rendered($plan);
            foreach (array('front-page', 'page') as $slug) {
                $found = false;
                $walk = static function (array $blocks) use (&$walk, &$found, $assert, $slug): void {
                    foreach ($blocks as $block) {
                        if (str_contains((string) ($block['attrs']['className'] ?? ''), 'frame') || 'custom/layout-shell' === ($block['blockName'] ?? '')) {
                            $children = array_values(array_filter($block['innerBlocks'], static fn(array $child): bool => null !== $child['blockName']));
                            $names = array_map(static fn(array $child): string => 'core/template-part' === $child['blockName'] ? (string) $child['attrs']['slug'] : (string) $child['blockName'], $children);
                            if (array('header', 'core/post-content', 'footer') === $names) $found = true;
                        }
                        $walk($block['innerBlocks'] ?? array());
                    }
                };
                $walk($runtime->parseBlocks($templates[$slug]));
                $assert($found, $slug . ' template keeps header, post-content and footer under the original flex parent in source order.');
            }
            foreach ($plan['pages'] as $page) {
                $assert(!str_contains($page['canonical_block_markup'], 'wp:template-part') && !str_contains($page['canonical_block_markup'], 'frame'), $page['source_path'] . ' content holds only the page-specific main block.');
                $assert(str_contains($page['canonical_block_markup'], '"tagName":"main"'), $page['source_path'] . ' keeps its main block.');
            }
        },
    ),
);

$twoLinkPage = static fn(string $title): string => '<style>a{text-decoration:none}</style><div class="frame"><header><nav><a href="index.html">Home</a><a href="about.html">About</a></nav><details><summary>Menu</summary><nav class="mobile"><a href="index.html">Home</a><a href="about.html">About</a></nav></details></header><main><h1>' . $title . '</h1></main><footer><p>Shared footer</p></footer></div>';

$cases += array(
    'two-link details menu retains author decoration' => array(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $twoLinkPage('Home'), 'about.html' => $twoLinkPage('About'))),
        static function (TransformerResult $result, Closure $assert): void {
            $twoLink = $result->toArray()['source_reports']['wordpress_site_plan'];
            $assert(isset(array_column($twoLink['template_parts'], null, 'slug')['header']), 'A two-link header does not fragment because current-state cleanup deleted its resting text decoration.');
            $assert(1 === count($twoLink['menus']), 'Equivalent primary and details-owned menus share one presentation-preserving entity.');
            $assert(str_contains($twoLink['menus'][0]['block_markup'], '"textDecoration":"none"'), 'Resting author presentation survives current-route normalization.');
        },
    ),
);

// An unlabeled masthead (a leading sibling holding the menu) shares its page
// wrapper with content that carries its own <footer> landmark. Each page marks
// its own menu item with authored route state: a state id in place of the
// item's id, and a current class on a submenu item.
$menu = static function (string $current): string {
    $html = '<ul class="menu">';
    foreach (array('index' => 'Home', 'about' => 'About', 'contact' => 'Contact') as $slug => $label) {
        $html .= '<li id="' . ($slug === $current ? 'active' : 'item-' . $slug) . '" class="menu-item"><a href="/' . $slug . '.html" class="menu-link">' . $label . '</a></li>';
    }
    $html .= '<li id="item-work" class="menu-item"><a href="/work.html" class="menu-link">Work</a><ul class="submenu">';
    foreach (array('alpha' => 'Alpha', 'beta' => 'Beta', 'gamma' => 'Gamma') as $slug => $label) {
        $html .= '<li id="sub-' . $slug . '" class="submenu-item' . ($slug === $current ? ' submenu-current' : '') . '"><a href="/' . $slug . '.html" class="submenu-link">' . $label . '</a></li>';
    }
    return $html . '</ul></li></ul>';
};
$page = static fn(string $current, string $title, string $brand = 'Brand'): string => '<!doctype html><html><head><style>.masthead{background:#222}.menu-link{color:#fff;padding:4px}.submenu-link{color:#ccc}</style></head><body><div class="wrapper"><div class="masthead"><p class="brand">' . $brand . '</p><nav class="primary">' . $menu($current) . '</nav></div><div class="canvas"><h1>' . $title . '</h1><p>' . $title . ' body copy.</p><footer class="colophon"><p>Colophon</p></footer></div></div></body></html>';
$titles = array('index' => 'Home', 'about' => 'About', 'contact' => 'Contact', 'alpha' => 'Alpha', 'beta' => 'Beta', 'gamma' => 'Gamma');
$files = array();
foreach ($titles as $slug => $title) $files[$slug . '.html'] = $page($slug, $title);
// A genuinely different masthead stays route-owned.
$files['work.html'] = $page('work', 'Work', 'Other brand');

$cases += array(
    'unlabeled masthead strips authored current-item state' => array(
        array('entrypoint' => 'index.html', 'files' => $files),
        static function (TransformerResult $result, Closure $assert) use ($titles): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            WordPressSitePlan::assertValid($plan);
            $pages = array_column($plan['pages'], null, 'source_path');
            $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null) && 'route_variant' !== ($part['provenance']['reason'] ?? null)));
            $workHeaders = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null) && 'route_variant' === ($part['provenance']['reason'] ?? null)));
            $footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));

            $assert(1 === count($headers) && 'extracted' === ($headers[0]['provenance']['decision'] ?? null), 'Mastheads that differ only in authored route state share one header template part: ' . json_encode(array_column($plan['diagnostics'], 'code')));
            $assert(1 === count($footers), 'The nested footer landmark is still shared alongside the unlabeled masthead.');
            // Different masthead presentation still shares the same ordered menu items.
            $shared = array_values(array_filter($plan['menus'], static fn(array $menu): bool => str_contains((string) $headers[0]['canonical_block_markup'], '{{wordpress-site-plan:navigation:' . $menu['token'] . '}}')));
            $assert(1 === count($plan['menus']) && 1 === count($shared), 'One navigation entity serves every shared route instead of one copy per page: ' . count($plan['menus']));
            $menuMarkup = (string) $shared[0]['block_markup'];
            $assert(!str_contains($menuMarkup, 'blocks-engine-current-navigation-item') && !str_contains($menuMarkup, '"anchor":"active"') && !str_contains($menuMarkup, 'submenu-current'), 'The shared menu freezes no route selection.');
            preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $menuMarkup, $links);
            $assert(6 === count($links[1]) && array() === array_filter($links[1], static fn(string $attrs): bool => !isset(json_decode($attrs, true)['metadata']['blocksEngineNavigationAnchor'])), 'The selected item renders through an anchor subject like its resting peers: ' . $menuMarkup);
            // The footer sits beside the content, one wrapper below the masthead.
            $rendered = ThemeTemplates::rendered($plan);
            foreach ($titles as $slug => $title) {
                $content = (string) ($pages[$slug . '.html']['canonical_block_markup'] ?? '');
                $assert(!str_contains($content, 'wp:template-part'), "{$slug}.html leaves the shared parts to its template: {$content}");
                $markup = str_replace('<!-- wp:post-content {"className":"blocks-engine-frame-content"} /-->', $content, $rendered['index' === $slug ? 'front-page' : 'page']);
                $assert(!isset($rendered['page-' . $slug]) && 1 === substr_count($markup, '"slug":"header"') && 1 === substr_count($markup, '"slug":"footer"') && !str_contains($markup, '<!-- wp:navigation ') && !str_contains($markup, 'Brand') && str_contains($markup, $title . ' body copy.'), "{$slug}.html binds the shared header and keeps its content: {$markup}");
            }
            $work = (string) ($pages['work.html']['canonical_block_markup'] ?? '');
            $assert(0 === count($workHeaders), 'A genuinely different masthead does not become a single-use part.');
            $workTemplate = implode('', array_column(array_filter($plan['templates'], static fn(array $template): bool => ($pages['work.html']['route_template'] ?? 'page') === $template['slug']), 'canonical_block_markup'));
            $assert(!str_contains($work . $workTemplate, '"slug":"header"') && str_contains($work . $workTemplate, 'Other brand') && str_contains($work, 'Work body copy.'), 'The unique masthead remains route-owned, inline in its content or template frame.');
        },
    ),
);

// Converted chrome: a nested menu is disclosed (`open`) only on the routes it
// holds, and its authored current item renders without the anchor subject
// its resting siblings use, carrying stand-in line-height/box markers instead.
$box = 'blocks-engine-navigation-link-box-' . str_repeat('b', 64);
$lineHeight = 'blocks-engine-navigation-anchor-line-height-' . str_repeat('c', 64);
$chrome = static function (string $current) use ($box, $lineHeight): string {
    $markup = '<!-- wp:group {"className":"masthead"} --><div class="wp-block-group masthead"><!-- wp:paragraph --><p><a href="/">Brand</a></p><!-- /wp:paragraph -->';
    $markup .= '<!-- wp:navigation {"className":"submenu' . ('none' === $current ? '' : ' open') . '","overlayMenu":"never"} -->';
    foreach (array('one' => 'One', 'two' => 'Two', 'three' => 'Three') as $sub => $label) {
        $markup .= $sub === $current
            ? '<!-- wp:navigation-link {"anchor":"sub-' . $sub . '","className":"submenu-item submenu-link ' . $lineHeight . ' blocks-engine-navigation-link-color-states-1 ' . $box . ' blocks-engine-current-navigation-item","label":"' . $label . '","url":"/' . $sub . '","kind":"custom"} /-->'
            : '<!-- wp:navigation-link {"anchor":"sub-' . $sub . '","className":"submenu-item","metadata":{"blocksEngineNavigationAnchor":{"style":"","className":"submenu-link"}},"label":"' . $label . '","url":"/' . $sub . '","kind":"custom"} /-->';
    }
    return $markup . '<!-- /wp:navigation --></div><!-- /wp:group -->';
};
$resting = ChromeIdentity::markup($chrome('none'));

$cases += array(
    'resting identity for one' => array(
        $chrome('one'),
        static function (string $input, Closure $assert) use ($resting): void {
            $assert($resting === ChromeIdentity::markup($input), 'Chrome serving one has the resting chrome identity.');
        },
        'compile' => false,
    ),

    'resting identity for two' => array(
        $chrome('two'),
        static function (string $input, Closure $assert) use ($resting): void {
            $assert($resting === ChromeIdentity::markup($input), 'Chrome serving two has the resting chrome identity.');
        },
        'compile' => false,
    ),

    'resting identity for three' => array(
        $chrome('three'),
        static function (string $input, Closure $assert) use ($resting): void {
            $assert($resting === ChromeIdentity::markup($input), 'Chrome serving three has the resting chrome identity.');
        },
        'compile' => false,
    ),

    'different menu label has distinct identity' => array(
        str_replace('"Two"', '"Portfolio"', $chrome('none')),
        static function (string $input, Closure $assert) use ($resting): void {
            $assert($resting !== ChromeIdentity::markup($input), 'A different menu label is a different chrome identity.');
        },
        'compile' => false,
    ),

    'disclosure unrelated to current route is structural' => array(
        str_replace('"className":"submenu"', '"className":"submenu open"', $chrome('none')),
        static function (string $input, Closure $assert): void {
            $assert(str_contains(ChromeIdentity::markup($input), 'open'), 'Disclosure state on a menu that does not hold the served route stays part of the identity.');
        },
        'compile' => false,
    ),
);

// An authored current submenu omits the resting colour marker its siblings
// share; identity recovers it from siblings with the same classes, whatever
// order the source listed them in.
$color = 'blocks-engine-navigation-link-color-' . str_repeat('d', 64);
$submenus = static function (bool $current) use ($color): string {
    $markup = '<!-- wp:navigation {"className":"menu","overlayMenu":"never"} -->';
    foreach (array('A', 'B') as $label) {
        $classes = 'z-item a-item blocks-engine-navigation-link-color-states-1 ' . ($current && 'A' === $label ? 'blocks-engine-current-navigation-item' : $color);
        $markup .= '<!-- wp:navigation-submenu {"className":"' . $classes . '","label":"' . $label . '","url":"/' . strtolower($label) . '","kind":"custom"} --><!-- wp:navigation-link {"className":"leaf","label":"' . $label . ' leaf","url":"/' . strtolower($label) . '-leaf","kind":"custom"} /--><!-- /wp:navigation-submenu -->';
    }
    return $markup . '<!-- /wp:navigation -->';
};

$cases += array(
    'current submenu recovers resting sibling color' => array(
        array($submenus(false), $submenus(true)),
        static function (array $input, Closure $assert): void {
            $assert(ChromeIdentity::markup($input[0]) === ChromeIdentity::markup($input[1]), 'An authored current submenu has its resting siblings\' identity.');
        },
        'compile' => false,
    ),

    'shared navigation restores selected item anchor subject' => array(
        $chrome('two'),
        static function (string $input, Closure $assert): void {
            $part = RestingNavigation::markup($input);
            preg_match('/<!-- wp:navigation-link (\{[^>]*"label":"Two"[^>]*\}) \/-->/', $part, $two);
            $twoAttrs = json_decode($two[1] ?? 'null', true) ?? array();
            $twoClasses = preg_split('/\s+/', (string) ($twoAttrs['className'] ?? '')) ?: array();
            $assert(!str_contains($part, 'submenu open') && in_array('submenu-item', $twoClasses, true) && !in_array('submenu-link', $twoClasses, true) && !in_array('blocks-engine-current-navigation-item', $twoClasses, true) && array('style' => '', 'className' => 'submenu-link') === ($twoAttrs['metadata']['blocksEngineNavigationAnchor'] ?? null), 'The shared part freezes neither the disclosed menu nor the selected item; the item renders through its siblings\' anchor subject: ' . $part);
        },
        'compile' => false,
    ),
);

// Shared chrome linking to sections of one route (`/index.html#services`)
// names those sections, not that page. The route holding the sections and
// every other route compile one header identity, so it stays one template part.
// Routes sit under the capture's `website/` root, as importable captures do.
$sectionHeader = '<header class="top"><div class="bar"><a href="/index.html" class="brand">Brand</a>'
    . '<nav aria-label="Main" class="desktop"><a href="/index.html#services" class="link">Services</a><a href="/index.html#reviews" class="link">Reviews</a></nav>'
    . '<button type="button" class="toggle" aria-expanded="false" aria-controls="drawer" data-blocks-engine-capture-dialog-trigger="drawer" aria-haspopup="menu">Menu</button></div>'
    . '<nav id="drawer" aria-label="Mobile" class="drawer" hidden data-blocks-engine-capture-dialog-panel="drawer"><ul class="items">'
    . '<li><a href="/index.html#services" class="item">Services</a></li><li><a href="/index.html#reviews" class="item">Reviews</a></li>'
    . '<li class="cta"><a href="tel:+15550100" class="call">Call us</a></li></ul></nav></header>';
$sectionPage = static fn(string $main): string => '<!doctype html><html><head><style>'
    . '.bar{display:flex;justify-content:space-between}.desktop{display:none;gap:2rem}.link{color:#555;font-size:14px;font-weight:500;line-height:20px}.link:hover{color:#000}'
    . '.toggle{display:inline-flex}.drawer{padding:1rem}.item{display:block;padding:12px;font-size:16px;font-weight:500}.item:hover{background:#eee}'
    . '.call{display:inline-flex;width:100%;height:44px;background:#c00;color:#fff;font-weight:500}'
    . '@media (min-width:768px){.desktop{display:flex}.toggle,.drawer{display:none}}</style></head><body>'
    . $sectionHeader . '<main>' . $main . '</main><footer><p>Footer</p></footer></body></html>';

$cases += array(
    'responsive header links to sections on another route' => array(
        array('entrypoint' => 'website/index.html', 'files' => array(
            'website/index.html' => $sectionPage('<section id="services"><h2>Services</h2></section><section id="reviews"><h2>Reviews</h2></section>'),
            'website/privacy/index.html' => $sectionPage('<h1>Privacy</h1><p>Policy text.</p>'),
        )),
        static function (TransformerResult $result, Closure $assert): void {
            $sectionPlan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $sectionHeaders = array_values(array_filter($sectionPlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
            $assert(1 === count($sectionHeaders) && 'extracted' === ($sectionHeaders[0]['provenance']['decision'] ?? null), 'A header linking to sections of one route is one shared header on every route: ' . json_encode(array_column($sectionPlan['diagnostics'], 'code')));
            foreach ($sectionPlan['pages'] as $sectionPageRow) {
                $assert(!str_contains((string) ($sectionPageRow['canonical_block_markup'] ?? ''), '"label":"Services"'), 'The shared header leaves no copy in ' . $sectionPageRow['source_path'] . '.');
            }
        },
    ),
);

// Placeholders a review found going home: a brand color, a partner's logo and a social network are not the brand.
foreach (array(
    'brand color on a menu link' => array('<nav><a class="hover:text-brand" href="#">Blog</a><a href="#work">Work</a></nav>', 'Foot'),
    'brand shade on a menu link' => array('<nav><a class="text-gray-500 hover:text-brand-600" href="#">Careers</a><a href="#work">Work</a></nav>', 'Foot'),
    'brand color on a button' => array('<a class="btn bg-brand" href="#">Get started</a>', 'Foot'),
    'brand color on legal links' => array('Site', '<p><a class="hover:text-brand" href="#">Privacy</a> <a class="hover:text-brand" href="#">Terms</a></p>'),
    'logo of a partner' => array('Site', '<div class="partners"><a class="partner-logo" href="#"><img src="https://example.com/visa.png" alt="Visa"></a></div>'),
    'logo of a partner named in the title' => array('<template><a class="logo" href="#">Design</a></template><a class="brand" href="#top">Acme Home</a>', '<a class="logo" href="#">Design</a>'),
    'logo of a network named by its label' => array('Site', '<p><a class="logo" aria-label="Instagram" href="#">IG</a></p>'),
    'brand color inside a bound form' => array('Site', $signup('Agree to our <a class="text-brand underline" href="#">Privacy Policy</a>')),
) as $name => [$header, $footer]) {
    $cases['entry chrome placeholder: ' . $name] = array(
        $onePage($header, $footer),
        static function (TransformerResult $result, Closure $assert) use ($shellLinks): void {
            $plan = $result->toArray()['source_reports']['wordpress_site_plan'];
            $links = $shellLinks($plan);
            $assert(in_array('#', $links, true) && !in_array('/', $links, true), 'The placeholder stays inert.', $links);
            $assert(!in_array('runtime_entity_binding_unanchored', array_column($plan['diagnostics'], 'code'), true), 'No runtime binding is dropped.', $plan['diagnostics']);
        },
    );
}

$runCases($cases);
echo "shared-shell-extraction: ok\n";
