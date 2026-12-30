<?php
declare(strict_types=1);

/**
 * A page-only rule that leaves every computed value of a shared header as it is
 * does not split the header: `margin:0` in three of four routes' own `<head>`
 * used to give the fourth route a second header part (#7399). A rule that does
 * change a computed value still reaches the routes that load it, and no other.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$routes = array('/' => 'index.html', '/services/' => 'services/index.html', '/services/a/' => 'services/a/index.html', '/services/b/' => 'services/b/index.html');
$compile = static function (string $rule, string $site = '') use ($routes): array {
    $files = array('assets/site.css' => '.menu{display:flex;list-style:none}' . $site);
    foreach ($routes as $route => $path) {
        $link = static fn(string $href, string $label): string => '<a href="' . $href . '"' . ($href === $route ? ' aria-current="page"' : '') . '>' . $label . '</a>';
        $files[$path] = '<!doctype html><html><head><title>Page ' . $route . '</title><link rel="stylesheet" href="/assets/site.css">'
            . ('/services/' === $route ? '' : '<style>' . $rule . '</style>') . '</head><body>'
            . '<header id="site-header"><nav><ul class="menu"><li>' . $link('/about/', 'About') . '</li><li>' . $link('/services/', 'Services')
            . '<ul><li>' . $link('/services/a/', 'Service A') . '</li><li>' . $link('/services/b/', 'Service B') . '</li></ul></li></ul></nav></header>'
            . '<main><h1>Page ' . $route . '</h1><p>Body of ' . $route . '.</p></main><footer><p>Example Studio</p></footer></body></html>';
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$headers = static function (array $plan): array {
    $parts = array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null));
    return array_column($parts, 'canonical_block_markup', 'slug');
};

$noOps = array(
    'zero shorthand' => array('#site-header{margin:0}', ''),
    'zero longhands' => array('#site-header{margin-top:0px;margin-bottom:0px}', ''),
    'the value the site sets' => array('#site-header{margin:20px}', '#site-header{margin:20px}'),
);
foreach ($noOps as $label => [$rule, $site]) {
    $plan = $compile($rule, $site);
    $slugs = array_keys($headers($plan));
    $assert(array('header') === $slugs, "One header part ($label): " . json_encode($slugs));
    foreach (ThemeTemplates::rendered($plan) as $path => $template) {
        $assert(1 === substr_count($template, '"slug":"header"'), "Every template places the shared header ($label): $path");
    }
}

$changes = array(
    'nonzero margin' => array('#site-header{margin:20px}', ''),
    'zero over a site margin' => array('#site-header{margin:0}', 'header{margin:30px}'),
);
foreach ($changes as $label => [$rule, $site]) {
    $parts = $headers($compile($rule, $site));
    $carrying = array_filter($parts, static fn(string $markup): bool => 1 === preg_match('/style="margin-top:(?!0)/', $markup));
    $assert(2 === count($parts) && 1 === count($carrying), "A changed margin keeps its own header part ($label): " . json_encode($parts));
}

echo "Shared header no-op page rule contract passed\n";
