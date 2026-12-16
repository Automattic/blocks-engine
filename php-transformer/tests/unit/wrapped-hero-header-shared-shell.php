<?php
declare(strict_types=1);

/**
 * Site builders put a page's hero in its header landmark, inside a banner
 * that also holds the hero backdrop, often after a skip link. The heading
 * differs per route, so the header only repeats down to its navbar. Each
 * route then shares one header part (the navbar), and the backdrop and
 * hero stay with the route.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$routes = array( 'index.html' => array( 'Home', 'Welcome to the café' ), 'menu/index.html' => array( 'Menu', 'Our menu' ), 'contact/index.html' => array( 'Contact', 'Find us' ) );
$cases = array(
    'banner wrapper' => array( 'skip' => false, 'banner' => true ),
    'skip link before the header' => array( 'skip' => true, 'banner' => false ),
    'skip link before a banner wrapper' => array( 'skip' => true, 'banner' => true ),
);
foreach ($cases as $name => $case) {
    $files = array( 'site.css' => '.banner{position:relative;background:#333;color:#fff}.menu-bar{display:flex;justify-content:space-between}.menu a.active{color:#fc0}.hero{padding:4em 0;text-align:center}' );
    foreach ($routes as $path => [$label, $hero]) {
        $links = '';
        foreach ($routes as $target => [$item]) $links .= '<li' . ($target === $path ? ' class="active"' : '') . '><a' . ($target === $path ? ' class="active"' : '') . ' href="/' . $target . '">' . $item . '</a></li>';
        $header = '<header class="inner"><div class="menu-bar"><div class="logo"><h1>Café Lune</h1></div><nav class="menu"><ul>' . $links . '</ul></nav></div>'
            . '<div class="hero"><h2>' . $hero . '</h2></div></header>';
        if ($case['banner']) $header = '<div class="banner"><div class="backdrop"><img src="/' . strtolower($label) . '.jpg" alt=""></div><div class="overlay"></div>' . $header . '</div>';
        $files[$path] = '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
            . ($case['skip'] ? '<a class="skip" href="#content">Skip to content</a>' : '') . $header
            . '<div class="section" id="content"><h2>' . $label . ' section</h2><p>' . $label . ' copy.</p></div>'
            . '<div class="footer-wrap"><footer><p>Open daily</p></footer></div></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray());
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? '')));
    if (1 !== count($headers)) throw new RuntimeException($name . ': every route shares one header part, got ' . json_encode(array_column($headers, 'slug')));
    $part = (string) $headers[0]['canonical_block_markup'];
    if (!str_contains($part, 'wp:navigation') || !str_contains($part, 'Café Lune')) throw new RuntimeException($name . ': the header part holds the navbar.');
    foreach ($routes as [$label, $hero]) {
        if (str_contains($part, $hero) || str_contains($part, strtolower($label) . '.jpg')) throw new RuntimeException($name . ': the route\'s hero and backdrop stay out of the header part.');
    }
    foreach ($plan['pages'] as $page) {
        if (str_contains((string) $page['canonical_block_markup'], 'wp:navigation')) throw new RuntimeException($name . ': no page keeps the navbar in its content: ' . $page['source_path']);
    }
    foreach ($plan['templates'] as $template) {
        if (!str_contains((string) $template['canonical_block_markup'], '"slug":"' . $headers[0]['slug'] . '"')) throw new RuntimeException($name . ': every template places the header part: ' . $template['slug']);
    }
}

echo "wrapped-hero-header-shared-shell: passed\n";
