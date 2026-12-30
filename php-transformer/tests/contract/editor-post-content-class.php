<?php
declare(strict_types=1);

/**
 * WordPress names the Post Content element `entry-content`. A framed slot
 * renders without that element on the front end, so the editor's stylesheets
 * must not match it by that class. Elements the source gave the class, and
 * slots that keep their element, still match (#9779).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/Support/BootstrapStyles.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EditorCanvasStylesheets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$compile = static function (array $styles, bool $framed): array {
    $head = '<link rel="stylesheet" href="style.css">';
    $shell = static fn(string $main): string => ($framed ? '<div class="site">' : '') . '<header><a href="index.html">Acme</a><nav><a href="index.html">Home</a><a href="post.html">Post</a></nav></header>' . $main . '<footer><p>Footer</p></footer>' . ($framed ? '</div>' : '');
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $styles + array(
        'index.html' => '<!doctype html><html><head><title>Contact</title>' . $head . '</head><body>' . $shell('<main><h1>Contact</h1><p>Reach us</p></main>') . '</body></html>',
        'post.html' => '<!doctype html><html><head><title>Post</title><meta property="og:type" content="article">' . $head . '</head><body>' . $shell('<main><article><h1>Post</h1><div class="entry-content"><p>Body</p></div></article></main>') . '</body></html>',
    )))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
$written = static fn(array $plan): array => array_map(static fn(array $write): string => (string) ($write['payload']['data'] ?? ''), array_column($plan['writes'], null, 'target_path'));
$editorFiles = static fn(array $plan): array => array_column(BootstrapStyles::registry($written($plan)['functions.php'], 'blocks_engine_presentation_styles'), 'target_path');
$slotClass = static function (array $plan): string {
    $markup = array_column($plan['templates'], 'canonical_block_markup', 'slug')['page'];
    return 'entry-content wp-block-post-content' . (str_contains($markup, WordPressSitePlan::FRAME_CONTENT_CLASS) ? ' ' . WordPressSitePlan::FRAME_CONTENT_CLASS : '');
};
/** Colours the sheet's rules state for the paragraph with this id. */
$colors = static function (string $css, string $slot, string $id): array {
    preg_match('/blocks-engine-source-p-[a-z0-9-]+/', $css, $carrier);
    $class = $carrier[0] ?? '';
    $document = new DOMDocument();
    $document->loadHTML('<div class="wp-site-blocks"><div class="' . $slot . '"><p id="page" class="' . $class . '">Reach us</p><div class="wp-block-group entry-content"><p id="source" class="' . $class . '">Body</p></div></div></div>');
    $element = $document->getElementById($id);
    $matched = array();
    (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body) use ($element, &$matched): void {
        if (!str_contains($selector, 'entry-content') || !str_contains($body, 'color:')) return;
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
            $parsed = CssSelectorMatcher::parse($arm);
            if (!$parsed['supported']) throw new RuntimeException('The test cannot read ' . $arm);
            if (CssSelectorMatcher::matches($element, $parsed)['matches']) $matched[] = $body;
        }
    });
    return $matched;
};

$css = '.entry-content p{color:#3a4750;margin-bottom:34px} body{color:#010808}';
$framed = $compile(array('style.css' => $css . '.site{display:flex;flex-direction:column}'), true);
$slot = $slotClass($framed);
$assert(str_contains($slot, WordPressSitePlan::FRAME_CONTENT_CLASS), 'The page template frames its content slot.');
$files = $written($framed);
$editor = array_values(array_filter($editorFiles($framed), static fn(string $path): bool => str_contains($files[$path], 'entry-content')));
$assert(1 === count($editor), 'The editor loads the sheet once.');
$assert(array() === $colors($files[$editor[0]], $slot, 'page'), 'A page paragraph does not match through the Post Content element in the editor.');
$assert(array() !== $colors($files[$editor[0]], $slot, 'source'), 'A group the source marked entry-content still matches in the editor.');
$assert('assets/style.css' !== $editor[0], 'The editor loads its own copy of the sheet, in place of the original.');

