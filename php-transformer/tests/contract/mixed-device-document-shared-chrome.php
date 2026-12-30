<?php
declare(strict_types=1);

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\DeviceGateRender;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A capture scopes every author rule to the device document it styled:
// `:where([data-blocks-engine-capture-device-document="desktop"]) .site-header`.
// The outline has no block-attribute equivalent, so only that rule paints it.
$deviceRules = '<style>:where([data-blocks-engine-capture-device-document="desktop"]) .site-header{outline:3px solid rgb(0,128,128)}'
    . ':where([data-blocks-engine-capture-device-document="mobile"]) .site-header{outline:1px solid rgb(128,0,0)}'
    . ':where([data-blocks-engine-capture-device-document="desktop"]) .site-footer{outline:3px dashed rgb(0,0,128)}</style></head>';
$fixture = static fn(string $name): string => str_replace('</head>', $deviceRules, (string) file_get_contents(__DIR__ . '/fixtures/mixed-device-document-shared-chrome/' . $name . '.html'));
$oneCopy = $fixture('one-copy');
$deviceCopies = $fixture('device-copies');

// The desktop rule that paints `$landmark` must still select it where the
// template renders the part: beside post content, outside the route's own
// device document.
$paintsDetachedPart = static function (array $plan, array $part, string $landmark, string $shadow): bool {
    $document = HtmlSerialization::parseDocument('<html><body><div class="wp-site-blocks"><div class="wp-block-template-part">' . DeviceGateRender::markup((string) $part['canonical_block_markup']) . '</div><main class="wp-block-post-content"></main></div></body></html>');
    $element = $document->getElementById($landmark);
    if (!$element instanceof DOMElement) return false;
    $matched = false;
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use ($element, $shadow, &$matched): void {
            if ($matched || !str_contains($body, $shadow)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                $parsed = CssSelectorMatcher::parse(trim($selector));
                if (($parsed['supported'] ?? false) && CssSelectorMatcher::matches($element, $parsed)['matches']) $matched = true;
            }
        });
    }
    return $matched;
};

// Most routes keep one copy of the header and footer (one-copy routes are the
// dominant population), or most keep one copy per device document (one-copy
// routes are a second population with their own parts).
foreach (array('one-copy routes dominate' => array('one-copy', 'one-copy', 'one-copy', 'device', 'device'), 'device-copy routes dominate' => array('device', 'one-copy', 'one-copy', 'device', 'device')) as $case => $kinds) {
    $files = array();
    foreach (array('index.html', 'cafe/index.html', 'about/index.html', 'menu/index.html', 'events/index.html') as $position => $path) $files[$path] = 'device' === $kinds[$position] ? $deviceCopies : $oneCopy;
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

    $areas = array_column($plan['template_parts'], 'area', 'slug');
    foreach ($plan['pages'] as $page) {
        $markup = (string) $page['canonical_block_markup'];
        $assert(!str_contains($markup, '<header') && !str_contains($markup, '<footer'), "{$case}: {$page['source_path']} keeps header or footer copies in post content.");
    }
    foreach ($plan['templates'] as $template) {
        $markup = (string) $template['canonical_block_markup'];
        if (!str_contains($markup, 'wp:post-content')) continue;
        preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)"/', $markup, $references);
        $bound = array_map(static fn(string $slug): ?string => $areas[$slug] ?? null, $references[1]);
        $assert(in_array('header', $bound, true) && in_array('footer', $bound, true), "{$case}: template {$template['slug']} renders post content without a header and footer part.");
    }
    // The routes with device copies share one header part that keeps both copies.
    $deviceParts = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'] && str_contains((string) $part['canonical_block_markup'], 'SITE_HEADER--data-blocks-engine-capture-mobile')));
    $assert(1 === count($deviceParts), "{$case}: routes with the same device header copies share one header part.");
    $assert(str_contains(DeviceGateRender::markup((string) $deviceParts[0]['canonical_block_markup']), 'data-blocks-engine-capture-device-document="desktop"'), "{$case}: the device header part keeps the desktop copy.");
    // Every template-bound part, including the one-copy routes', still renders
    // with its device document's rules.
    $bound = array_filter($plan['template_parts'], static fn(array $part): bool => 'shared_shell' === ($part['placement']['kind'] ?? null));
    $assert(in_array('header', array_column($bound, 'area'), true) && in_array('footer', array_column($bound, 'area'), true), "{$case}: header and footer parts are bound by templates.");
    foreach ($bound as $part) {
        [$landmark, $shadow] = 'header' === $part['area'] ? array('SITE_HEADER', 'rgb(0,128,128)') : array('SITE_FOOTER', 'rgb(0,0,128)');
        $assert($paintsDetachedPart($plan, $part, $landmark, $shadow), "{$case}: the desktop {$part['area']} rule does not select #{$landmark} in part {$part['slug']}: " . substr((string) $part['canonical_block_markup'], 0, 300));
        // The device runtime overlays the selected document's body classes
        // onto the first element naming that document. A one-copy part
        // renders before post content, so it must not name the document
        // itself, or it takes those classes from the route's own document.
        if (str_contains((string) $part['canonical_block_markup'], '--data-blocks-engine-capture-mobile')) continue;
        $assert(!str_contains(DeviceGateRender::markup((string) $part['canonical_block_markup']), 'data-blocks-engine-capture-device-document='), "{$case}: one-copy part {$part['slug']} names a device document ahead of the route's own.");
    }
}
fwrite(STDOUT, "mixed device-document shared chrome contract passed\n");
