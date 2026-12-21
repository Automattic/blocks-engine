<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A builder can wrap a menu opener and its captured dialog in their own nav
// landmark. Once the source runtime is gone, the landmark must not become a
// separate menu that drops the opener and keeps the dialog as raw HTML.
$icon = static fn(string $path, string $animation = ''): string => '<div class="icon"><div><svg viewBox="0 0 200 200"><path d="' . $path . '">' . $animation . '</path></svg></div></div>';
$compile = static function (string $opener) use ($icon): string {
    $html = '<!doctype html><html><head><style>.icon svg{width:24px;height:24px}</style></head><body><header class="site-header"><a href="/">Brand</a>'
        . '<nav aria-label="Site" class="opener-nav"><div class="opener-wrapper"><button type="button" class="hamburger-open-button" aria-label="Menu" aria-haspopup="dialog" aria-controls="site-dialog" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="site-dialog">' . $opener . '</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="site-dialog" data-blocks-engine-capture-dialog-panel="site-dialog" aria-label="Site"><div class="hamburger-menu" role="dialog" aria-modal="true" aria-label="Site"><div class="dialog-content">'
        . '<header class="dialog-header"><div class="close-wrapper"><button type="button" class="hamburger-close-button" aria-label="Close Menu" data-blocks-engine-capture-dialog-close="site-dialog">' . $icon('M171.3 158.4L113 100') . '</button></div></header>'
        . '<main><div id="menu-content"><nav class="navbar" aria-label="Site"><ul class="menu-items"><li><div><a href="/index.html">Home</a></div></li><li><div><a href="/about/index.html">About</a></div></li><li><div><a href="/about/index.html#projects">Projects</a></div></li></ul></nav></div></main>'
        . '</div></div></div></div></nav></header><main><h1>Home</h1></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = '';
    foreach (array_merge($plan['pages'] ?? array(), $plan['template_parts'] ?? array()) as $document) $markup .= ($document['canonical_block_markup'] ?? '') . "\n";
    return $markup;
};

$assert = static function (bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };

$markup = $compile($icon('M180 161.155H20v-20h160z'));
$assert(str_contains($markup, 'blocksEngineNavigationOpener'), 'the wrapped dialog opener reaches native navigation metadata');
$assert(str_contains($markup, 'M180 161.155H20v-20h160z'), 'the wrapped dialog opener keeps its authored artwork');
$assert(!str_contains($markup, '<!-- wp:html'), 'the captured dialog is not left as raw HTML beside a duplicate menu');

// Builders animate the opener icon with SMIL that only script starts
// (begin="indefinite"). Without the runtime it rests on its authored
// geometry, so it is still the native opener's artwork, and the opener and
// dialog wrapper must not fall back to raw HTML.
$animation = '<animate begin="indefinite" dur="0.2s" attributeName="d" from="M180 161.155H20v-20h160z" to="M180 101H20v-20h160z"/>';
$markup = $compile($icon('M180 161.155H20v-20h160z', $animation));
$assert(!str_contains($markup, '<!-- wp:html'), 'an opener with script-started icon animation does not become raw HTML');
$assert(1 === preg_match('/<!-- wp:navigation \{[^\n]*"blocksEngineNavigationOpener":\{"svg":"[^"]*M180 161.155H20v-20h160z/', $markup), 'an opener with script-started icon animation keeps its authored artwork on the native opener');
$assert(!preg_match('/<animate\b|\\\\u003canimate\b/i', $markup), 'the script-started animation is not carried into the native opener');
echo "Navigation opener dialog wrapper contract passed\n";
