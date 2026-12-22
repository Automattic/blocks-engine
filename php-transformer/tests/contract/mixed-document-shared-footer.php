<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$footer = '<footer><p><a href="/help/">Help desk</a></p></footer>';
$files = array();
foreach (array('index', 'news', 'about', 'special') as $name) {
    $main = "<main><h1>$name</h1></main>";
    $style = '';
    $body = $main . $footer;
    if (in_array($name, array('index', 'news'), true)) {
        $style = '<style>footer p:hover{color:red}.data-blocks-engine-capture-mobile-document{display:none!important}@media(max-width:820px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}</style>';
        $body = '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $body . '</div>'
            . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . $main . $footer . '</div>';
    }
    // Only the plain capture carries the generated selector match.
    if ('about' === $name) {
        $style = '<style>.be-m-1234567890{outline:3px solid red}</style>';
        $body = str_replace('<footer>', '<footer class="be-m-1234567890">', $body);
    }
    if ('special' === $name) $body = $main . '<footer><p>Local desk</p></footer>';
    $files[$name . '.html'] = "<!doctype html><html><head><title>$name</title>$style</head><body>$body</body></html>";
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$pages = array_column($plan['pages'], null, 'source_path');
$about = $pages['about.html'];
if (str_contains($about['canonical_block_markup'], 'Help desk') || !str_contains($about['canonical_block_markup'], 'about')) throw new RuntimeException('The plain page should keep its body and leave its footer to the template.');
if (1 !== substr_count($templates[$about['route_template'] ?? 'page'], '"slug":"footer"')) throw new RuntimeException('The plain page template must bind the shared footer once.');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
if (1 !== substr_count($parts['footer'], 'Help desk')) throw new RuntimeException('A page without device visibility styles would show both footer copies.');
if (!str_contains($parts['footer'], 'be-m-1234567890')) throw new RuntimeException('The shared footer needs the class targeted by the plain page stylesheet.');
$special = $pages['special.html'];
if (!str_contains($special['canonical_block_markup'], 'Local desk') || str_contains($templates['page-special'], '"slug":"footer"')) throw new RuntimeException('The different footer must stay on its own page without a second footer.');

foreach (array('index.html', 'news.html') as $path) {
    $files[$path] = str_replace('</style>', '.data-blocks-engine-capture-mobile-document footer p{font-size:12px}</style>', $files[$path]);
}
$styled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$part = array_column($styled['template_parts'], 'canonical_block_markup', 'slug')['footer'];
if (!str_contains($part, 'data-blocks-engine-capture-mobile-document') || !str_contains($part, 'data-blocks-engine-capture-desktop-document')) throw new RuntimeException('Device-scoped footer styles need their document ancestors.');

echo "mixed-document-shared-footer: ok\n";
