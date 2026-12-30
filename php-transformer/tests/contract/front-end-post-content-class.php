<?php
declare(strict_types=1);

/**
 * WordPress names the Post Content element `entry-content`. A page whose
 * source has no element with that class must not take up source rules for it
 * through that element; a page whose source has one keeps them (#9832).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$css = '.entry-content p{color:red}.entry-content img{margin-bottom:25px}';
$home = '<main><section><p>Home</p><img src="a.png"></section></main>';
$post = '<main><article><h1>Post</h1><div class="entry-content"><p>Text</p></div></article></main>';
/** @param array<string,array{0:string,1:string}> $documents Main markup and head styles by path. */
$compile = static function (array $documents, array $files = array()): array {
    foreach ($documents as $path => [$main, $head]) $files[$path] = '<!doctype html><html><head><title>' . $path . '</title>' . $head . '</head><body>' . $main . '</body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files + array('a.png' => 'x')))->toWordPressSitePlanView()['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
/** Bodies of the `entry-content` rules a page's stylesheets apply to its rendered markup, imports included. */
$applied = static function (array $plan, string $source, string $query): array {
    $page = array_column($plan['pages'], null, 'source_path')[$source];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    if (str_contains($templates['page'], WordPressSitePlan::FRAME_CONTENT_CLASS)) throw new RuntimeException('The page template keeps the Post Content element.');
    $root = $page['document_metadata']['root_attributes']['class'];
    // Only root classes the theme bootstrap emits reach the page.
    $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
    $root = implode(' ', array_filter(explode(' ', $root), static fn(string $class): bool => str_contains($bootstrap, $class)));
    $document = HtmlSerialization::parseDocument('<html class="' . $root . '"><body><div class="wp-site-blocks"><div class="entry-content wp-block-post-content">' . $page['canonical_block_markup'] . '</div></div></body></html>');
    $elements = iterator_to_array((new DOMXPath($document))->query($query), false);
    if (array() === $elements) throw new RuntimeException('The page renders ' . $query);
    $tokens = array_column($plan['assets'], 'token', 'target_path');
    $css = array_filter(array_map(static fn(array $write): string => (string) ($write['payload']['data'] ?? ''), array_column($plan['writes'], null, 'target_path')), static fn(string $path): bool => str_ends_with($path, '.css'), ARRAY_FILTER_USE_KEY);
    $targets = array_column(ThemeBootstrap::documentStylesheets($plan, $source), 'target_path');
    foreach ($targets as $target) foreach ($tokens as $path => $token) if (str_contains($css[$target], '@import') && str_contains($css[$target], $token)) $targets[] = $path;
    $matched = array();
    foreach (array_unique($targets) as $target) (new CssStylesheetTransformer())->visitStyleRules($css[$target], static function (string $selector, string $body) use ($elements, &$matched): void {
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
            if (!str_contains($arm, 'entry-content')) continue;
            $parsed = CssSelectorMatcher::parse($arm);
            if (!$parsed['supported']) throw new RuntimeException('The test cannot read ' . $arm);
            if (CssSelectorMatcher::matches($elements[0], $parsed)['matches']) $matched[] = $body;
        }
    });
    return $matched;
};
$sheets = static fn(array $plan): string => implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
$guard = '~:where\(:not\(\.be-rs?-[0-9a-f]+ \*\)\)~';

// The reduced site, as is and with a rule that keeps the sheet on both pages.
foreach (array('', 'section{padding:3px}') as $extra) {
    $style = '<style>' . $css . $extra . '</style>';
    $plan = $compile(array('index.html' => array($home, $style), 'post/index.html' => array($post, $style)));
    $assert(array() === $applied($plan, 'index.html', '//p') && array() === $applied($plan, 'index.html', '//img'), 'A page without the source class takes none of its rules.');
    $assert(1 === count($applied($plan, 'post/index.html', '//p')), 'A nested source element keeps its rule.');
    // The guard adds no specificity and changes nothing else in the sheet.
    if ('' !== $extra) {
        $written = $sheets($plan);
        $assert(2 === preg_match_all($guard, $written), 'Each selector is guarded once.');
        preg_match('~\.entry-content[^{}]*~', $written, $selector);
        $weight = static fn(string $selector): array => CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($selector));
        $assert($weight($selector[0]) === $weight((string) preg_replace($guard, '', $selector[0])), 'The guard adds no specificity.');
    }
}

// Several affected pages share one root class, through an imported sheet too.
$link = '<link rel="stylesheet" href="/style.css">';
$plan = $compile(array('index.html' => array($home, $link), 'about/index.html' => array(str_replace('Home', 'About', $home), $link), 'post/index.html' => array($post, $link)), array('style.css' => '@import "parts/post.css";section{padding:3px}', 'parts/post.css' => $css));
foreach (array('index.html', 'about/index.html') as $source) $assert(array() === $applied($plan, $source, '//p'), 'An imported sheet is guarded for ' . $source . '.');
$assert(1 === count($applied($plan, 'post/index.html', '//p')), 'An imported sheet still styles the source element.');
$assert(1 === preg_match('~:not\(\.be-rs-~', $sheets($plan)), 'Affected pages are named by one route set.');

// A page without the sheet does not make the pages with it pay for a guard.
$plan = $compile(array('index.html' => array($home, '<style>section{padding:3px}</style>'), 'post/index.html' => array($post, $style)));
$assert(0 === preg_match($guard, $sheets($plan)), 'A sheet only unaffected pages load is unchanged.');
// Neither does one whose own markup has the class, or a site without such rules.
$plan = $compile(array('index.html' => array($post, $style)));
$assert(1 === count($applied($plan, 'index.html', '//p')) && 0 === preg_match($guard, $sheets($plan)), 'A page with the source class is unchanged.');
$plan = $compile(array('index.html' => array($home, '<style>.entry-content-wide p{color:red}section{padding:3px}</style>')));
$assert(0 === preg_match($guard, $sheets($plan)) && !str_contains((string) json_encode($plan['pages']), 'be-rs-'), 'A site without such rules is unchanged.');

echo "front-end-post-content-class: ok\n";
