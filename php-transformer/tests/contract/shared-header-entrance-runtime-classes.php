<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route, after a fixed cart link that every route
// repeats. Three routes give their header a route-specific id, and routes
// under a submenu item mark that item current, so source equality, not one
// identical copy, proves the shared header. Its title fades in when it enters
// the viewport: the capture records the entrance (class `fade-in` added to
// `title fade`) and, where a script had already added the class when the
// route was captured, marks `fade-in` as runtime state on the title and on
// its link. Other routes were captured before the link's entrance ran: the
// link has no `fade-in`, and the title keeps the entrance's after state
// without the marker. That capture timing does not make a second header:
// every template frames each page with the one shared header part, and no
// page keeps a header or template part of its own.
$files = array('style.css' => 'header{line-height:1}.floating-cart{position:fixed;right:0}.submenu{display:none}.menu-item--active>button{font-weight:700}[aria-current] .submenu-label{color:red}.fade{opacity:0;transition:opacity .9s}.fade.fade-in{opacity:1}');
$entrance = htmlspecialchars((string) json_encode(array('attributes' => array('class' => array('before' => 'title fade', 'after' => 'title fade fade-in')), 'rootMargin' => '0px', 'threshold' => array(0), 'repeat' => false)), ENT_QUOTES);
$routes = array(
    'index.html' => array('/', 'site-header-home', true),
    'about/index.html' => array('/about/', 'site-header-about', false),
    'contact/index.html' => array('/contact/', 'site-header-contact', true),
    'team-a/index.html' => array('/team-a/', 'header', true),
    'team-b/index.html' => array('/team-b/', 'header', false),
    'donate/index.html' => array('/donate/', 'header', true),
    'news/one/index.html' => array('/news/one/', 'header', false),
    'news/two/index.html' => array('/news/two/', 'header', true),
    'events/one/index.html' => array('/events/one/', 'header', true),
    'events/two/index.html' => array('/events/two/', 'header', true),
);
foreach ($routes as $source => [$path, $id, $entered]) {
    $section = str_starts_with($path, '/news/') ? '/news/' : (str_starts_with($path, '/events/') ? '/events/' : null);
    $state = $entered ? ' ' . CaptureEvidence::RUNTIME_STATE_CLASSES . '="fade-in"' : '';
    $link = static fn(string $href): string => '<a href="' . $href . '"' . ($href === $path || $href === $section ? ' aria-current="page"' : '') . '>';
    $child = static fn(string $href, string $label): string => '<div class="submenu-item">' . $link($href) . '<span class="submenu-label">' . $label . '</span></a></div>';
    $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div class="site-wrapper"><div class="floating-cart"><a href="/cart/" class="cart-link"><span class="cart-count">0</span></a></div>'
        . '<header id="' . $id . '"><div class="title fade fade-in" ' . CaptureEvidence::VIEWPORT_ENTRANCE . '="' . $entrance . '"' . $state . '>'
        . '<div class="title-text"><a id="site-title" href="/" class="fade' . ($entered ? ' fade-in' : '') . '"' . $state . '>Site</a></div></div>'
        . '<nav><div class="menu-item">' . $link('/about/') . 'About</a></div>'
        . '<div class="menu-item">' . $link('/contact/') . 'Contact</a></div>'
        . '<div class="menu-item menu-item--parent' . (null !== $section ? ' menu-item--active' : '') . '"><button aria-expanded="false" aria-controls="media">Media</button>'
        . '<div class="submenu" id="media">' . $child('/news/', 'News') . $child('/events/', 'Events') . '</div></div></nav></header>'
        . '<main id="main"><h1>Page ' . $source . '</h1><p>Body of ' . $source . '</p></main>'
        . '<footer><p>Footer</p><a href="/contact/">Contact us</a></footer></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Every route shares one header part, got: ' . implode(', ', array_column($headers, 'slug')));
$header = $headers[0]['slug'];
foreach (ThemeTemplates::rendered($plan) as $template => $markup) {
    $assert(str_contains($markup, 'wp:template-part {"slug":"' . $header . '"'), $template . ' references the shared header.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'wp:template-part'), $page['source_path'] . ' keeps no template part in post content.');
    $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
}

echo "shared-header-entrance-runtime-classes contract passed\n";
