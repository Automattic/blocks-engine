<?php
declare(strict_types=1);

/**
 * Only body text proves the column pages authored after the import join.
 *
 * Site builders write a site header as `<div role="banner">` and wrap its
 * action link in a text-only-looking `div`. On a page whose one paragraph is
 * hidden, that button's box was the widest "text" the capture observed, so
 * every new page rendered in a 140px column at the right edge of the viewport.
 * A landmark named by role is site chrome as its element is, and a box whose
 * whole text is a link holds a control, wherever it stands. A row flex item
 * sized by its text shows how long that text is, not a column.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/** @return array<string,string> Template markup by slug, for three captured pages sharing one body. */
function apcbt_templates(string $open, string $close, string $main, array $nodes, array $viewports = array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop'])): array
{
    $css = 'body{margin:0}.bar{display:flex;justify-content:space-between}.note{display:none}';
    $files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    foreach (array('index.html' => 'Home', 'contact/index.html' => 'Contact', 'visit/index.html' => 'Visit') as $path => $title) {
        $html = '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body>'
            . $open . '<a href="/">Studio</a><div class="action" data-blocks-engine-node-id="action">' . '<a href="/contact/"><div>Contact us</div></a></div>'
            . '<div class="tag" data-blocks-engine-node-id="tag">Open daily</div>' . $close
            . '<div class="hero"><p class="note">Write us a message.</p><h1>' . $title . '</h1></div>' . $main . '</body></html>';
        $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
        if ('index.html' !== $path) $files[] = box_tree_fixture_sidecar($path, $html, $nodes, 'box-tree/' . str_replace('/', '-', $path) . '.json', $viewports);
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array_column($plan['templates'], 'canonical_block_markup', 'slug');
}

function apcbt_check(bool $ok, string $message, array $templates): void
{
    if ($ok) return;
    fwrite(STDERR, "authored-page-captured-column-body-text: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

$chrome = array('action' => array('box' => array(1240, 20, 140, 40)), 'tag' => array('box' => array(1000, 20, 200, 40)));

// A role-named banner is chrome, as a `header` element is.
$banner = apcbt_templates('<div class="bar" role="banner">', '</div>', '', $chrome);
foreach ($banner as $slug => $markup) {
    apcbt_check(!preg_match('/margin-left:[^;"]*(?:1240|1000)px/', $markup), "{$slug} takes its column from the banner", $banner);
}

// Outside any landmark, a box that only holds a link is still not body text.
$link = apcbt_templates('<div class="bar">', '</div>', '', array('action' => $chrome['action']));
foreach ($link as $slug => $markup) {
    apcbt_check(!preg_match('/margin-left:[^;"]*1240px/', $markup), "{$slug} takes its column from a link's box", $link);
}

// A row flex item without a size of its own is as wide as its text (a
// copyright line in a bare `div` footer): that is not a column either. One
// that names its width is.
foreach (array('' => false, 'width:198px' => true, 'flex:1' => true) as $size => $expected) {
    $item = apcbt_templates('<div class="bar" data-blocks-engine-node-id="bar">', '</div><style>.tag{' . $size . '}</style>', '', array(
        'bar' => array('box' => array(0, 0, 1440, 40), 'styles' => array('display' => 'flex', 'flex-direction' => 'row')),
        'tag' => array('box' => array(60, 20, 198, 40), 'styles' => array('flex-grow' => 'flex:1' === $size ? '1' : '0', 'width' => '198px')),
    ));
    apcbt_check($expected === str_contains($item['authored-page'] ?? '', 'margin-left:clamp(20px,calc(100% - 198px),60px)'), "a row flex item styled '{$size}' " . ($expected ? 'proves' : 'does not prove') . ' a column', $item);
}

// Nor is a one-line label in a box of its own (a tab), however deep; text that
// wraps in such a box fills it.
foreach (array(20 => false, 60 => true) as $height => $expected) {
    $label = apcbt_templates('<div class="bar">', '</div>', '<div data-blocks-engine-node-id="tabs"><div class="tab"><p data-blocks-engine-node-id="label">Forum</p></div></div><style>.tab{margin:0}</style>', array(
        'tabs' => array('box' => array(18, 200, 1404, 40), 'styles' => array('display' => 'flex', 'flex-direction' => 'row')),
        'label' => array('box' => array(18, 200, 42, $height), 'styles' => array('font-size' => '16px')),
    ));
    apcbt_check($expected === str_contains($label['authored-page'] ?? '', 'margin-left:18px'), "a {$height}px tall label " . ($expected ? 'proves' : 'does not prove') . ' a column', $label);
}

// Body text beside them still proves the column, links in its prose included.
$text = apcbt_templates('<div class="bar" role="banner">', '</div>', '<div class="copy" data-blocks-engine-node-id="copy">Find us by the canal, or <a href="/visit/">plan a visit</a>.</div>', $chrome + array('copy' => array('box' => array(45, 200, 120, 72))));
apcbt_check(str_contains($text['authored-page'] ?? '', 'margin-left:clamp(20px,calc(100% - 120px),45px)'), 'new pages join the captured body text column', $text);

// A folded device copy can have its original boxes repeated in the sidecar
// even where the merged document hides it. The gate on its parent decides
// which observations can set the column for the corresponding viewport.
$devices = apcbt_templates('<div class="bar" role="banner">', '</div>',
    '<main><div data-blocks-engine-capture-device-hide="mobile"><p data-blocks-engine-node-id="wide">Visit the pottery studio on a quiet weekday.</p></div>'
    . '<div data-blocks-engine-capture-device-only="mobile"><p data-blocks-engine-node-id="narrow">Visit the pottery studio.</p></div></main>',
    array('wide' => array('box' => array(390, 200, 660, 60), 'viewports' => array('mobile' => array('box' => array(0, 200, 380, 60)))),
        'narrow' => array('box' => array(18, 200, 320, 60), 'viewports' => array('desktop' => array('box' => array(0, 200, 1100, 60))))),
    BOX_TREE_FIXTURE_VIEWPORTS);
$authored = $devices['authored-page'] ?? '';
apcbt_check(1 === preg_match('/margin-left:clamp\(18px,calc\([^)]*\),390px\)/', $authored), 'the new page follows only the text visible at each captured width', $devices);

// A filtered list can contain just one explicitly marked post card. Its
// linked title identifies the entry; its excerpt is not the page column.
$filtered = apcbt_templates('<div class="bar" role="banner">', '</div>',
    '<main><p data-blocks-engine-node-id="body-copy">Look for these makers at the market.</p>'
    . '<div><article data-hook="post-list-item"><h2><a href="/kiln-notes/">Kiln notes</a></h2>'
    . '<p data-blocks-engine-node-id="excerpt">A journal from the pottery workshop.</p></article></div></main>',
    array('body-copy' => array('box' => array(390, 200, 660, 60)), 'excerpt' => array('box' => array(250, 400, 940, 60))));
apcbt_check(str_contains($filtered['authored-page'] ?? '', '660px'), 'a sole post card cannot set the column', $filtered);

echo "authored-page-captured-column-body-text: ok\n";
