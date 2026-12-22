<?php
declare(strict_types=1);

/**
 * Views no source document owns (a generated product page, a 404) render the
 * site's shared header and footer, so they need the author CSS of the pages
 * those parts came from. One document that renders no header and links no
 * stylesheet (a fetched drawer fragment) keeps the author sheets from being
 * site-wide, and the native view then loaded only the lifted shared-chrome
 * slices: no body font, no colour, no layout for hooks the page bodies share.
 *
 * Captured routes keep exactly the stylesheets they had.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$siteCss = 'body{font-family:Georgia,serif;color:#222}.site-header{display:flex;padding:16px}.row{display:flex;gap:12px}.site-nav a{color:#345678}';
$page = static fn(string $title, string $head, string $body): string => '<!doctype html><html><head><title>' . $title . '</title>' . $head . '</head><body>'
    . '<header class="site-header"><div class="row"><nav class="site-nav"><a href="index.html">Home</a><a href="about.html">About</a><a href="contact.html">Contact</a></nav></div></header>'
    . '<main><div class="row"><h1>' . $title . '</h1>' . $body . '</div></main>'
    . '<footer class="site-footer"><div class="row"><p>Example Company</p></div></footer></body></html>';
$site = '<link rel="stylesheet" href="site.css">';

/** @return array{native:list<string>,routes:array<string,list<string>>,files:list<string>} */
$compile = static function (array $documents) use ($siteCss, $assert): array {
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => $documents + array(
            'site.css' => array('path' => 'site.css', 'kind' => 'css', 'content' => $siteCss),
            'promo.css' => array('path' => 'promo.css', 'kind' => 'css', 'content' => 'body{background:#fedcba}.promo{color:#654321}'),
        ),
    ))->toArray()['source_reports']['wordpress_site_plan'];
    $shells = array_filter($plan['template_parts'], static fn(array $part): bool => 'shared_shell' === ($part['placement']['kind'] ?? ''));
    $areas = array_column($shells, 'area');
    sort($areas);
    $assert(array('footer', 'header') === $areas, 'The fixture shares one header and one footer with the native templates.');
    $writes = array_column($plan['writes'], null, 'target_path');
    $frontend = (string) strstr(BootstrapStyles::expand((string) $writes['functions.php']['payload']['data']), "add_action( 'wp_enqueue_scripts'");
    $frontend = substr($frontend, 0, (int) strpos($frontend, '}, 1 );'));
    preg_match_all("/^    if \( ! \\\$blocks_engine_route_styles \) wp_enqueue_style\( '[^']+', get_theme_file_uri\( '([^']+)' \)/m", $frontend, $native);
    preg_match_all('/^    if \( (.+?) \) \{\n((?:        [^\n]+\n)+)    \}$/m', $frontend, $blocks, PREG_SET_ORDER);
    $routes = array();
    foreach ($blocks as $block) {
        preg_match_all("/wp_enqueue_style\\( '[^']+', get_theme_file_uri\\( '([^']+)' \\)/", $block[2], $calls);
        $routes[$block[1]] = $calls[1];
    }
    return array('native' => $native[1], 'routes' => $routes, 'files' => array_values(array_filter(array_keys($writes), static fn(string $path): bool => str_ends_with($path, '.css'))));
};
$named = static fn(array $files, string $name): array => array_keys(array_filter($files, static fn(string $file): bool => str_ends_with($file, '/' . $name)));

$documents = array(
    'index.html' => $page('Home', $site . '<link rel="stylesheet" href="promo.css">', '<p class="promo">Featured</p>'),
    'about.html' => $page('About', $site, '<p>Who we are</p>'),
    'contact.html' => $page('Contact', $site, '<p>Write to us</p>'),
);
$fragment = array('drawer.html' => '<div class="drawer"><p>Your basket is empty</p></div>');

$whole = $compile($documents);
$assert(1 === count($named($whole['native'], 'site.css')), 'Control: a sheet every document links loads on native views: ' . json_encode($whole['native']));

$mixed = $compile($documents + $fragment);
$assert(1 === count($named($mixed['native'], 'site.css')), 'A native view loads the author sheet of the pages that share its header and footer, once: ' . json_encode($mixed['native']));
$assert(array() !== preg_grep('~/engine-support-~', $mixed['native']), 'The generated support CSS of one of those pages comes with it: ' . json_encode($mixed['native']));
$assert(array() === $named($mixed['native'], 'promo.css'), 'A sheet only one of those pages links stays on its own route: ' . json_encode($mixed['native']));
$chrome = array_keys(array_filter($mixed['native'], static fn(string $file): bool => str_contains($file, '/shared-chrome-')));
$assert(array() !== $chrome && $named($mixed['native'], 'site.css')[0] < $chrome[0], 'The author sheet keeps its source position ahead of the chrome lifted from it: ' . json_encode($mixed['native']));

foreach ($mixed['routes'] as $condition => $files) {
    $drawer = str_contains($condition, "'drawer'");
    $assert(($drawer ? 0 : 1) === count($named($files, 'site.css')), 'A captured route keeps its own stylesheets: ' . $condition . ' ' . json_encode($files));
}
$assert(array() !== $mixed['routes'], 'The fixture has captured routes to compare.');

fwrite(STDOUT, "native-view-shared-shell-stylesheets contract passed\n");
