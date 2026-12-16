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
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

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
        if ($case['banner']) {
            $image = strtolower($label) . '.svg';
            $files[$image] = '<svg xmlns="http://www.w3.org/2000/svg" width="2" height="2"><title>' . $label . '</title><rect width="2" height="2"/></svg>';
            $header = '<div class="banner"><div class="backdrop"><img src="/' . $image . '" alt=""></div><div class="overlay"></div>' . $header . '</div>';
        }
        $files[$path] = '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
            . ($case['skip'] ? '<a class="skip" href="#content">Skip to content</a>' : '') . $header
            . '<div class="section" id="content"><h2>' . $label . ' section</h2><p>' . $label . ' copy.</p></div>'
            . '<div class="footer-wrap"><footer><p>Open daily</p></footer></div></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toWordPressSitePlanView()['wordpress_site_plan'];
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? '')));
    if (1 !== count($headers)) throw new RuntimeException($name . ': every route shares one header part, got ' . json_encode(array_column($headers, 'slug')));
    $part = (string) $headers[0]['canonical_block_markup'];
    if (!str_contains($part, 'wp:navigation') || !str_contains($part, 'Café Lune')) throw new RuntimeException($name . ': the header part holds the navbar.');
    foreach ($routes as [, $hero]) {
        if (str_contains($part, $hero)) throw new RuntimeException($name . ': the route\'s hero stays out of the header part.');
    }
    if (str_contains($part, 'wp:image') || str_contains($part, 'class="skip"')) throw new RuntimeException($name . ': the backdrop image and skip link stay outside the shared navbar.');

    // The frame can reference the header through an unwrapped frame part.
    $templates = ThemeTemplates::rendered($plan);
    $reference = '"slug":"' . $headers[0]['slug'] . '"';
    foreach ($plan['templates'] as $template) {
        if (1 !== substr_count($templates[$template['slug']], $reference)) throw new RuntimeException($name . ': every template places the header part once: ' . $template['slug']);
    }
    $assets = array_column($plan['assets'], 'token', 'source_path');
    foreach ($plan['pages'] as $page) {
        $path = $page['source_path'];
        if (str_contains((string) $page['canonical_block_markup'], 'wp:navigation')) throw new RuntimeException($name . ': no page keeps the navbar in its content: ' . $path);
        $frame = $templates[!empty($page['entrypoint']) ? 'front-page' : ($page['route_template'] ?? 'page')];
        [$label, $hero] = $routes[$path];
        $landmark = strpos($frame, '<header ');
        $navbar = strpos($frame, $reference);
        $heading = strpos($frame, $hero);
        $landmarkEnd = strpos($frame, '</header>');
        if (!(false !== $landmark && $landmark < $navbar && $navbar < $heading && $heading < $landmarkEnd)) throw new RuntimeException($name . ': the route keeps its own hero inside the header after the navbar: ' . $path);
        if ($case['skip']) {
            $skip = strpos($frame, 'class="skip"');
            if (false === $skip || $skip >= $landmark) throw new RuntimeException($name . ': the skip link stays before the header: ' . $path);
        }
        if ($case['banner']) {
            $token = $assets[strtolower($label) . '.svg'] ?? null;
            $backdrop = null === $token ? false : strpos($frame, '{{wordpress-site-plan:asset:' . $token . '}}');
            if (false === $backdrop || $backdrop >= $landmark) throw new RuntimeException($name . ': the route keeps its own backdrop before the header: ' . $path);
        }
    }
}

echo "wrapped-hero-header-shared-shell: passed\n";
