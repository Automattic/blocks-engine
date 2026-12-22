<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\EditorCanvasBodyBackground;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// The body itself is the viewport-high flex column that holds the header, the
// content and the footer. The import puts .wp-site-blocks and post content
// between them, so a short page's spare height ended up below its footer.
$failures = array();
$assert = static function (bool $ok, string $message) use (&$failures): void { if (!$ok) $failures[] = $message; };
$browser = HeadlessChrome::find();
$base = 'html,body,h1,p{margin:0}header{height:60px;background:#ddd}footer{height:80px;background:#ccc}';
$shell = 'body{min-height:100vh;display:flex;flex-direction:column}';
$cases = array(
    'growing main' => array($shell . 'main{flex:1}', true),
    'auto footer margin' => array($shell . 'footer{margin-top:auto}', true),
    'gap between the regions' => array($shell . 'body{gap:24px}main{flex:1}', true),
    'centred column' => array($shell . 'body{justify-content:center;align-items:center}header,footer{width:100%}', true),
    'shell on narrow viewports only' => array('@media (max-width:800px){' . $shell . 'main{flex:1}}', true),
    'shell on wide viewports only' => array('main{margin:30px 0}@media (min-width:1200px){' . $shell . 'main{flex:1}}', true),
    'one route with a block body' => array($shell . 'main{flex:1}', true, 'body{display:block}main{margin:30px 0}'),
    'block body' => array('body{min-height:100vh}main{margin:30px 0}', false),
    'row body' => array('body{min-height:100vh;display:flex}main{flex:1}', false),
    'content-high column' => array('body{display:flex;flex-direction:column}main{flex:1}', false),
);
// Every page is a frame of one document, so its viewport is exactly the size
// under test whatever chrome the browser window has.
$frames = $checks = $footers = array();
$frame = static function (string $html, int $width) use (&$frames): int {
    $frames[] = '<iframe style="border:0;width:' . $width . 'px;height:900px" srcdoc="' . htmlspecialchars($html, ENT_QUOTES) . '"></iframe>';
    return count($frames) - 1;
};
$measure = static function (array $frames) use ($browser): array {
    $directory = HeadlessChrome::tempDirectory() . '/body-shell-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $script = '<script>onload=()=>{document.body.dataset.geometry=JSON.stringify([...document.querySelectorAll("iframe")].map(frame=>{const page=frame.contentDocument;const box=s=>{const r=page.querySelector(s).getBoundingClientRect();return[r.left,r.top,r.width,r.height].map(Math.round)};return{viewport:page.defaultView.innerHeight,document:page.documentElement.scrollHeight,header:box("header"),main:box("main"),footer:box("footer")}}))}</script>';
    file_put_contents($directory . '/page.html', '<!doctype html><body>' . implode('', $frames) . $script . '</body>');
    exec(HeadlessChrome::command($browser) . ' --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --virtual-time-budget=5000 --dump-dom ' . escapeshellarg('file://' . $directory . '/page.html') . ' 2>/dev/null', $output, $status);
    exec('rm -rf ' . escapeshellarg($directory));
    if (0 !== $status || 1 !== preg_match('/data-geometry="([^"]+)"/', implode("\n", $output), $match)) throw new RuntimeException('Browser reports no geometry.');
    return json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
};
$runtime = new Runtime();
foreach ($cases as $case => $definition) {
    [$css, $isShell] = $definition;
    $files = array();
    foreach (array('index' => 'Home', 'about/index' => 'About', 'visit/index' => 'Visit') as $path => $title) {
        $files[$path . '.html'] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $base . $css . ('About' === $title ? $definition[2] ?? '' : '') . '</style></head><body><header><p>Studio</p></header><main><h1>' . $title . '</h1><p' . ('Visit' === $title ? ' style="height:1200px"' : '') . '>Route content</p></main><footer><p>Copyright Studio</p></footer></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = array_column($plan['template_parts'], null, 'slug');
    $assert(isset($parts['header'], $parts['footer']), $case . ': both landmarks are shared parts');
    $compiled = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
    $assert($isShell === str_contains($compiled, EditorCanvasBodyBackground::VIEWPORT_SHELL_RULES), $case . ': ' . ($isShell ? 'hands the body layout to the site wrapper' : 'leaves the wrappers alone'));
    if ('' === $browser) continue;
    $presets = '';
    $theme = json_decode(array_column($plan['writes'], null, 'target_path')['theme.json']['payload']['data'], true);
    foreach ($theme['settings']['spacing']['spacingSizes'] ?? array() as $preset) $presets .= '--wp--preset--spacing--' . $preset['slug'] . ':' . $preset['size'] . ';';
    $assets = array_column($plan['assets'], null, 'target_path');
    $editorCss = ':root{' . $presets . '}' . $compiled;
    $render = static function (string $markup, string $content = '') use (&$render, $runtime, $parts): string {
        $html = '';
        foreach ($runtime->parseBlocks($markup) as $block) {
            if ('core/template-part' === $block['blockName']) {
                $html .= '<div class="' . $block['attrs']['className'] . ' wp-block-template-part">' . $render($parts[$block['attrs']['slug']]['canonical_block_markup']) . '</div>';
            } elseif ('core/post-content' === $block['blockName']) {
                $html .= '<div class="entry-content wp-block-post-content is-layout-flow">' . $render($content) . '</div>';
            } else {
                $child = 0;
                foreach ($block['innerContent'] ?? array() as $fragment) $html .= null === $fragment ? $render($runtime->serializeBlocks(array($block['innerBlocks'][$child++]))) : $fragment;
            }
        }
        return $html;
    };
    $templates = ThemeTemplates::rendered($plan);
    foreach ($plan['pages'] as $page) {
        if (!in_array($page['source_path'], array('about/index.html', 'visit/index.html'), true)) continue;
        $tall = 'visit/index.html' === $page['source_path'];
        $frontend = ':root{' . $presets . '}';
        foreach (ThemeBootstrap::documentStylesheets($plan, $page['source_path']) as $sheet) if ('editor' !== $sheet['stylesheet_target']) $frontend .= $assets[$sheet['target_path']]['content'] . "\n";
        $document = static fn(string $css, string $bodyClass, string $htmlStyle = ''): string => '<!doctype html><html class="' . $page['document_metadata']['root_attributes']['class'] . '" style="' . $htmlStyle . '"><head><style>.wp-block-post-content{display:flow-root}' . $css . ThemeBootstrap::FRONTEND_SHELL_TRANSPORT_CSS . '</style></head><body class="' . $bodyClass . '"><div class="wp-site-blocks">' . $render($templates['page'], $page['canonical_block_markup']) . '</div></body></html>';
        foreach (array(768, 1280) as $width) {
            $source = $files[$page['source_path']];
            $output = $document($frontend, 'page');
            $label = $case . ', ' . ($tall ? 'tall' : 'short') . ' page at ' . $width . 'x900';
            // A row body and a content-high column are not viewport shells:
            // the assertion above keeps their wrappers as they were.
            if ($isShell || 'block body' === $case) $checks[] = array($label, $frame($source, $width), $frame($output, $width));
            if ('growing main' !== $case) continue;
            $footers[] = array($label, array_key_last($frames), $tall);
            if (768 !== $width || $tall) continue;
            // The admin bar's root offset moves the whole page down, no more.
            $offset = 'margin-top:32px!important';
            $checks[] = array($label . ' under the admin bar', $frame(str_replace('<html>', '<html style="' . $offset . '">', $source), $width), $frame($document($frontend, 'page admin-bar', $offset), $width));
            // The canvas keeps the wrappers' own boxes.
            $editor = $document($editorCss, 'editor-styles-wrapper');
            $checks[] = array($label . ' in the editor canvas', $frame(str_replace(EditorCanvasBodyBackground::VIEWPORT_SHELL_RULES, '', $editor), $width), $frame($editor, $width));
        }
    }
}
if ('' !== $browser) {
    $geometry = $measure($frames);
    foreach ($checks as [$label, $expected, $actual]) $assert($geometry[$expected] === $geometry[$actual], $label . ': expected ' . json_encode($geometry[$expected]) . ' got ' . json_encode($geometry[$actual]));
    foreach ($footers as [$label, $index, $tall]) {
        $bottom = $geometry[$index]['footer'][1] + $geometry[$index]['footer'][3];
        $assert(900 === $geometry[$index]['viewport'] && ($tall ? $bottom > 900 : 900 === $bottom), $label . ': footer bottom is ' . $bottom);
    }
}
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "body-viewport-shell: ok\n";
