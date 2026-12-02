<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// The scrolling main that held the header and footer carries only classes
// ordinary content groups share (`box`, and the core group class). A
// ratio-box group sizes a positioned image by its own height. Opening the
// scroll frame must not reset the height of those groups.
$css = 'html,body{height:100%;overflow:hidden;margin:0}main.box{overflow-y:auto}.box{box-sizing:border-box}'
    . '.ratio{position:relative;height:300px}.ratio img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
    . '.site-footer{padding:24px}'
    . '@media (max-width:767px){.data-blocks-engine-capture-desktop-document{display:none}}@media (min-width:768px){.data-blocks-engine-capture-mobile-document{display:none}}';
$files = array();
foreach (array('index.html' => 'Home', 'about.html' => 'About') as $path => $title) {
    $content = '<div id="app"><main class="box" style="height:calc(100vh - 0px)"><div class="box">'
        . '<div class="box"><header class="site-header"><a href="/index.html">Brand A</a><nav><ul><li><a href="/index.html">Home</a></li><li><a href="/about.html">About</a></li></ul></nav></header></div>'
        . '<div class="box"><section><h1>' . $title . '</h1><p>Lorem ipsum.</p></section></div>'
        . '<div class="box ratio"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="Lorem"></div>'
        . '<div class="box"><footer class="site-footer"><p>Footer text</p></footer></div>'
        . '</div></main></div>';
    $body = '';
    foreach (array('desktop', 'middle', 'mobile') as $device) $body .= '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope="">' . $content . '</div>';
    $files[$path] = '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>' . $body . '</body></html>';
}
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$parts = array_column($plan['template_parts'], null, 'area');
$assert('shared_shell' === ($parts['header']['placement']['kind'] ?? null) && 'shared_shell' === ($parts['footer']['placement']['kind'] ?? null), 'Header and footer inside the scrolling main become shared parts.');

$context = implode('', array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter($plan['assets'], static fn(array $asset): bool => str_contains((string) ($asset['path'] ?? ''), 'shared-chrome-context'))));
// Every selector of a height or scroll reset, by the hook it ends on.
preg_match_all('/([^{}]*)\{[^}]*height:auto[^}]*\}/', $context, $resets);
$hooks = array();
foreach ($resets[1] as $selectors) foreach (explode(',', $selectors) as $selector) {
    if (1 === preg_match('/([.#][\w-]+)\)?\s*(?:body)?\s*$/', trim($selector), $last)) $hooks[$last[1]] = true;
}

// The ratio-box group as each page renders it.
foreach ($plan['pages'] as $page) {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?><html><body>' . $page['canonical_block_markup'] . '</body></html>');
    $ratios = (new DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " ratio ")]') ?: array();
    $assert(3 === count($ratios), 'Each device copy keeps its ratio-box group in page content.');
    foreach ($ratios as $ratio) foreach (preg_split('/\s+/', trim($ratio->getAttribute('class'))) ?: array() as $class) {
        $assert(!isset($hooks['.' . $class]), 'The scroll-frame reset does not reach the ratio-box group through .' . $class . ': ' . $context);
    }
}
$assert(!str_contains($context, '.wp-block-group{') && !str_contains($context, ' .wp-block-group,') && !str_contains($context, ' .box'), 'No reset is addressed through a class ordinary content shares: ' . $context);
fwrite(STDOUT, "app-shell-scroll-frame-generic-hooks contract passed\n");
