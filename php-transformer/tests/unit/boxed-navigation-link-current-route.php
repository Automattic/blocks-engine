<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// A menu item that boxes its link (li > div > a) still names its route by URL:
// recording it as current nowhere would keep the served item unpainted. The blog
// pages hold another menu at the same place, whose unboxed links are marked.
$labels = array('team/profile', 'team/comments', 'team/likes');
$marks = array(
    'item' => array(' aria-current="true"', '', ''),
    'box' => array('', ' is-current', ''),
    'link' => array('', '', ' root--isCurrentPage'),
);
foreach ($marks as $case => $mark) {
    $files = array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1><p>Welcome.</p></main></body></html>');
    foreach (array('blog', 'news') as $served) {
        $items = '';
        foreach (array('blog', 'news') as $label) $items .= '<li><a href="/' . $label . '/index.html"' . ($label === $served ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
        $files[$served . '/index.html'] = '<!doctype html><html><head><title>' . $served . '</title></head><body><main><nav aria-label="Posts"><ul>' . $items . '</ul></nav><p>' . $served . ' page</p></main></body></html>';
    }
    foreach ($labels as $served) {
        $items = '';
        foreach ($labels as $label) {
            $on = $label === $served ? $mark : array('', '', '');
            $items .= '<li class="tab"' . $on[0] . '><div class="box' . $on[1] . '"><a class="root' . $on[2] . '" href="/' . $label . '/index.html">' . basename($label) . '</a></div></li>';
        }
        $files[$served . '/index.html'] = '<!doctype html><html><head><style>nav ul{display:flex;list-style:none}.root{display:block;padding:8px}.root--isCurrentPage{border-bottom:4px solid #0047ff}</style></head><body><main><nav aria-label="Member"><ul>' . $items . '</ul></nav><p>' . $served . ' page</p></main></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $json = (string) json_encode($plan['menus'], JSON_UNESCAPED_SLASHES);
    $assert(str_contains($json, 'wp:navigation-link'), $case . ': the menu is a native navigation');
    $assert(!str_contains($json, 'blocksEngineCurrentSources'), $case . ': an item its link names keeps URL matching');
}

echo "Boxed navigation link current route tests passed.\n";
