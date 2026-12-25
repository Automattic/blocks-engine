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

// A page root in each captured device document sets a design-token inventory
// in one rule: a frame width the header reads, and many tokens nothing reads.
// Once the shell is detached into template parts, the parts must still
// inherit the frame width in both device documents, but the shared chrome
// copies only what the parts can read, and names each part root once: the
// tokens nothing reads would otherwise ride along on every route stylesheet
// that lifts the rule, and each root would be named once per hook, device
// document and ancestor.
$suffix = CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'mobile';
$document = static fn (string $title, string $s): string => '<div id="page-root' . $s . '" class="root">'
    . '<header id="site-header' . $s . '"><div class="bar"><nav><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></div></header>'
    . '<main id="content' . $s . '"><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
    . '<footer id="site-footer' . $s . '"><p class="note">© 2026 Example Supply</p></footer></div>';
$page = static function (string $title) use ($document, $suffix): string {
    $body = '';
    foreach (array('desktop' => array(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, ''), 'mobile' => array(CaptureEvidence::MOBILE_DOCUMENT_CLASS, $suffix)) as $device => [$class, $s]) {
        $body .= '<div class="' . $class . '" ' . CaptureEvidence::DEVICE_DOCUMENT . '="' . $device . '" ' . CaptureEvidence::DOCUMENT_SCOPE . '="">' . $document($title, $s) . '</div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
};
$device = CaptureEvidence::DEVICE_DOCUMENT;
$unread = array();
for ($i = 1; $i <= 40; ++$i) $unread[] = '--token-unread-' . $i . ':' . $i . 'px';
$css = ':root{--frame-max:9999px;--frame-gap:0px}'
    . ":where([$device=\"desktop\"],[$device=\"mobile\"]) :is(#page-root,#page-root$suffix){--frame-max:700px;--frame-gap:var(--frame-unit);--frame-unit:12px;" . implode(';', $unread) . '}'
    . '.bar{min-height:calc(min(100vw,var(--frame-max)) * .18);padding:0 var(--frame-gap)}'
    . '.note{margin:0}';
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
    $markup = preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn (array $m): string => '<div class="wp-block-template-part">' . ($parts[json_decode($m[1], true)['slug']] ?? '') . '</div>', $template);
    $markup = preg_replace('/<!-- wp:post-content\b[^>]*\/-->/', '<div class="wp-block-post-content">' . str_replace('$', '\$', $route['canonical_block_markup']) . '</div>', (string) $markup);
    $markup = DeviceGateRender::markup((string) $markup);
    $dom = HtmlSerialization::parseDocument('<html class="' . ($route['document_metadata']['root_attributes']['class'] ?? '') . '"><body>' . $markup . '</body></html>');
    // Every front-end rule this route loads that sets the frame width, and
    // the copies of the page root's rule that follow the detached parts.
    $framed = array();
    $copies = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || 'editor' === ($asset['stylesheet_target'] ?? null)) continue;
        if (!array_filter($asset['scopes'] ?? array(array('kind' => 'global')), static fn (array $scope): bool => 'global' === $scope['kind'] || $path === ($scope['source_path'] ?? null))) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$framed, &$copies): void {
            $declarations = array_column(CssRuleAnalyzer::declarationList($body), 'value', 'name');
            if ('700px' !== ($declarations['--frame-max'] ?? null)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) $framed[] = CssSelectorMatcher::parse(trim($arm));
            if (str_contains($prelude, ':has(')) $copies[] = array($prelude, $declarations);
        });
    }
    $bars = 0;
    foreach ((new DOMXPath($dom))->query('//header//*[contains(concat(" ", normalize-space(@class), " "), " bar ")]') ?: array() as $bar) {
        ++$bars;
        $inherits = false;
        for ($node = $bar; !$inherits && $node instanceof DOMElement; $node = $node->parentNode) {
            $inherits = (bool) array_filter($framed, static fn (array $selector): bool => CssSelectorMatcher::matches($node, $selector)['matches']);
        }
        $assert($inherits, "$path header bar inherits the page root's frame width");
    }
    $assert($bars >= 2, "$path renders the header bar in each device document");
    $assert(array() !== $copies, "$path loads a copy of the page root's frame width for the detached parts");
    foreach ($copies as [$prelude, $declarations]) {
        $assert('var(--frame-unit)' === ($declarations['--frame-gap'] ?? null) && '12px' === ($declarations['--frame-unit'] ?? null), "$path copy keeps the frame gap and the token it reads");
        $copied = array_values(array_filter(array_keys($declarations), static fn (string $name): bool => str_starts_with($name, '--token-unread-')));
        $assert(array() === $copied, "$path copy carries no token nothing reads (copied " . count($copied) . ')');
        // The wrappers of every part root, in both documents and as both the
        // front-end id and the editor anchor, share one `:has()` per arm
        // instead of one per root, hook and scope form.
        $arms = CssStylesheetTransformer::splitSelectorList($prelude) ?? array();
        $has = substr_count($prelude, ':has(');
        $assert($has <= 2 * count($arms), "$path copy names the part roots in one :has() per arm ($has across " . count($arms) . ' arms)');
    }
}
exit($failures ? 1 : 0);
