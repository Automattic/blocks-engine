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

$clipped = array_fill(0, 100, $asset('.frame{height:100%}.scroll-frame-unread-height{height:100vh}'));
if (str_contains($context(SharedChromeStylesheets::projectDetachedPaintOrder($clipped, $parts, $pages)), 'overflow-y:visible')) throw new RuntimeException('Without a scroll container no frame is opened.');
$parse = new ReflectionMethod(CssSelectorMatcher::class, 'parse');
if (isset($parse->getStaticVariables()['cache']['.scroll-frame-unread-height'])) throw new RuntimeException('Height rules must not be parsed when no ancestor scrolls.');

echo "detached scroll frame selectors contract passed\n";
