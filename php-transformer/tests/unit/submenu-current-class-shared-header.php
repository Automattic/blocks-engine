<?php
declare(strict_types=1);

/**
 * A menu marks the item of the served route with an unnamed class on its list
 * item, and the item that opens a submenu also on the pages listed in it. The
 * class says nothing by itself: only the other routes' copies of the menu show
 * how the item rests. Every route has the same header, so all of them share
 * one header part, which keeps no route's class. This holds for one document
 * per route and for a capture with a desktop and a phone document.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (string $served, bool $devices): string {
    $item = static fn (string $path, string $label, string $state = '', string $children = ''): string => '<li class="item' . $state . '"><a class="link" href="' . $path . '">' . $label . '</a>' . $children . '</li>';
    $minutes = match ($served) { '/minutes/index.html' => ' q7x', '/older-minutes/index.html' => ' q7x z4k', default => '' };
    // The isolated copy of the header writes this shorthand another way, so
    // the header compiled on its own never equals a route's copy.
    $chrome = '<header class="site"><p class="name"><span style="text-decoration:none solid rgb(245, 224, 31)">Harbour Lights</span></p><nav><ul class="menu">'
        . $item('/index.html', 'Home') . $item('/about/index.html', 'About')
        . $item('/minutes/index.html', 'Minutes', $minutes, '<ul class="sub">' . $item('/older-minutes/index.html', 'Older minutes') . '</ul>')
        . $item('/contact/index.html', 'Contact') . '</ul></nav></header>'
        . '<main><h1>Page ' . $served . '</h1><p>Text of ' . $served . '</p></main><footer><p>© Harbour Lights</p></footer>';
    $document = static fn (string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">' . $chrome . '</div>';
    return '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>' . ($devices ? $document('desktop') . $document('mobile') : $chrome) . '</body></html>';
};
foreach (array( 'one document' => false, 'device documents' => true ) as $layout => $devices) {
    $files = array( 'website/site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}.menu{display:flex;list-style:none}.item{position:relative}.sub{display:none;position:absolute}.item:hover .sub{display:block}.link{color:#123}.q7x>.sub{z-index:2}.z4k>.sub{z-index:3}' );
    foreach (array( 'index.html', 'about/index.html', 'contact/index.html', 'minutes/index.html', 'older-minutes/index.html' ) as $path) $files['website/' . $path] = $page('/' . $path, $devices);
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'website/index.html', 'files' => $files ))->toArray());

    $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
    if (1 !== count($headers)) throw new RuntimeException($layout . ': every route shares one header part, not ' . json_encode(array_column($headers, 'slug')));
    if (array() !== preg_grep('/^(?:q7x|z4k)$/', preg_split('/[^\w-]+/', $headers[0]['canonical_block_markup']) ?: array())) throw new RuntimeException($layout . ': the shared header keeps no route\'s current class.');
    foreach ($plan['pages'] as $row) {
        if (str_contains($row['canonical_block_markup'], '<!-- wp:navigation')) throw new RuntimeException($layout . ': the header of ' . $row['source_path'] . ' stays in its content.');
    }
}

echo "submenu-current-class-shared-header: passed\n";
