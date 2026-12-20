<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;

// A device-document capture sizes its header bar from a custom property the
// page root sets, in a rule scoped to each captured device document and
// carrying no route state. The root default is much larger, so a header that
// loses the root's value grows with the viewport instead of stopping at the
// frame width. Once the shell is detached into template parts, the header
// renders outside the page root: the root's custom property must follow it,
// in both device documents, on every route.
$suffix = CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'mobile';
$document = static fn (string $title, string $s): string => '<div id="page-root' . $s . '" class="root">'
    . '<header id="site-header' . $s . '"><div class="bar"><nav><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></div></header>'
    . '<main id="content' . $s . '"><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
    . '<footer id="site-footer' . $s . '"><p>© 2026 Example Supply</p></footer></div>';
$page = static function (string $title) use ($document, $suffix): string {
    $body = '';
    foreach (array('desktop' => array(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, ''), 'mobile' => array(CaptureEvidence::MOBILE_DOCUMENT_CLASS, $suffix)) as $device => [$class, $s]) {
        $body .= '<div class="' . $class . '" ' . CaptureEvidence::DEVICE_DOCUMENT . '="' . $device . '" ' . CaptureEvidence::DOCUMENT_SCOPE . '="">' . $document($title, $s) . '</div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
};
$device = CaptureEvidence::DEVICE_DOCUMENT;
$css = ':root{--frame-max:9999px}'
    . ":where([$device=\"desktop\"],[$device=\"mobile\"]) :is(#page-root,#page-root$suffix){--frame-max:700px}"
    . '.bar{min-height:calc(min(100vw,var(--frame-max)) * .18);padding:0 calc(min(100vw,var(--frame-max)) * .06)}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Welcome'),
    'about/index.html' => $page('About us'),
    'site.css' => $css,
)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL); }
};
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$assert(isset($parts['header']), 'The shared header is a template part.');
foreach ($plan['pages'] as $route) {
    $path = $route['source_path'];
    $template = $templates['index.html' === $path ? 'front-page' : 'page'] ?? $templates['page'];
    // Render the route as WordPress does: parts in place, content in post-content.
    $markup = preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn (array $m): string => '<div class="wp-block-template-part">' . ($parts[json_decode($m[1], true)['slug']] ?? '') . '</div>', $template);
    $markup = preg_replace('/<!-- wp:post-content\b[^>]*\/-->/', '<div class="wp-block-post-content">' . str_replace('$', '\$', $route['canonical_block_markup']) . '</div>', (string) $markup);
    $markup = DeviceGateRender::markup((string) $markup);
    $dom = HtmlSerialization::parseDocument('<html class="' . ($route['document_metadata']['root_attributes']['class'] ?? '') . '"><body>' . $markup . '</body></html>');
    // Every front-end rule this route loads that sets the frame width.
    $framed = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? null)) continue;
        if (!array_filter($asset['scopes'] ?? array(array('kind' => 'global')), static fn (array $scope): bool => 'global' === $scope['kind'] || $path === ($scope['source_path'] ?? null))) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$framed): void {
            if ('700px' !== (CssRuleAnalyzer::declarations($body, array('--frame-max'))[0]['value'] ?? null)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) $framed[] = CssSelectorMatcher::parse(trim($arm));
        });
    }
    $bars = 0;
    foreach ((new DOMXPath($dom))->query('//header//*[contains(concat(" ", normalize-space(@class), " "), " bar ")]') ?: array() as $bar) {
        ++$bars;
        $inherits = false;
        for ($node = $bar; !$inherits && $node instanceof DOMElement; $node = $node->parentNode) {
            $inherits = (bool) array_filter($framed, static fn (array $selector): bool => CssSelectorMatcher::matches($node, $selector)['matches']);
        }
        $documents = (new DOMXPath($dom))->query('ancestor::*[@' . $device . '][1]', $bar);
        $copy = $documents && $documents->length > 0 && $documents->item(0) instanceof DOMElement ? $documents->item(0)->getAttribute($device) : '';
        $assert($inherits, "$path $copy header bar inherits the page root's frame width");
    }
    $assert($bars >= 2, "$path renders the header bar in each device document");
}
exit($failures ? 1 : 0);
