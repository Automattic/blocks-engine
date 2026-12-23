<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

// A detached part's scrolling ancestor is opened once the part renders from
// the template. Percentage heights are common and route projections repeat
// them: a height is read only once a scroll container is found.
$parts = array(array(
    'area' => 'footer',
    'placement' => array('kind' => 'shared_shell'),
    'ancestor_context' => array('classes' => array('frame'), 'ids' => array()),
    'canonical_block_markup' => '<!-- wp:group {"anchor":"site-footer"} --><div id="site-footer" class="wp-block-group"></div><!-- /wp:group -->',
));
$pages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div class="frame"><main class="content">Content</main></div>'));
$asset = static fn(string $css): array => array('kind' => 'css', 'content' => $css);
$context = static function (array $assets): string {
    foreach (array_reverse($assets) as $asset) if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome-context')) return (string) $asset['content'];
    return '';
};
$reset = '.wp-site-blocks .wp-block-post-content .frame,.editor-styles-wrapper .frame{height:auto!important;overflow-y:visible!important}';

$scrolling = array_fill(0, 100, $asset('.frame{height:100%}.content{height:100%}.frame{overflow-y:auto}'));
if (!str_contains($context(SharedChromeStylesheets::projectDetachedPaintOrder($scrolling, $parts, $pages)), $reset)) throw new RuntimeException('A scrolling detached ancestor must be opened.');

// A generic ancestor-context class may find the scrolling candidate, but
// only the class unique to the matched frame may name it in the reset.
$genericPages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div class="frame actual-scroll"><main class="frame">Content</main><aside class="frame">Aside</aside></div>'));
$genericReset = str_replace('.frame', '.actual-scroll', $reset);
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('.actual-scroll{height:100vh;overflow-y:auto}')), $parts, $genericPages));
if (!str_contains($css, $genericReset) || str_contains($css, '.wp-block-post-content .frame')) throw new RuntimeException('A scroll frame discovered through a generic class must still use its unique reset hook.');

// An ancestor-context class can also sit on content inside the scroller.
// Side-by-side boxes sized to their row there are content, not frames, and
// must not stop the scroller around them from being opened.
$filledParts = $parts;
$filledParts[0]['ancestor_context']['classes'] = array('page-wrapper', 'owned');
$filledPages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div class="page-wrapper owned"><main><div class="row"><div class="panel owned">A</div><div class="panel owned">B</div></div></main></div>'));
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('.page-wrapper{display:flex;flex-direction:column;height:100dvh;overflow-y:auto}.panel{height:100%}')), $filledParts, $filledPages));
if (!str_contains($css, str_replace('.frame', '.page-wrapper', $reset)) || str_contains($css, '.panel')) throw new RuntimeException('Sized content inside the scroll frame must not block opening the frame: ' . $css);

// Scrolling content inside the frame (a menu drawer and a search results
// list in an inline header) can carry the same hook class side by side.
// It scrolls inside the frame and must not stop the frame from opening,
// on any route.
$drawerPages = array();
foreach (array('index.html', 'about.html') as $path) $drawerPages[] = array('source_path' => $path, 'canonical_block_markup' => '<div class="page-wrapper owned"><header><div class="drawer owned">Menu</div><div class="results owned">Results</div></header><main>Content</main></div>');
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('.page-wrapper{height:100dvh;overflow-y:auto}.drawer{overflow-y:auto}.results{overflow:auto}')), $filledParts, $drawerPages));
if (!str_contains($css, str_replace('.frame', '.page-wrapper', $reset)) || str_contains($css, '.drawer') || str_contains($css, '.results')) throw new RuntimeException('Scrolling content inside the scroll frame must not block opening the frame: ' . $css);
// Side-by-side scrollers that no frame encloses stay ambiguous: nothing opens.
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('.drawer{overflow-y:auto}.results{overflow:auto}')), $filledParts, $drawerPages));
if (str_contains($css, 'overflow-y:visible')) throw new RuntimeException('Side-by-side scrollers without an enclosing frame must not be opened: ' . $css);

// An embed box that scrolls its iframe shares only an engine class with the
// footer's ancestors. It never enclosed the footer and keeps its height.
$embedParts = $parts;
$embedParts[0]['ancestor_context'] = array('classes' => array('page-wrapper', 'blocks-engine-css-owned-layout'), 'ids' => array('site-root'));
$embedPages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div id="site-root" class="page-wrapper blocks-engine-css-owned-layout"><main><div id="embed" class="blocks-engine-css-owned-layout"><iframe src="https://example.test/"></iframe></div></main></div>'));
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('#embed{height:1776px;overflow:scroll}#site-root{height:100%}')), $embedParts, $embedPages));
if (str_contains($css, '#embed') || str_contains($css, 'overflow-y:visible')) throw new RuntimeException('A scrolling embed that shares only an engine class with the ancestors must keep its height: ' . $css);
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($asset('#embed{height:1776px;overflow:scroll}#site-root{height:100vh;overflow-y:auto}')), $embedParts, $embedPages));
if (!str_contains($css, str_replace('.frame', '#site-root', $reset)) || str_contains($css, '#embed')) throw new RuntimeException('The real frame around a scrolling embed must still open, without the embed: ' . $css);

$clipped = array_fill(0, 100, $asset('.frame{height:100%}.scroll-frame-unread-height{height:100vh}'));
if (str_contains($context(SharedChromeStylesheets::projectDetachedPaintOrder($clipped, $parts, $pages)), 'overflow-y:visible')) throw new RuntimeException('Without a scroll container no frame is opened.');
$parse = new ReflectionMethod(CssSelectorMatcher::class, 'parse');
if (isset($parse->getStaticVariables()['cache']['.scroll-frame-unread-height'])) throw new RuntimeException('Height rules must not be parsed when no ancestor scrolls.');

echo "detached scroll frame selectors contract passed\n";
