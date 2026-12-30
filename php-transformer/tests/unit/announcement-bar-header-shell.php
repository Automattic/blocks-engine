<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A one-page app whose <main> wraps the whole document: a text announcement
// bar, then the site navigation, then the sections and the footer. The bar and
// the navigation are the masthead; every template must place one header part.
$nav = '<nav class="site-nav" aria-label="Main navigation"><a class="brand" href="#top">ZACH <em>RICHARDS</em></a><div class="nav-links"><a href="#about">About</a><a href="#book">Audiobook</a></div></nav>';
$sections = '<section class="hero" id="top"><h1>Hero</h1></section><section id="about"><p>About copy</p></section><section id="book"><p>Book copy</p></section><footer class="footer"><p>© 2026 Zach</p></footer>';
$cases = array(
    'announcement bar' => '<div id="root"><main class="noise"><div class="top-banner">CONCEPT MOCKUP FOR <strong>ZACH RICHARDS</strong></div>' . $nav . $sections . '</main></div>',
    'navigation first' => '<div id="root"><main class="noise">' . $nav . $sections . '</main></div>',
);
foreach ($cases as $label => $html) {
    $html = '<link rel="stylesheet" href="/style.css">' . $html;
    $css = '.noise{isolation:isolate;position:relative}.noise:after{content:"";position:fixed;inset:0;opacity:.025}@keyframes drift{to{transform:translateX(-50%)}}.hero{animation:drift 20s linear infinite}';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'style.css' => $css)))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $definitions = 0;
    foreach ($plan['assets'] as $asset) if ('css' === ($asset['kind'] ?? null)) $definitions += substr_count((string) ($asset['content'] ?? ''), '@keyframes drift');
    $assert(1 === $definitions, "$label: moving the document frame must not duplicate global animation definitions");
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert(1 === count($headers), "$label: expected one header part, found " . count($headers));
    $header = $headers[0];
    $assert(str_contains($header['canonical_block_markup'], 'wp:navigation'), "$label: the header part must hold the navigation");
    if ('announcement bar' === $label) $assert(str_contains($header['canonical_block_markup'], 'CONCEPT MOCKUP'), "$label: the header part must hold the announcement bar above the navigation");
    foreach ($plan['templates'] as $template) {
        $markup = $template['canonical_block_markup'];
        $assert(str_contains($markup, '"slug":"' . $header['slug'] . '"'), "$label: template {$template['slug']} must place the header part");
        $assert(strpos($markup, '<main class="wp-block-group noise">') < strpos($markup, '"slug":"' . $header['slug'] . '"') && str_contains($markup, '<main class="wp-block-group noise">'), "$label: the header must retain its authored main stacking context");
    }
    foreach ($plan['pages'] as $page) {
        $markup = $page['canonical_block_markup'];
        $assert(!str_contains($markup, '"className":"noise"'), "$label: the document frame must move intact, not remain around only the content");
        $assert(!str_contains($markup, 'wp:template-part') && !str_contains($markup, 'CONCEPT MOCKUP') && !str_contains($markup, 'wp:navigation'), "$label: the masthead must leave page content");
        $assert(str_contains($markup, 'Hero') && str_contains($markup, 'Book copy'), "$label: page sections must remain");
    }
}
// A page-wide main between the bar and the footer moves into the templates of
// captured pages. Chrome around it is still stored once, in the shared parts:
// a template for new pages, which has no such main, must not keep a copy.
$page = '<title>Studio North</title><div id="root" class="shell"><div class="bar"><p>Free delivery this week</p></div><header class="site-header"><a href="/">Studio North</a><nav><a href="#about">About</a><a href="#top">Top</a></nav></header>'
    . '<main id="top"><section class="hero"><h1>Hero</h1></section><section id="about"><p>About copy</p></section></main>'
    . '<div class="footer-band"><footer><p>© 2026 Studio North</p></footer><p>Open every weekday</p></div></div>';
foreach (array('one page' => array('index.html'), 'several pages' => array('index.html', 'about/index.html')) as $label => $paths) {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array_fill_keys($paths, $page)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $assert(str_contains($templates['front-page'] ?? $templates['page'], '<main id="top"'), "$label: the captured main must be in the template that renders the front page");
    $parts = array_column($plan['template_parts'], 'canonical_block_markup', 'area');
    foreach (array('header' => 'Free delivery', 'footer' => 'Open every weekday') as $area => $text) {
        $assert(1 === substr_count($parts[$area] ?? '', $text), "$label: the $area part must hold '$text' once");
        foreach ($templates as $slug => $markup) {
            $assert(1 === substr_count($markup, '"area":"' . $area . '"'), "$label: template $slug must place the $area part once");
            $assert(!str_contains($markup, $text), "$label: template $slug must not hold its own copy of '$text'");
        }
    }
}
fwrite(STDOUT, "Announcement bar header shell tests passed\n");
