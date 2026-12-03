<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

// A page wrapper clips its overflow and holds a sticky transparent header and
// a hero pulled up under it by a negative margin (inside a grid, so the
// margin does not collapse through the wrapper). Detached into a template
// part, the header leaves the wrapper, which then starts below the header and
// cuts the hero off: the bare canvas shows behind the header. The vertical
// clip moves to the template root, which again spans header and content.
$compile = static function (string $pageRule): string {
    $document = static function (string $title) use ($pageRule): string {
        $inner = '<div id="page"><header class="top"><p class="brand">Fresh Greens</p></header><main><section class="hero"><h1>' . $title . '</h1></section><p>Route content</p></main><footer class="site-footer"><p>Copyright Fresh Greens</p></footer></div>';
        return '<!doctype html><html><head><style>' . $pageRule . '.top{position:sticky;top:0;height:120px}main{display:grid}.hero{margin-top:-120px;height:400px;background:#2a6}@media (max-width:600px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:601px){.data-blocks-engine-capture-mobile-document{display:none}}</style></head><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $inner . '</div><div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . str_replace('Greens</p></header>', 'Greens Mobile</p></header>', $inner) . '</div></body></html>';
    };
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $document('Home'), 'recipes/index.html' => $document('Recipes'))))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = array_column($plan['template_parts'], 'placement', 'slug');
    if ('shared_shell' !== ($parts['header']['kind'] ?? null)) throw new RuntimeException('The header renders from the template: ' . json_encode($parts));
    return str_replace(array("\n", ' {'), array('', '{'), implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content')));
};

$root = '.wp-site-blocks:has(>.wp-block-post-content #page){overflow-y:clip}';
$release = static fn(string $selector, bool $x = true): string => '.wp-site-blocks>.wp-block-post-content :is(' . $selector . '){' . ($x ? 'overflow-x:clip;' : '') . 'overflow-y:visible}';
foreach (array(
    'hidden' => array('#page{overflow:hidden}', array($root, $release('#page'))),
    'clip' => array('#page{overflow:clip}', array($root, $release('#page'))),
    'supports-scoped' => array('@supports (overflow:clip){#page{overflow:clip}}', array('@supports (overflow:clip){.wp-site-blocks', $root, $release('#page'))),
    'vertical only' => array('#page{overflow-y:clip}', array($root, $release('#page', false))),
    'horizontal only' => array('#page{overflow-x:clip}', null),
    'scrolls' => array('#page{overflow:hidden auto}', null),
) as $label => $case) {
    [$rule, $expected] = $case;
    $css = $compile($rule);
    $found = null === $expected ? !str_contains($css, $root) && !str_contains($css, '.wp-block-post-content :is(') : array() === array_filter($expected, static fn(string $piece): bool => !str_contains($css, $piece));
    if (!$found) throw new RuntimeException('FAIL ' . $label . ': template root takes the vertical clip ' . $css);
}

// A compiled rule can carry more weight than any hook selector. The release
// wraps the source selector itself, so it always outranks it.
$parts = array(array(
    'area' => 'header',
    'placement' => array('kind' => 'shared_shell'),
    'ancestor_context' => array('classes' => array('frame'), 'ids' => array('shell')),
    'canonical_block_markup' => '<!-- wp:group {"anchor":"site-header"} --><div id="site-header" class="wp-block-group"></div><!-- /wp:group -->',
));
$pages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div id="shell" class="frame"><main class="content">Content</main></div>'));
$assets = array(array('kind' => 'css', 'content' => ':where(.frame):not(#x#x.y){overflow:clip}.content{overflow:hidden}'));
$css = '';
foreach (array_reverse(SharedChromeStylesheets::projectDetachedPaintOrder($assets, $parts, $pages)) as $asset) if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome-context')) $css = (string) $asset['content'];
if ('.wp-site-blocks:has(>.wp-block-post-content #shell){overflow-y:clip}' . $release(':where(.frame):not(#x#x.y)') !== $css) throw new RuntimeException('FAIL weighted source rule: ' . $css);
echo "detached-chrome-overflow-clip: ok\n";
