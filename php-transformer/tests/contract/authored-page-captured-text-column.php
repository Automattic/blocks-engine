<?php
declare(strict_types=1);

/**
 * A page authored after the import renders its title and body in the column
 * the captured sibling pages set their body text in, when only the capture's
 * boxes prove that column.
 *
 * Site builders place each page's title and description in an absolutely
 * positioned box and write the description as a text-only `div`. Neither a
 * `max-width` nor a resolvable flow layout describes that column, so without
 * evidence page.html stays a bare post-content: a new page shows no title and
 * its text spans the whole viewport, while every captured page shows its
 * title over a 630px column 45px from the left. The capture observed those
 * boxes (here at one 1440px viewport), and the description renders as a
 * paragraph, so its box is body text. New pages then render their native
 * title and content in that column, with a right margin that yields at
 * narrower viewports instead of a fixed 765px.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function apctc_fail(string $message, array $templates): never
{
    fwrite(STDERR, "authored-page-captured-text-column: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

$css = 'body{margin:0;font-family:Georgia,serif}h1{margin:0}'
    . '.project{position:relative;height:600px}'
    . '.info{position:absolute;top:0;left:45px;width:630px}';
$page = static fn (string $title, string $main): string => '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body>'
    . '<header><nav><a href="/">Home</a><a href="/work/lamp/">Lamp</a><a href="/work/chair/">Chair</a><a href="/work/table/">Table</a></nav></header>'
    . '<main>' . $main . '</main><footer><p>Studio footer</p></footer></body></html>';
$project = static fn (string $title, string $text): string => $page($title, '<div class="project"><div class="info" data-blocks-engine-node-id="info">'
    . '<h1 data-blocks-engine-node-id="title">' . $title . '</h1><div class="desc" data-blocks-engine-node-id="desc">' . $text . '</div></div></div>');
$routes = array(
    'index.html' => $page('Home', '<h1>Selected work</h1><p>Furniture and lighting from our studio.</p>'),
    'work/lamp/index.html' => $project('Lamp', 'A brass reading lamp turned by hand in our workshop.'),
    'work/chair/index.html' => $project('Chair', 'An oak dining chair joined without screws or metal fixings.'),
    'work/table/index.html' => $project('Table', 'A walnut side table finished with natural oil and wax.'),
);
$desktop = array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop']);
$compile = static function (bool $evidence) use ($css, $routes, $desktop): array {
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    foreach ($routes as $path => $html) {
        $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
        if ($evidence && 'index.html' !== $path) $files[] = box_tree_fixture_sidecar($path, $html, array(
            'info' => array('box' => array(45, 120, 630, 300), 'styles' => array('position' => 'absolute', 'left' => '45px', 'top' => '0px', 'width' => '630px')),
            'title' => array('box' => array(45, 120, 630, 60)),
            'desc' => array('box' => array(45, 200, 630, 72)),
        ), 'box-tree/' . str_replace('/', '-', $path) . '.json', $desktop);
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['templates'], 'canonical_block_markup', 'slug');
};

// Without a capture nothing proves the column; a new page takes the plain one.
$static = $compile(false);
if (!str_contains($static['authored-page'] ?? '', '"contentSize":"720px"') || str_contains($static['authored-page'], '630')) apctc_fail('without captured boxes no column is inferred', $static);

$templates = $compile(true);
$authored = $templates['authored-page'] ?? apctc_fail('new pages need their own template', $templates);
if (str_contains($templates['page'] ?? '', 'wp:post-title')) apctc_fail('captured pages keep their content-owned page.html', $templates);
// 45px from the left and 630px wide at 1440px; in a narrower box the right
// margin yields first, then the left one, down to a plain gutter.
foreach (array('margin-left:clamp(20px,calc(100% - 630px),45px)', 'margin-right:max(20px,calc(100% - 675px))') as $needle) {
    if (!str_contains($authored, $needle)) apctc_fail("new-page template lacks {$needle}", $templates);
}
if (!preg_match('/<div[^>]*margin-left:clamp\(20px[^>]*><!-- wp:post-title \{"level":1\} \/--><!-- wp:post-content /', $authored)) apctc_fail('the native title and body belong inside the captured column', $templates);

echo "authored-page-captured-text-column: ok\n";
