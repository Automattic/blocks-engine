<?php
declare(strict_types=1);

/**
 * A header taken out of flow covers whatever starts at the top of the page.
 * Captured pages bring the space below it in their own content; the templates
 * the import generates (404, listings, new pages) have to state it. They take
 * the distance captured pages share, else the header's height, and nothing
 * where the header takes its own space.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = '<style>body{margin:0}h1,p{margin:0}.top{%s}.hero{padding-top:130px}.body{max-width:880px;margin:0 auto}</style>';
$page = static fn(string $title, string $header, string $css, string $bar): string => '<html><head><title>' . $title . '</title>' . sprintf($css, $header) . '</head><body>'
    . sprintf($bar, '<header class="top" data-blocks-engine-node-id="header"><nav><a href="/">Home</a><a href="/about/">About</a><a href="/team/">Team</a></nav></header>')
    . '<main data-blocks-engine-node-id="main"><div class="hero"><h1 data-blocks-engine-node-id="title">' . $title . '</h1></div><div class="body"><p>What ' . $title . ' tells its visitors in one sentence.</p></div></main><footer><p>Footer</p></footer></body></html>';
$paths = array('Home' => 'index.html', 'About' => 'about/index.html', 'Team' => 'team/index.html');
$desktop = array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop']);

/**
 * @param array<string,int>|null $titles Captured title top per page, or null without capture evidence.
 * @param array<string,mixed> $box The header's captured box and styles.
 */
$compile = static function (string $header, ?array $titles = null, array $box = array(), array $viewports = array(), string $bar = '%s', array $extra = array()) use ($css, $page, $paths): array {
    $files = array();
    foreach ($paths as $title => $path) {
        $html = $page($title, $header, $css, $bar);
        $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
        if (null !== $titles) $files[] = box_tree_fixture_sidecar($path, $html, array('header' => $box, 'title' => array('box' => array(280, $titles[$title], 880, 60))) + $extra, '', $viewports);
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    return array('templates' => array_column($plan['templates'], 'canonical_block_markup', 'slug'), 'pages' => array_column($plan['pages'], 'canonical_block_markup', 'source_path'));
};
$fixed = array('box' => array(0, 0, 1440, 96), 'styles' => array('position' => 'fixed'));
$phoneTall = $fixed + array('viewports' => array('mobile' => array('box' => array(0, 0, 390, 180))));

$cases = array(
    'the distance most pages share' => array('150px', array('position:fixed;top:0;width:100%', array('Home' => 730, 'About' => 150, 'Team' => 150), $fixed, $desktop)),
    'no shared distance: the header height' => array('96px', array('position:fixed;top:0;width:100%', array('Home' => 730, 'About' => 150, 'Team' => 210), $fixed, $desktop)),
    'a taller phone header is cleared too' => array('180px', array('position:fixed;top:0;width:100%', array('Home' => 150, 'About' => 150, 'Team' => 150), $phoneTall, BOX_TREE_FIXTURE_VIEWPORTS)),
    'no capture evidence: the declared height' => array('90px', array('position:absolute;top:0;left:0;right:0;height:90px;display:flex')),
    'a header in normal flow' => array(null, array('height:96px', array('Home' => 150, 'About' => 150, 'Team' => 150), array('box' => array(0, 0, 1440, 96)), $desktop)),
    'a sticky header' => array(null, array('position:sticky;top:0', array('Home' => 150, 'About' => 150, 'Team' => 150), array('box' => array(0, 0, 1440, 96), 'styles' => array('position' => 'sticky')), $desktop)),
    'a box that reserves the fixed header its height' => array(null, array('position:fixed;top:0;width:100%', array('Home' => 150, 'About' => 150, 'Team' => 150), $fixed, $desktop, '<div class="space" data-blocks-engine-node-id="space">%s</div>', array('space' => array('box' => array(0, 0, 1440, 96))))),
    'a full-height side rail' => array(null, array('position:fixed;top:0;width:240px;height:100vh', array('Home' => 150, 'About' => 150, 'Team' => 150), array('box' => array(0, 0, 240, 900), 'styles' => array('position' => 'fixed')), $desktop)),
);
// Pages can place the header after their content, whose own pager is a
// navigation landmark too.
$late = array('position:fixed;top:0;width:100%', array('Home' => 150, 'About' => 150, 'Team' => 150), $fixed, $desktop, '<div class="list"><p>Entries</p><div role="navigation" data-blocks-engine-node-id="pager"><a href="/about/">Next page</a></div></div>%s', array('pager' => array('box' => array(280, 700, 880, 40))));
$cases['a header after a pager in the content'] = array('150px', $late);
$failures = array();
foreach ($cases as $name => [$expected, $arguments]) {
    ['templates' => $templates, 'pages' => $pages] = $compile(...$arguments);
    foreach (array('404', 'index', 'authored-page') as $slug) {
        $markup = $templates[$slug] ?? '';
        $found = preg_match('~<!-- wp:group (\{[^\n]*?\}) --><(?:main|div) class="wp-block-group"(?: style="([^"]*)")?>~', str_replace("-->\n<", '--><', $markup), $group) ? json_decode($group[1], true) : null;
        $top = $found['style']['spacing']['padding']['top'] ?? null;
        $painted = preg_match('/(?:^|;)padding-top:([^;]+)/', $group[2] ?? '', $style) ? $style[1] : null;
        if (null === $found || $top !== $expected || $painted !== $expected) $failures[] = "{$name}: {$slug} has " . json_encode(array($top, $painted)) . ', expected ' . json_encode($expected);
    }
    // Captured pages keep the space their own content brings.
    if (str_contains($templates['page'] ?? '', 'padding-top') || preg_grep('/"top":"(?:150|96|180|90)px"/', $pages)) $failures[] = "{$name}: a captured page changed";
}
if (array() !== $failures) {
    fwrite(STDERR, "FAIL generated-template-header-clearance\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo "generated-template-header-clearance: passed\n";
