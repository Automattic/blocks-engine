<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Three routes share one header. A script swaps the menu link classes to
// show the served page. The front page is the page as loaded. The other
// routes are views reached by a click, so the capture marks every class the
// script wrote as runtime state: the active classes on the served link, and
// the resting classes it wrote back onto Home. Shell identity ignores marked
// classes. It must also ignore them after the front page's current Home link
// takes its resting look from a peer link that carries the same classes
// without a mark; otherwise the front page keeps its header in its content.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$state = 'data-blocks-engine-capture-runtime-state-classes';
$files = array('style.css' => 'body{margin:0}.menu{display:flex;gap:8px}.item{padding:8px 12px}.rest{color:#475569}.on{color:#0b1f3a;background:#eef2f7}');
$routes = array('index.html' => array('Home', '/'), 'about/index.html' => array('About', '/about/'), 'contact/index.html' => array('Contact', '/contact/'));
foreach ($routes as $path => [$title, $served]) {
    $links = '';
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $href) {
        if ('/' === $served) $attributes = '/' === $href ? ' class="item on"' : ' class="item rest"';
        elseif ($href === $served) $attributes = ' class="item on" ' . $state . '="on"';
        elseif ('/' === $href) $attributes = ' class="item rest" ' . $state . '="rest"';
        else $attributes = ' class="item rest"';
        $links .= '<a href="' . $href . '"' . $attributes . '>' . $label . '</a>';
    }
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header><a class="logo" href="/">Example Studio</a><nav class="menu">' . $links . '</nav></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
        . '<footer><p>Main Street 1</p></footer></body></html>';
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'One header part, got ' . count($headers) . ': ' . json_encode(array_column($headers, 'slug')));
$templates = ThemeTemplates::rendered($plan);
foreach (array('front-page', 'page') as $slug) {
    $assert(str_contains($templates[$slug] ?? '', '"slug":"' . $headers[0]['slug'] . '"'), 'The ' . $slug . ' template places the header part.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Example Studio'), $page['source_path'] . ' does not keep the header in its content.');
}
echo "runtime-state-resting-current-link: ok\n";
