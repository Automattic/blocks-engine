<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$footer = '<footer><p><a href="/help/">Help desk</a></p></footer>';
$files = array();
foreach (array('index', 'news', 'about', 'special') as $name) {
    $main = "<main><h1>$name</h1></main>";
    $body = $main . $footer;
    if (in_array($name, array('index', 'news'), true)) {
        $body = '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
            . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . $main . $footer . '</div>';
    }
    // Only the plain capture carries the generated selector match.
    if ('about' === $name) $body = str_replace('<footer>', '<footer class="be-m-1234567890">', $body);
    if ('special' === $name) $body = $main . '<footer><p>Local desk</p></footer>';
    $files[$name . '.html'] = "<!doctype html><html><head><title>$name</title></head><body>$body</body></html>";
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$pages = array_column($plan['pages'], null, 'source_path');
$about = $pages['about.html'];
if (str_contains($about['canonical_block_markup'], 'Help desk') || !str_contains($about['canonical_block_markup'], 'about')) throw new RuntimeException('The plain page should keep its body and leave its footer to the template.');
if (1 !== substr_count($templates[$about['route_template'] ?? 'page'], '"slug":"footer"')) throw new RuntimeException('The plain page template must bind the shared footer once.');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
if (1 !== substr_count($parts['footer'], 'Help desk')) throw new RuntimeException('A page without device visibility styles would show both footer copies.');
$special = $pages['special.html'];
if (!str_contains($special['canonical_block_markup'], 'Local desk') || str_contains($templates['page-special'], '"slug":"footer"')) throw new RuntimeException('The different footer must stay on its own page without a second footer.');

echo "mixed-document-shared-footer: ok\n";
