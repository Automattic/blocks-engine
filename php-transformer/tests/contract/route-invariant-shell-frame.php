<?php
declare(strict_types=1);

/**
 * A headingless page whose only shell reference sits at the edge of a
 * sole-child wrapper chain moves that chain to the templates when every route
 * repeats it: a footer ending the chain (#5213), or a header leading it. Blocks
 * beside the chain that every route repeats (a background video) move with it,
 * and a route that keeps a header of its own does not hold the others back.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
// A fixed video comes before the site frame, and the header is a plain box.
$framed = static fn(string $copy, string $extra = '', string $items = ''): string => '<!doctype html><html><head><style>.backdrop{position:fixed;min-width:100%;min-height:100%;z-index:-1}.site-frame{margin:20px}.masthead{padding:20px}.menu{display:flex;gap:24px;list-style:none}.body{padding:30px}</style></head><body><video class="backdrop" autoplay muted loop src="/waves.webm"></video><div class="site-frame' . $extra . '"><div class="masthead" id="header"><p>Harbour Lights</p><ul class="menu"><li><a href="/index.html">Home</a></li><li><a href="/about.html">About</a></li><li><a href="/contact.html">Contact</a></li>' . $items . '</ul></div><div class="body"><p>' . $copy . '</p></div></div></body></html>';
$cases = array(
    'footer ending the chain' => array(
        'slug' => 'footer',
        'wrappers' => array('site-wrapper', 'site-main', 'inner'),
        'document' => static fn(string $copy, string $extra = ''): string => '<!doctype html><html><head><style>.site-wrapper{min-height:100vh;padding:24px}.site-main{max-width:640px;margin:auto}.inner{display:flex;flex-direction:column;gap:20px}.inner>section{padding:30px}footer{padding:12px}</style></head><body><div class="site-wrapper"><div class="site-main"><div class="inner' . $extra . '"><section><p>' . $copy . '</p></section><section><p>More ' . $copy . '</p></section><footer><p>Shared footer</p></footer></div></div></div></body></html>',
    ),
    // The site header is the first child of a page-wide records wrapper that
    // also holds every content section, and no route has a heading or main.
    'header leading the chain' => array(
        'slug' => 'header',
        'wrappers' => array('site-records'),
        'document' => static fn(string $copy, string $extra = ''): string => '<!doctype html><html><head><style>.site-records{display:block}.rec{padding:40px 0;background:#fff3ec}.menu{display:flex;gap:24px;list-style:none}</style></head><body><div id="all-records" class="site-records' . $extra . '"><header id="site-header" class="site-records"><div class="rec"><ul class="menu"><li><a href="/index.html">Home</a></li><li><a href="/about.html">About</a></li><li><a href="/contact.html">Contact</a></li></ul></div></header><div class="rec"><p>' . $copy . '</p></div></div></body></html>',
    ),
    'header leading a chain beside a background video' => array(
        'slug' => 'header',
        'wrappers' => array('site-frame'),
        'beside' => 'backdrop',
        'document' => $framed,
        'own_header' => array_map(static fn(string $extra): string => $framed('Members', $extra, '<li><a href="/join.html">Join</a></li><li><a href="/rules.html">Rules</a></li>'), array('', ' different')),
    ),
);
foreach ($cases as $name => $case) {
    $document = $case['document'];
    $files = array('index.html' => $document('Welcome'), 'about.html' => $document('About'), 'contact.html' => $document('Contact'));
    $plan = $compile($files);
    WordPressSitePlan::assertValid($plan);
    foreach ($plan['pages'] as $page) {
        if (str_contains($page['canonical_block_markup'], 'wp:template-part')) throw new RuntimeException($name . ': page content carries no shell reference: ' . $page['source_path']);
        foreach ($case['wrappers'] as $wrapper) if (str_contains($page['canonical_block_markup'], $wrapper)) throw new RuntimeException($name . ': only page-specific sections belong in post content: ' . $page['source_path']);
    }
    if (isset($case['beside'])) {
        foreach ($plan['pages'] as $page) if (str_contains($page['canonical_block_markup'], $case['beside'])) throw new RuntimeException($name . ': the block beside the chain leaves post content: ' . $page['source_path']);
        if (1 !== count(array_filter($plan['template_parts'], static fn(array $part): bool => str_contains($part['canonical_block_markup'], $case['beside'])))) throw new RuntimeException($name . ': one shared part holds the block beside the chain.');
    }
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    foreach (array('front-page', 'page', 'single', 'index', '404') as $slug) {
        // front-page is emitted only when it differs from page.
        if ('front-page' === $slug && !isset($templates[$slug])) continue;
        $markup = $templates[$slug] ?? '';
        foreach ($case['wrappers'] as $wrapper) if (!str_contains($markup, $wrapper)) throw new RuntimeException($name . ': the template owns the wrapper chain: ' . $slug);
        if (!str_contains($markup, '"slug":"' . $case['slug'] . '"') || (in_array($slug, array('front-page', 'page'), true) && !str_contains($markup, WordPressSitePlan::FRAME_CONTENT_CLASS))) throw new RuntimeException($name . ': the template owns the shell part and neutral content slot: ' . $slug);
    }
    // Its frame can be the shared one or another.
    foreach ($case['own_header'] ?? array() as $ownHeader) {
        $mixed = $compile($files + array('members.html' => $ownHeader));
        $pages = array_column($mixed['pages'], 'canonical_block_markup', 'source_path');
        foreach (array_keys($files) as $path) if (str_contains($pages[$path], 'wp:template-part') || str_contains($pages[$path], 'site-frame')) throw new RuntimeException($name . ': a route with its own header does not keep the shared frame in ' . $path . '.');
        $templates = array_column($mixed['templates'], 'canonical_block_markup', 'slug');
        if (!str_contains($templates['page'], '"slug":"header"')) throw new RuntimeException($name . ': a new page shows the shared header.');
        // The route shows its own header, in its template or its content.
        $rendered = $templates['page-members'] . $pages['members.html'];
        $parts = array_column($mixed['template_parts'], 'canonical_block_markup', 'slug');
        if (1 !== preg_match_all('/"slug":"(header[^"]*)"/', $rendered, $own) || 'header' === $own[1][0] || str_contains($rendered, 'Harbour Lights') || !str_contains($parts[$own[1][0]], 'Harbour Lights')) throw new RuntimeException($name . ': the route with its own header shows only that header.');
    }
    // Route-varying chains cannot use cross-route structure as content evidence.
    $files['contact.html'] = $document('Contact', ' different');
    foreach ($compile($files)['pages'] as $page) {
        if (!str_contains($page['canonical_block_markup'], 'wp:template-part')) throw new RuntimeException($name . ': varying chains retain in-place transport.');
    }
}
echo "route-invariant-shell-frame: ok\n";
