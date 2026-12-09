<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Chrome repeated on every route directly before the footer, outside the main
// landmark, belongs to the shared footer part like chrome after it. A signup
// form's own <header> must not leave a banner landmark in every page.
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$prefooter = '<div class="pre-footer"><form class="signup" action="/subscribe" method="post"><header class="signup-header"><h2>Subscribe</h2></header><input type="email" name="email" placeholder="Email"><button type="submit">Sign up</button></form></div>';
$compile = static function (callable $between) use ($prefooter): array {
    $files = array();
    foreach (array('index', 'about', 'contact') as $route) {
        $files[$route . '.html'] = '<html><head><style>.pre-footer{padding:40px;background:#eee}.note{color:#333}</style></head><body><div class="site">'
            . '<header class="site-header"><p>Site</p><nav><a href="index.html">Home</a> <a href="about.html">About</a> <a href="contact.html">Contact</a></nav></header>'
            . '<main><h1>' . $route . '</h1><p>Route content for ' . $route . '</p></main>'
            . $between($route, $prefooter)
            . '<footer class="site-footer"><p>Shared footer</p></footer></div></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $footers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'footer' === ($part['area'] ?? null)));
    return array('footer' => implode('', array_column($footers, 'canonical_block_markup')), 'pages' => array_column($plan['pages'], 'canonical_block_markup'));
};

// The repeated run moves once, before the footer it preceded.
$plan = $compile(static fn(string $route, string $chrome): string => $chrome);
$assert(1 === substr_count($plan['footer'], 'Subscribe'), 'The footer part owns the repeated pre-footer once.');
$assert(strpos($plan['footer'], 'Subscribe') < strpos($plan['footer'], 'Shared footer'), 'The pre-footer keeps its place before the footer.');
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page, 'Subscribe') && !str_contains($page, '<header'), 'Pages keep neither the pre-footer nor its form header.');
    $assert(str_contains($page, 'Route content for'), 'Page content stays in the page.');
}

// A varying sibling before the run stays with its page.
$plan = $compile(static fn(string $route, string $chrome): string => '<div class="note">Note for ' . $route . '</div>' . $chrome);
$assert(1 === substr_count($plan['footer'], 'Subscribe') && !str_contains($plan['footer'], 'Note for'), 'Only the repeated run joins the footer part.');
foreach ($plan['pages'] as $page) $assert(1 === substr_count($page, 'Note for') && !str_contains($page, 'Subscribe'), 'The varying note stays once per page.');

// A varying sibling between the run and the footer breaks the run.
$plan = $compile(static fn(string $route, string $chrome): string => $chrome . '<div class="note">Note for ' . $route . '</div>');
$assert(!str_contains($plan['footer'], 'Subscribe') && !str_contains($plan['footer'], 'Note for'), 'A broken run leaves the footer part unchanged.');
foreach ($plan['pages'] as $page) $assert(1 === substr_count($page, 'Subscribe') && 1 === substr_count($page, 'Note for'), 'Chrome cut off from the footer stays in the page.');

echo "shared-footer-leading-chrome: passed\n";