// The visitor's sheet is what the editor copy says without its guard.
$guard = ':where(:not(.' . WordPressSitePlan::FRAME_CONTENT_CLASS . '))';
$assert(!str_contains($files['assets/style.css'], WordPressSitePlan::FRAME_CONTENT_CLASS) && str_replace($guard, '', $files[$editor[0]]) === $files['assets/style.css'], 'The front-end sheet keeps its bytes.');
$visitor = (string) strstr($files['functions.php'], "add_action( 'wp_enqueue_scripts'");
$assert(!str_contains(substr($visitor, 0, (int) strpos($visitor, '}, 1 );')), $editor[0]), 'Visitors never load the copy.');

// The guard adds no specificity, so source rules keep their order.
$weight = static fn(string $selector): array => CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector));
$assert($weight('.entry-content p') === $weight('.entry-content' . $guard . ' p'), 'The guard adds no specificity.');

// A slot that keeps its element on the front end keeps matching.
$kept = $compile(array('style.css' => $css), false);
$assert(!str_contains($slotClass($kept), WordPressSitePlan::FRAME_CONTENT_CLASS), 'An unframed slot keeps its element.');
$assert(in_array('assets/style.css', $editorFiles($kept), true) && array() === EditorCanvasStylesheets::copies($kept['assets']), 'Without a framed slot the editor loads the original.');
$assert(array() !== $colors($written($kept)['assets/style.css'], $slotClass($kept), 'page'), 'A kept Post Content element still matches in the editor.');

// An imported sheet is reached through a copy of its importer.
$imported = $compile(array('style.css' => '@import "parts/post.css";.site{display:flex;flex-direction:column}', 'parts/post.css' => $css), true);
$copies = EditorCanvasStylesheets::copies($imported['assets']);
$assert(isset($copies['assets/style.css'], $copies['assets/parts/post.css']), 'An importer of a copied sheet is copied.');
$files = $written($imported);
$assert(in_array($copies['assets/style.css']['target_path'], $editorFiles($imported), true) && !in_array('assets/style.css', $editorFiles($imported), true), 'The editor loads the importing copy.');
$assert(str_contains($files[$copies['assets/style.css']['target_path']], $copies['assets/parts/post.css']['token']), 'The importing copy imports the guarded sheet.');
$assert(str_contains($files['assets/style.css'], (string) array_column($imported['assets'], 'token', 'target_path')['assets/parts/post.css']), 'The front-end importer is unchanged.');

// The class is guarded wherever a selector names it, and nowhere else.
$rewrite = new ReflectionMethod(EditorCanvasStylesheets::class, 'withoutFramedContent');
foreach (array(
    '.entry-content>p{a:b}' => '.entry-content%s>p{a:b}',
    'div.entry-content.x::before{a:b}' => 'div.entry-content%s.x::before{a:b}',
    'p:not(.entry-content){a:b}' => 'p:not(.entry-content%s){a:b}',
    ':is(.post,.entry-content) p{a:b}' => ':is(.post,.entry-content%s) p{a:b}',
    '.a:has(>.entry-content){a:b}' => '.a:has(>.entry-content%s){a:b}',
    '[class~="entry-content"] p{a:b}' => '[class~="entry-content"]%s p{a:b}',
    '@media (min-width:1px){.a{a:b;.entry-content &{a:b}}}' => '@media (min-width:1px){.a{a:b;.entry-content%s &{a:b}}}',
    '@scope (.entry-content){p{a:b}}' => '@scope (.entry-content%s){p{a:b}}',
    '.entry-content-wide,.my-entry-content,.entry-content\:x{a:b}' => '.entry-content-wide,.my-entry-content,.entry-content\:x{a:b}',
    '/* .entry-content */@layer a.entry-content{p{background:url(a.entry-content.png);content:".entry-content"}}' => '/* .entry-content */@layer a.entry-content{p{background:url(a.entry-content.png);content:".entry-content"}}',
) as $source => $expected) {
    $actual = $rewrite->invoke(null, $source);
    $assert(str_replace('%s', $guard, $expected) === $actual, $source . ' became ' . $actual);
}

echo "editor-post-content-class: ok\n";
