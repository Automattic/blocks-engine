<?php
declare(strict_types=1);

/**
 * Routes compile one source-equal menu to different navigation markers when
 * their body context or their copy of the author stylesheet differs. The
 * shared header keeps one capture's markers, so each route rendering it needs
 * the rules that capture had, and only those.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$css = '.menu{display:flex;list-style:none;margin:0;padding:0}.menu a{color:#111;padding:8px;text-decoration:none}'
    . '@media(max-width:800px){.menu a{color:#eee;text-align:right}}.inner .menu a{color:#222}.own-header .own-menu a{color:#345}';
$link = static fn(string $path, string $label): string => '<li class="menu-item"><a href="' . $path . '">' . $label . '</a></li>';
$items = $link('/', 'Home') . $link('/about/', 'About') . $link('/blog/', 'Blog') . $link('/contact/', 'Contact');
$page = static function (string $title, string $body = '', string $sheet = 'main.css', string $main = '', ?string $header = null) use ($items): string {
    $header ??= '<header class="site-header"><p>Brand</p><nav class="nav"><ul class="menu">' . $items . '</ul></nav></header>';
    return '<!doctype html><html lang="en"><head><title>' . $title . '</title><link rel="stylesheet" href="/' . $sheet . '"></head><body class="' . $body . '">' . $header . '<main><h1>' . $title . '</h1><p>Copy for ' . $title . '.</p>' . $main . '</main></body></html>';
};
$ownHeader = '<header class="own-header"><nav class="own-nav"><ul class="own-menu">' . $link('/shop/', 'Shop') . $link('/cart/', 'Cart') . '</ul></nav><p>Another brand and its own long header text</p></header>';
$content = '<ul class="list"><li class="menu-item">Page content naming a menu class</li></ul>';
$site = static fn(string $main): array => array(
    'main.css' => $css,
    'variant.css' => str_replace(array('#111', '#eee'), array('#121', '#ede'), $css) . '.variant-only{color:red}',
    'index.html' => $page('Home', '', 'main.css', $main),
    'about/index.html' => $page('About', '', 'main.css', $main),
    'blog/index.html' => $page('Blog', 'inner', 'main.css', $main),
    'contact/index.html' => $page('Contact', 'inner', 'main.css', $main),
    'services/index.html' => $page('Services', 'inner', 'main.css', $main),
    'team/index.html' => $page('Team', 'inner', 'variant.css', $main),
    'press/index.html' => $page('Press', '', 'variant.css', $main),
    'own/index.html' => $page('Own', '', 'main.css', $main, $ownHeader),
);

$chrome = HeadlessChrome::find();
foreach (array('menu classes only in the header' => '', 'menu class also in page content' => $content) as $case => $main) {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $site($main)))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'] && count($part['provenance']['sources'] ?? array()) > 1));
    $assert(1 === count($headers) && 7 === count($headers[0]['provenance']['sources']), $case . ': seven routes share one header.');
    $menus = array_column($plan['menus'], 'block_markup', 'token');
    // Core's navigation, as the front end renders a part or page's markup.
    $navigation = static function (string $markup) use ($menus): string {
        preg_match('/<!-- wp:navigation (\{.*?\}) (?:\/)?-->/s', $markup, $block);
        $attributes = json_decode($block[1] ?? '{}', true);
        $source = $markup;
        foreach ($menus as $token => $menu) if (str_contains((string) ($attributes['ref'] ?? ''), ':' . $token . '}}')) $source = $menu;
        preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/s', $source, $links);
        $html = '';
        foreach ($links[1] as $json) $html .= '<li class="wp-block-navigation-item wp-block-navigation-link ' . (json_decode($json, true)['className'] ?? '') . '"><a class="wp-block-navigation-item__content" href="#">Link</a></li>';
        return '<nav class="wp-block-navigation ' . ($attributes['className'] ?? '') . '"><ul class="wp-block-navigation__container">' . $html . '</ul></nav>';
    };
    $bootstrap = '';
    foreach ($plan['writes'] as $write) if ('functions.php' === $write['target_path']) $bootstrap = $write['payload']['data'];
    $routes = BootstrapStyles::routes($bootstrap);
    $contents = array_column($plan['assets'], 'content', 'target_path');
    $documents = array();
    foreach ($plan['pages'] as $row) {
        $styles = '';
        foreach ($routes as $condition => $sequence) {
            if (!str_contains($condition, $row['entrypoint'] ? 'is_front_page()' : $row['reconciliation_identity'])) continue;
            foreach ($sequence as [$path, $media]) $styles .= '<style media="' . htmlspecialchars($media) . '">' . $contents[$path] . '</style>';
        }
        $assert('' !== $styles, $row['source_path'] . ' has a stylesheet sequence.');
        $shared = isset($headers[0]['provenance']['sources'][$row['source_path']]);
        $assert($shared === ('own/index.html' !== $row['source_path']), $case . ': only the page with its own header leaves the part.');
        $markup = $shared ? $headers[0]['canonical_block_markup'] : $row['canonical_block_markup'];
        if (!$shared) foreach ($plan['template_parts'] as $part) if (isset($part['provenance']['sources'][$row['source_path']]) && 'header' === $part['area']) $markup = $part['canonical_block_markup'];
        $root = $row['document_metadata']['root_attributes']['class'] ?? '';
        $body = $row['document_metadata']['body_attributes']['class'] ?? '';
        $documents[$row['source_path']] = '<!doctype html><html class="' . $root . '"><head><style>.wp-block-navigation .wp-block-navigation-item__content.wp-block-navigation-item__content{color:inherit}</style>' . $styles . '</head><body class="' . $body . '">' . $navigation($markup);
    }
    if ('' === $chrome) continue;
    // One browser measures every page, each in a frame of the device's width.
    $devices = array('desktop' => array(1440, 'rgb(17, 17, 17)', 'start'), 'phone' => array(500, 'rgb(238, 238, 238)', 'right'));
    $frames = '';
    foreach ($devices as $device => [$width]) foreach ($documents as $source => $html) $frames .= '<iframe title="' . $device . ' ' . $source . '" width="' . $width . '" height="300" srcdoc="' . htmlspecialchars($html, ENT_QUOTES) . '"></iframe>';
    $file = tempnam(sys_get_temp_dir(), 'shared-navigation-gates-');
    file_put_contents($file . '.html', '<!doctype html><html><body>' . $frames . '<script>addEventListener("load",()=>{const all={};for(const f of document.querySelectorAll("iframe"))all[f.title]=[...f.contentDocument.querySelectorAll("nav a")].map(a=>{const s=f.contentWindow.getComputedStyle(a);return [s.color,s.textAlign]});document.body.dataset.links=JSON.stringify(all)});</script></body></html>');
    try {
        $output = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file . '.html', 'body[data-links]');
    } finally {
        unlink($file);
        unlink($file . '.html');
    }
    preg_match('/data-links="([^"]+)"/', $output, $measured);
    $links = json_decode(html_entity_decode($measured[1] ?? '', ENT_QUOTES), true);
    foreach ($devices as $device => [, $color, $align]) foreach (array_keys($documents) as $source) {
        $expected = 'own/index.html' === $source ? array_fill(0, 2, array('rgb(51, 68, 85)', 'start')) : array_fill(0, 4, array($color, $align));
        $actual = $links[$device . ' ' . $source] ?? null;
        $assert($expected === $actual, $case . ', ' . $source . ' at ' . $device . ' width: ' . json_encode($actual));
    }
}
echo "Shared header navigation route gates contract passed.\n";
