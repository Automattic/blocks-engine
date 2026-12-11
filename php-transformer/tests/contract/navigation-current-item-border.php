<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The submenu repeats the item presentation at a second structural path,
// so the native subject has multiple alternatives in a single :is().
$source = '<!doctype html><title>Home</title>'
    . '<style>.tabs li { display:inline-block } .tabs .selected { border-bottom: 4px solid #fff }</style>'
    . '<header><nav><ul class="tabs"><li class="selected"><a href="/">Home</a></li>'
    . '<li><a href="/about">About</a><ul><li><a href="/visit">Visit</a></li></ul></li></ul></nav></header>'
    . '<main><h1>Home</h1></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toWordPressSitePlanView()['wordpress_site_plan'];
$header = array_column($plan['template_parts'], 'canonical_block_markup', 'slug')['header'];
preg_match('/<!-- wp:navigation (\{.*?\}) \/-->/', $header, $host);
$hostAttrs = json_decode($host[1], true, flags: JSON_THROW_ON_ERROR);
$menu = (new Runtime())->parseBlocks($plan['menus'][0]['block_markup']);
$css = '';
foreach ($plan['assets'] as $asset) {
    if ('css' === $asset['kind'] && 'editor' !== ($asset['stylesheet_target'] ?? '')) {
        $css .= $asset['content'] . "\n";
    }
}

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    return;
}

// Render the emitted menu and navigation scope with Core's runtime hooks.
// Never replay the captured .selected class in the rendered menu.
$renderItems = static function (array $items, string $route) use (&$renderItems): string {
    $html = '';
    foreach ($items as $item) {
        $attrs = $item['attrs'];
        $current = $route === $attrs['url'];
        $submenu = 'core/navigation-submenu' === $item['blockName'];
        $classes = array('wp-block-navigation-item', $attrs['className'] ?? '');
        if ($submenu) {
            $classes[] = 'wp-block-navigation-submenu';
        }
        if ($current) {
            $classes[] = 'current-menu-item';
        }
        $html .= '<li class="' . htmlspecialchars(implode(' ', $classes)) . '">'
            . '<a class="wp-block-navigation-item__content" href="' . htmlspecialchars($attrs['url']) . '"'
            . ($current ? ' aria-current="page"' : '') . '>' . htmlspecialchars($attrs['label']) . '</a>';
        if ($submenu) {
            $html .= '<ul class="wp-block-navigation__submenu-container">' . $renderItems($item['innerBlocks'], $route) . '</ul>';
        }
        $html .= '</li>';
    }
    return $html;
};
$probe = <<<'HTML'
<script>
const borders = [...document.querySelectorAll('.wp-block-navigation-item')].map(item => {
    const {borderBottomWidth, borderBottomStyle, borderBottomColor} = getComputedStyle(item);
    return borderBottomStyle === 'none' ? 'none' : `${borderBottomWidth} ${borderBottomStyle} ${borderBottomColor}`;
});
document.body.dataset.borders = JSON.stringify(borders);
</script>
HTML;
$temp = tempnam(sys_get_temp_dir(), 'current-nav-border-');
$file = $temp . '.html';
unlink($temp);
try {
    $expected = array('/' => array('4px solid rgb(255, 255, 255)', 'none', 'none'), '/2026/11/' => array('none', 'none', 'none'));
    $actual = array();
    foreach (array_keys($expected) as $route) {
        file_put_contents($file, '<!doctype html><style>' . $css . '</style><nav class="wp-block-navigation '
            . htmlspecialchars($hostAttrs['className']) . '"><ul class="wp-block-navigation__container">'
            . $renderItems($menu, $route) . '</ul></nav>' . $probe);
        $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        preg_match('/data-borders="([^"]+)"/', (string) $output, $result);
        $actual[$route] = json_decode(html_entity_decode($result[1] ?? '', ENT_QUOTES), true);
    }
    if ($expected !== $actual) {
        throw new RuntimeException('Only runtime-current navigation items may paint the border: ' . json_encode($actual));
    }
} finally {
    unlink($file);
}
echo "navigation-current-item-border: ok\n";
