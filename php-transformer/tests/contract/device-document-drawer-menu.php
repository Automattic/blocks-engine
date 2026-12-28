<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// A phone document with its own drawer beside a desktop document's menu. The
// drawer must hold its menu: an empty one leaves phones without any links.
$titles = array('index' => 'Home', 'about' => 'About', 'work' => 'Work', 'contact' => 'Contact');
$links = '';
foreach ($titles as $slug => $title) $links .= "<li><a href=\"/$slug.html\">$title</a></li>";
$device = static fn(string $name, string $body): string => '<div data-blocks-engine-capture-device-document="' . $name . '" data-blocks-engine-capture-document-scope="">' . $body . '</div>';
$files = array();
foreach ($titles as $slug => $title) {
    $page = '<div class="page"><h1>' . $title . '</h1><p>About ' . $title . '</p></div>';
    $files["$slug.html"] = '<!doctype html><html><head><title>' . $title . '</title><style>.mobile-menu{display:flex;background:#222}.mobile-nav{position:fixed;left:-260px;width:260px;height:100%;background:#333}.mobile-nav a{color:#fff}.menu ul{display:flex}</style></head><body>'
        . $device('desktop', '<nav class="menu"><ul>' . $links . '</ul></nav>' . $page)
        . $device('mobile', '<menu class="mobile-menu"><button class="toggle-nav" title="Show Menu"><span>=</span></button><span>' . $title . '</span><button class="mobile-action-button">Call</button></menu><div id="mobile-overlay"></div><nav class="mobile-nav"><ul>' . $links . '</ul></nav>' . $page)
        . '</body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$menus = array_column($plan['menus'], 'block_markup', 'target_slug');
foreach ($plan['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    $assert(1 === preg_match('/<nav class="[^"]*\bmobile-nav\b[^"]*">\s*<!-- wp:navigation \{.*?"ref":"\{\{wordpress-site-plan:navigation:/s', $markup), $page['source_path'] . ' keeps the menu in its drawer: ' . $markup);
    $assert(str_contains($markup, 'title="Show Menu"') && str_contains($markup, '>Call</button>'), $page['source_path'] . ' keeps the phone bar buttons: ' . $markup);
}
$assert(1 === count($menus) && 4 === preg_match_all('/<!-- wp:navigation-link /', (string) reset($menus)), 'Both documents share one menu with every link: ' . json_encode($menus));

echo "device-document-drawer-menu: ok\n";
