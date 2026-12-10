<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Three routes share one header. Its menu marks the served route's link with
// a class that changes the link's color. A phone toggle repeats the menu in
// its own Navigation block, whose overlay takes its close-button color from
// a menu link. The drawer holds buttons, not links, so there is no panel to
// copy. On the front page the first link is the current one; on the other
// routes it rests. Reading the color from that link gives the front
// page a different overlay marker, so its header matches no other route and
// stays in its page content.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$files = array('style.css' => 'body{margin:0}header{background:#fff}.bar{display:flex;justify-content:space-between;align-items:center}'
    . '.menu{display:flex;gap:8px}.menu a{color:#475569;padding:8px 12px}.menu a.is-here{color:#0b1f3a;background:#eef2f7}'
    . '.toggle{display:none;border:0;background:none;font-size:24px}.drawer{display:none}'
    . '@media(max-width:1023px){.menu{display:none}.toggle{display:block}}');
$routes = array('index.html' => array('Home', '/'), 'about/index.html' => array('About', '/about/'), 'contact/index.html' => array('Contact', '/contact/'));
foreach ($routes as $path => [$title, $served]) {
    $links = '';
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $href) {
        $links .= '<a href="' . $href . '"' . ($href === $served ? ' class="is-here"' : '') . '>' . $label . '</a>';
    }
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header><div class="bar"><a class="logo" href="/">Example Studio</a><nav class="menu">' . $links . '</nav>'
        . '<div class="actions"><a class="cta" href="/contact/">Contact us</a><button class="toggle" aria-label="Menu">&#9776;</button></div></div>'
        . '<div class="drawer"><button>Home</button><button>About</button><button>Contact</button></div></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
        . '<footer><p>Main Street 1</p></footer></body></html>';
}

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'One header part, got ' . count($headers) . ': ' . json_encode(array_column($headers, 'slug')));
$assert(str_contains($headers[0]['canonical_block_markup'], 'blocks-engine-navigation-row-paint-'), 'The header repeats the menu for the phone toggle.');
$templates = ThemeTemplates::rendered($plan);
foreach (array('front-page', 'page') as $slug) {
    $assert(str_contains($templates[$slug] ?? '', '"slug":"' . $headers[0]['slug'] . '"'), 'The ' . $slug . ' template places the header part.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Example Studio'), $page['source_path'] . ' does not keep the header in its content.');
}
// The overlay's close button takes the resting link color, not the current one.
preg_match_all('/responsive-container-close\{color:([^}]*)\}/', (string) json_encode($result, JSON_UNESCAPED_SLASHES), $closes);
$assert(array() !== $closes[1], 'The overlay colors its close button.');
foreach ($closes[1] as $close) $assert(str_contains($close, '#475569') && !str_contains($close, '#0b1f3a'), 'The close button uses the resting link color, got ' . $close);
echo "mirror-row-paint-current-link: ok\n";
