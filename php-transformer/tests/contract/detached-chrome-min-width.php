<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

// A fixed-width page frame encloses header, content and footer. Detached into
// shared parts, the header and footer must keep the frame's minimum width, or
// their content centered against it shifts off-screen in narrow viewports.
$compile = static function (string $frameRule, string $bodyClass = '', string $generic = ''): string {
    $document = static function (string $title) use ($frameRule, $bodyClass, $generic): string {
        $inner = '<div class="frame"><header class="site-top"><p class="brand">Studio</p></header><main><h1>' . $title . '</h1><p>Route content</p></main><footer class="site-footer"><p>Copyright Studio</p></footer></div>';
        // Builder output can give every element one generic class.
        if ('' !== $generic) $inner = (string) preg_replace(array('/class="/', '/<(main|h1|p)>/'), array('class="' . $generic . ' ', '<$1 class="' . $generic . '">'), $inner);
        return '<!doctype html><html><head><style>' . $frameRule . '.brand{margin-left:calc((100% - 980px) / 2)}@media (max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:601px){.data-blocks-engine-capture-mobile-document{display:none}}</style></head><body' . ('' === $bodyClass ? '' : ' class="' . $bodyClass . '"') . '><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $inner . '</div><div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . str_replace('Studio</p>', 'Mobile Studio</p>', $inner) . '</div></body></html>';
    };
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $document('Home'), 'about/index.html' => $document('About'))))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = array_column($plan['template_parts'], 'placement', 'slug');
    if ('shared_shell' !== ($parts['header']['kind'] ?? null) || 'shared_shell' !== ($parts['footer']['kind'] ?? null)) throw new RuntimeException('Header and footer are detached shared parts: ' . json_encode($parts));
    return implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
};

$root = '.wp-site-blocks:has(>.wp-block-post-content .frame){min-width:980px}';
foreach (array(
    'unconditional' => array('.frame{min-width:980px}', $root),
    'media-scoped' => array('@media (min-width:601px){.frame{min-width:980px}}', '@media (min-width:601px){' . $root),
    'no minimum' => array('.frame{min-width:0}', null),
    // The source body context excludes the minimum (a fixed-width frame only
    // for non-responsive documents), so the template root must not carry it.
    'body-context excluded' => array('body:not(.responsive) .frame{min-width:980px}', null, 'responsive'),
    'body-context included' => array('body.fixed .frame{min-width:980px}', $root, 'fixed'),
) as $label => $case) {
    [$rule, $expected] = $case;
    $css = $compile($rule, $case[2] ?? '');
    $found = null === $expected ? !str_contains($css, '.wp-site-blocks:has(>.wp-block-post-content .frame){min-width') : str_contains(str_replace(array("\n", ' {'), array('', '{'), $css), $expected);
    if (!$found) throw new RuntimeException('FAIL ' . $label . ': template root minimum width');
}
// A class every element carries is in the ancestor context but does not
// identify the frame, so it must not become the template root's hook.
$css = str_replace(array("\n", ' {'), array('', '{'), $compile('.el.frame{min-width:980px}', '', 'el'));
if (str_contains($css, '.wp-block-post-content .el')) throw new RuntimeException('FAIL generic class: a class every element carries is a hook');
if (!str_contains($css, $root)) throw new RuntimeException('FAIL generic class: the frame keeps its identifying hook');

// Repeated route projections of the same rules emit each minimum once. Within
// a rule, hooks follow the selector list, then the order the ancestors are
// listed in; a selector names its ancestor by id, class or tag alike.
$parts = array(array(
    'area' => 'footer',
    'placement' => array('kind' => 'shared_shell'),
    'ancestor_context' => array('classes' => array('frame'), 'ids' => array('shell')),
    'canonical_block_markup' => '<!-- wp:group {"anchor":"site-footer"} --><div id="site-footer" class="wp-block-group"></div><!-- /wp:group -->',
));
$pages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div id="shell"><div class="frame"><main class="content">Content</main></div></div>'));
$assets = array_fill(0, 50, array('kind' => 'css', 'content' => '.frame,#shell{min-width:980px}div{min-width:50em}.content{min-width:10px}'));
$css = '';
foreach (array_reverse(SharedChromeStylesheets::projectDetachedPaintOrder($assets, $parts, $pages)) as $asset) if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome-context')) $css = (string) $asset['content'];
$hook = static fn(string $hook, string $minimum): string => '.wp-site-blocks:has(>.wp-block-post-content ' . $hook . '){min-width:' . $minimum . '}';
if ($hook('.frame', '980px') . $hook('#shell', '980px') . $hook('#shell', '50em') . $hook('.frame', '50em') !== $css) throw new RuntimeException('FAIL repeated projections: template root minimum widths ' . $css);

// Template rules are shared across routes. A class that branches on another
// route is unsafe even when it names only the frame on the matching route.
$parts[0]['ancestor_context']['classes'] = array('el', 'frame');
$pages[0]['canonical_block_markup'] = '<div class="el frame"><main>Content</main></div>';
$pages[] = array('source_path' => 'about/index.html', 'canonical_block_markup' => '<div class="el"><main class="el">Content</main><aside class="el">Aside</aside></div>');
$assets = array(array('kind' => 'css', 'content' => '.frame{min-width:980px}'));
$css = '';
foreach (array_reverse(SharedChromeStylesheets::projectDetachedPaintOrder($assets, $parts, $pages)) as $asset) if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome-context')) $css = (string) $asset['content'];
if ($root !== $css) throw new RuntimeException('FAIL cross-route generic class: ' . $css);
echo "detached-chrome-min-width: ok\n";
