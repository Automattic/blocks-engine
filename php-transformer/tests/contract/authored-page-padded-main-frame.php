<?php
declare(strict_types=1);

/**
 * A page authored after the import renders in the captured pages' column
 * when the shared frame is a padded main landmark.
 *
 * Each page is a standalone cover: its main pads itself and holds the page's
 * own top bar and bottom line around a hero whose copy column starts at the
 * main's padded edge. The shared main becomes the page frame, so a new page's
 * content already sits inside that padding. The column is measured from the
 * viewport, so its margins count from the main's content box: without that,
 * a new page starts the padding's width further in and ends as far short.
 *
 * The stylesheet walk resolves the column of a body paragraph; the capture's
 * boxes resolve it for a text-only `div`, which renders as a paragraph but
 * which the walk does not measure. Both name the main's content box.
 *
 * The same holds for a frame that is a plain wrapper: a centred container
 * around the header, the content and the footer.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function appmf_fail(string $message, string $authored): never
{
    fwrite(STDERR, "authored-page-padded-main-frame: {$message}\n{$authored}\n");
    exit(1);
}

$compile = static function (string $tag, bool $evidence): string {
    $css = '*{box-sizing:border-box}body{margin:0}p,h1{margin:0}'
        . '.cover{display:flex;flex-direction:column;padding:24px 5vw}.bar,.line{display:flex;justify-content:space-between}'
        . '.hero{display:grid;grid-template-columns:3fr 1fr;gap:40px}'
        . '@media (max-width:700px){.cover{padding:16px 20px}.hero{grid-template-columns:1fr}}';
    $page = static fn (string $title, string $copy): string => '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body>'
        . '<main class="cover" data-blocks-engine-node-id="main"><header class="bar"><a href="/">Back</a><a href="/about/">About</a><a href="/plans/">Plans</a></header>'
        . '<section class="hero"><div class="copy"><h1>' . $title . '</h1><' . $tag . ' data-blocks-engine-node-id="copy">' . $copy . '</' . $tag . '></div><div class="side"></div></section>'
        . '<footer class="line"><span>Studio</span><span>Made together</span></footer></main></body></html>';
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    foreach (array(
        'index.html' => $page('Welcome', 'A studio that builds things together with its neighbours.'),
        'about/index.html' => $page('About', 'Who we are and why we started building together.'),
        'plans/index.html' => $page('Plans', 'What we want to build next and how you can take part.'),
    ) as $path => $html) {
        $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
        // The main's border box spans the viewport and pads 72px at 1440px,
        // 20px at 390px; the copy fills the first track inside it.
        if ($evidence) $files[] = box_tree_fixture_sidecar($path, $html, array(
            'main' => array('styles' => array('display' => 'flex', 'padding-left' => '72px', 'padding-right' => '72px'), 'box' => array(0, 0, 1440, 900),
                'viewports' => array('mobile' => array('box' => array(0, 0, 390, 844), 'styles' => array('padding-left' => '20px', 'padding-right' => '20px')))),
            'copy' => array('box' => array(72, 300, 942, 40), 'viewports' => array('mobile' => array('box' => array(20, 300, 350, 60)))),
        ), 'box-tree/' . str_replace('/', '-', $path) . '.json');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['templates'], 'canonical_block_markup', 'slug')['authored-page'] ?? appmf_fail('new pages need their own template', '');
};

// 3fr of 1440 - 144 - 40 is 942px from 72px at 1440px; 350px from 20px at
// 390px. Inside the main that is no left margin, and a right margin of 354px
// at 1440px that closes to nothing at 390px.
foreach (array('stylesheet' => array('p', false), 'capture' => array('div', true)) as $case => [$tag, $evidence]) {
    $authored = $compile($tag, $evidence);
    if (!str_contains($authored, '"tagName":"main"')) appmf_fail("{$case}: new pages render inside the shared main frame", $authored);
    if (!preg_match('/margin-right:([^;"]+);margin-left:([^;"]+)"/', $authored, $margins)) appmf_fail("{$case}: new pages need the copy column", $authored);
    if ('0px' !== $margins[2]) appmf_fail("{$case}: the column starts at the frame's content edge, got margin-left {$margins[2]}", $authored);
    if (!str_starts_with($margins[1], 'clamp(0px,') || !str_ends_with($margins[1], ',354px)')) appmf_fail("{$case}: the column ends where the copy column does, got margin-right {$margins[1]}", $authored);
}

// A container 1320px wide at 1440px, 60px in, and as wide as a phone. The text
// column starts 220px into it and ends 100px before its end.
$page = static fn (string $title, string $copy): string => '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body>'
    . '<div class="shell"><header class="bar"><a href="/">Home</a><a href="/about/">About</a><a href="/plans/">Plans</a></header>'
    . '<section class="part"><div class="copy"><h1>' . $title . '</h1><p>' . $copy . '</p></div></section>'
    . '<footer class="line"><p>Made together</p></footer></div></body></html>';
$files = array(array('path' => 's.css', 'kind' => 'css', 'content' => 'body,p,h1{margin:0}.shell{margin:0 60px}.copy{margin-left:220px;margin-right:100px}@media (max-width:700px){.shell{margin:0}.copy{margin-left:0;margin-right:0}}'));
foreach (array('index.html' => 'Welcome', 'about/index.html' => 'About', 'plans/index.html' => 'Plans') as $path => $title) {
    $files[] = array('path' => $path, 'kind' => 'html', 'content' => $page($title, "Text of the {$title} page, which sits in the shared column."));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$authored = array_column($plan['templates'], 'canonical_block_markup', 'slug')['authored-page'] ?? appmf_fail('container: new pages need their own template', '');
if (!str_contains($authored, '"className":"shell"')) appmf_fail('container: new pages render inside the shared container', $authored);
if (!preg_match('/margin-right:([^;"]+);margin-left:([^;"]+)"/', $authored, $margins)) appmf_fail('container: new pages need the copy column', $authored);
if (!str_ends_with($margins[2], ',220px)') || !str_ends_with($margins[1], ',100px)')) appmf_fail("container: the margins count from the container, got left {$margins[2]} and right {$margins[1]}", $authored);

echo "authored-page-padded-main-frame: ok\n";
