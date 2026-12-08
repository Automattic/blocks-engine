<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;

// A splash home page hides the shared header and footer with a rule on a
// route-only ancestor class, scoped to each captured device document. The
// interior page shows them. Once the shell is detached into template parts,
// the splash route must still hide them at every device, and the interior
// route must not.
$suffix = CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'mobile';
$document = static fn (string $rootClass, string $title, string $s): string => '<div id="page-root' . $s . '" class="' . $rootClass . '">'
    . '<header id="site-header' . $s . '"><p>Example Supply</p><nav><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li></ul></nav></header>'
    . '<main id="content' . $s . '"><h1>' . $title . '</h1><p>' . $title . ' copy.</p></main>'
    . '<footer id="site-footer' . $s . '"><p>© 2026 Example Supply</p></footer></div>';
$page = static function (string $rootClass, string $title) use ($document, $suffix): string {
    $body = '';
    foreach (array('desktop' => array(CaptureEvidence::DESKTOP_DOCUMENT_CLASS, ''), 'mobile' => array(CaptureEvidence::MOBILE_DOCUMENT_CLASS, $suffix)) as $device => [$class, $s]) {
        $body .= '<div class="' . $class . '" ' . CaptureEvidence::DEVICE_DOCUMENT . '="' . $device . '" ' . CaptureEvidence::DOCUMENT_SCOPE . '="">' . $document($rootClass, $title, $s) . '</div>';
    }
    return '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $body . '</body></html>';
};
$css = "#site-header,#site-header$suffix{background:#222;color:#fff;padding:20px}#site-footer,#site-footer$suffix{padding:30px;background:#eee}";
// The header's rules name one captured document each; the footer's desktop
// rule names several.
$scopes = array('site-header' => array(array('desktop'), array('mobile')), 'site-footer' => array(array('desktop', 'tablet'), array('mobile')));
foreach ($scopes as $landmark => $groups) {
    foreach ($groups as $devices) {
        $scope = implode(',', array_map(static fn (string $device): string => '[' . CaptureEvidence::DEVICE_DOCUMENT . '="' . $device . '"]', $devices));
        $css .= ":where($scope) :is(#page-root,#page-root$suffix).splash :is(#$landmark,#$landmark$suffix){display:none}";
    }
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('root splash', 'Welcome'),
    'about/index.html' => $page('root', 'About us'),
    'site.css' => $css,
)))->toArray()['source_reports']['wordpress_site_plan'];

$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL); }
};
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$assert(isset($parts['header'], $parts['footer']), 'The shared header and footer are template parts.');
// The editor canvas renders blocks without their anchor ids; an element keeps
// its source id as an editor anchor class. A browser does not match `#id`
// against that class, so the editor render renames the anchor prefix in the
// markup and the CSS alike (as the importer's class naming does), and the
// selector matcher cannot lend the class an id's meaning.
$anchor = static fn (string $text): string => str_replace(EngineMarker::EDITOR_ANCHOR_PREFIX, 'editor-anchor-', $text);
foreach (array('front end' => false, 'editor' => true) as $view => $editor)
foreach ($plan['pages'] as $route) {
    $path = $route['source_path'];
    $template = $templates['index.html' === $path ? 'front-page' : 'page'] ?? $templates['page'];
    // Render the route as WordPress does: parts in place, content in post-content.
    $markup = preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn (array $m): string => '<div class="wp-block-template-part">' . ($parts[json_decode($m[1], true)['slug']] ?? '') . '</div>', $template);
    $markup = preg_replace('/<!-- wp:post-content\b[^>]*\/-->/', '<div class="wp-block-post-content">' . str_replace('$', '\$', $route['canonical_block_markup']) . '</div>', (string) $markup);
    // A device document's group renders its runtime gate on its element.
    $markup = DeviceGateRender::markup((string) $markup);
    if ($editor) $markup = (string) preg_replace('/\sid="[^"]*"/', '', $anchor((string) $markup));
    $dom = HtmlSerialization::parseDocument('<html class="' . ($route['document_metadata']['root_attributes']['class'] ?? '') . '"><body>' . $markup . '</body></html>');
    $hiding = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || ($editor ? 'frontend' : 'editor') === ($asset['stylesheet_target'] ?? null)) continue;
        if (!array_filter($asset['scopes'] ?? array(array('kind' => 'global')), static fn (array $scope): bool => 'global' === $scope['kind'] || $path === ($scope['source_path'] ?? null))) continue;
        (new CssStylesheetTransformer())->visitStyleRules($editor ? $anchor($asset['content']) : $asset['content'], static function (string $prelude, string $body) use (&$hiding): void {
            if (!preg_match('/(?:^|;)\s*display\s*:\s*none/i', $body)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) $hiding[] = CssSelectorMatcher::parse(trim($arm));
        });
    }
    $landmarks = 0;
    foreach (array('header', 'footer') as $tag) {
        foreach ($dom->getElementsByTagName($tag) as $element) {
            ++$landmarks;
            $hidden = (bool) array_filter($hiding, static fn (array $selector): bool => CssSelectorMatcher::matches($element, $selector)['matches']);
            $device = $element->parentNode instanceof DOMElement ? $element->parentNode->getAttribute('data-be-d') : '';
            $assert('index.html' === $path ? $hidden : !$hidden, "$view: $path $device $tag is " . ($hidden ? 'hidden' : 'visible'));
        }
    }
    $assert($landmarks >= 2, "$view: $path renders its header and footer");
}
exit($failures ? 1 : 0);
