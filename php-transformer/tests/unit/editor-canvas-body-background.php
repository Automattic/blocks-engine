<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\EditorCanvasBodyBackground;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ($condition) { ++$passes; return; }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};

$rule = EditorCanvasBodyBackground::RULE;
$build = static fn (string $css): string => (new EditorCanvasBodyBackground())->supportCss($css);

// Gutenberg's iframe fallback `:where(body){background-color:white}` is unlayered,
// so it beats a layered author body background in the editor canvas only (#2917).
$assert($rule === $build('@layer base{body{background-color:var(--background);color:var(--foreground)}}'), 'layered body background-color is handed back to the author layer');
$assert($rule === $build('@layer theme,base;@layer base{html body.dark{background:#070709}}'), 'layered background shorthand on a compound body selector is handed back');
$assert($rule === $build('@media (prefers-color-scheme:dark){@layer base{body{background-color:#000}}}'), 'a layered background nested in a condition is handed back');
$assert($rule === $build('@layer base{h1,body{background-color:#000}}'), 'body inside a selector list is recognised');

$assert('' === $build('body{background-color:#000}'), 'an unlayered author background already wins, so nothing is emitted');
$assert('' === $build('@layer base{body{background-color:#000}}body{background:#111}'), 'an unlayered author background keeps precedence over the layered one');
$assert('' === $build('@layer base{body{color:#fff}.card{background:#000}}'), 'without a layered body background the editor fallback stays');
$assert('' === $build('@layer base{body .card{background:#000}.body{background:#000}}'), 'descendant and look-alike selectors do not count as the body');

// Wired into the compiled after-author support stylesheet, editor-only by selector.
$result = ( new HtmlTransformer() )->transform(
    '<style>@layer base,utilities;@layer base{body{background-color:#070709;color:#f3f2ee}}@layer utilities{.lede{font-size:2rem}}</style><main><p class="lede">Hello</p></main>'
)->toArray();
$afterAuthor = implode("\n", array_map(
    static fn (array $asset): string => (string) ($asset['content'] ?? ''),
    array_filter(is_array($result['assets'] ?? null) ? $result['assets'] : array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? ''))
));
$assert(str_contains($afterAuthor, $rule), 'a compiled layered-body page ships the editor canvas background hand-back after author CSS');

$plain = ( new HtmlTransformer() )->transform('<style>body{background-color:#070709}</style><main><p>Hello</p></main>')->toArray();
$assert(! str_contains(json_encode($plain) ?: '', 'revert-layer'), 'a compiled unlayered-body page ships no hand-back');

// Reduced import from #3602: core resets body margin in both rendering contexts.
foreach (array(
    array('', true, '8px'),
    array('body{margin:0}', true, '0'),
    array('', false, '0'),
) as [$marginCss, $isDocument, $expected]) {
    $html = '<!doctype html><html><head><meta charset="utf-8"><title>Body margin</title>'
        . '<style>body{background:#f3f5f8;font-family:sans-serif}.bar{background:#111f38;color:#fff;padding:12px}.hero{background:#2b4a7a;color:#fff;padding:40px}'
        . $marginCss . '</style></head><body><div class="bar">Call 346-336-6686</div><section class="hero"><h1>Steel buildings</h1><p>Engineered to your spec.</p></section></body></html>';
    if (! $isDocument) {
        $html = preg_replace('/<!doctype html>|<\/?(?:html|head|body)\b[^>]*>|<meta[^>]*>|<title>.*?<\/title>/i', '', $html) ?? '';
    }
    $import = (new HtmlTransformer())->transform($html)->toArray();
    $css = implode("\n", array_map(
        static fn (array $asset): string => (string) ($asset['content'] ?? ''),
        array_filter($import['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))
    ));
    foreach (array('', 'editor-styles-wrapper') as $bodyClass) {
        $document = new DOMDocument();
        $document->loadHTML('<html><body class="' . $bodyClass . '"><div>Band</div></body></html>');
        $body = $document->getElementsByTagName('body')->item(0);
        $properties = '0' === $expected ? array('margin') : array('margin-top', 'margin-right', 'margin-bottom', 'margin-left');
        $resolved = (new StaticCssCascade($document, ':where(body){margin:0}' . $css))->resolve($body, $properties, array());
        $expectedSides = array_fill_keys($properties, $expected);
        ksort($expectedSides);
        $assert($expectedSides === $resolved, 'import resolves ' . $expected . ' over core body reset in ' . ($bodyClass ?: 'frontend'));
    }
    if ('8px' === $expected) {
        $assert(str_contains($css, 'body,body.editor-styles-wrapper{margin-top:8px;margin-right:8px;margin-bottom:8px;margin-left:8px}'), 'import restores the 8px UA margin on the frontend and editor canvas (x=8, width=1424 at 1440px)');
    } elseif ($isDocument) {
        $assert(str_contains($css, 'margin:0') && ! str_contains($css, 'margin-top:8px'), 'author margin 0 survives without a UA override (x=0, width=1440 at 1440px)');
    } else {
        $assert(! str_contains($css, 'body,body.editor-styles-wrapper{margin-'), 'a fragment leaves the host body margin unchanged (x=0, width=1440 at 1440px)');
    }
}

// #6513: a stray top-level `}` after the author's body reset invalidates only
// the rule that follows it, so body{margin:0} is still seen and no 8px UA
// margin is restored over it.
$stray = (new HtmlTransformer())->transform(
    '<!doctype html><html><head><style>body{margin:0}}.stray{color:red}.bar{background:#111f38;color:#fff;padding:12px}</style></head>'
    . '<body><div class="bar">Call 346-336-6686</div><p class="stray">Hello</p></body></html>'
)->toArray();
$strayCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($stray['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
$assert(! str_contains($strayCss, 'body,body.editor-styles-wrapper{margin-'), 'a stray brace after body{margin:0} does not hide the author margin reset');

// #5686: a source that paints its canvas on html keeps a transparent body, so
// a fixed z -1 body::before backdrop shows above the canvas instead of under
// the theme background core paints on body. Any body background, class-bound
// or conditional, keeps core's body paint.
$backdrop = 'html{background:#14140a}body{margin:0}body:before{content:"";position:fixed;inset:0;z-index:-1;background:#c33}';
foreach (array(
    'html-owned canvas' => array('', '', true),
    'body paints too' => array('body{background:#000}', '', false),
    'class-bound body paint' => array('.site{background-color:#000}', ' class="site"', false),
    'conditional body paint' => array('@media (max-width:600px){body{background-image:url(a.png)}}', '', false),
) as $case => [$extraCss, $bodyAttributes, $transparent]) {
    $import = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $backdrop . $extraCss . '</style></head><body' . $bodyAttributes . '><main><p>Book a table</p></main></body></html>')->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($import['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
    $document = new DOMDocument();
    $document->loadHTML('<html><body class="editor-styles-wrapper"><div>Band</div></body></html>');
    // Core's global-styles root background, as WordPress prints it.
    $resolved = (new StaticCssCascade($document, ':root :where(body){background-color:#14140a}' . $css))->resolve($document->getElementsByTagName('body')->item(0), array('background-color'), array());
    $assert($transparent === in_array($resolved['background-color'] ?? '', array('transparent', 'none'), true), $case . ': body ' . ($transparent ? 'stays transparent over core\'s root background' : 'keeps a painted background') . ' (got ' . ($resolved['background-color'] ?? '') . ')');
}

// #8378: the UA's 8px body margin collapses with `.content{margin:35px auto}`
// in the source (h1 at y=35). Core's `.wp-block-post-content{display:flow-root}`
// stopped that collapse after import (h1 at y=43), so the page's post content
// goes back to block.
$collapse = static function (string $bodyCss, bool $isDocument = true): string {
    $html = '<!DOCTYPE html><html><head><title>Reduced</title><style>html{background:#edeff0}.content{max-width:600px;margin:35px auto}' . $bodyCss . '</style></head><body><div class="content"><h1>Listing</h1></div></body></html>';
    if (! $isDocument) {
        $html = '<style>.content{max-width:600px;margin:35px auto}</style><div class="content"><h1>Listing</h1></div>';
    }
    $import = (new HtmlTransformer())->transform($html)->toArray();
    return implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($import['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
};
$postContentDisplay = static function (string $css, string $wrapper = ''): string {
    $document = new DOMDocument();
    $document->loadHTML('<html><body><div class="wp-site-blocks">' . $wrapper . '<div class="entry-content wp-block-post-content is-layout-flow"><div class="wp-block-group content"><h1>Listing</h1></div></div>' . ('' === $wrapper ? '' : '</li></ul>') . '</div></body></html>');
    $postContent = (new DOMXPath($document))->query('//div[contains(@class,"wp-block-post-content")]')->item(0);
    // Core's post-content block style, as WordPress prints it before the import's CSS.
    return (new StaticCssCascade($document, '.wp-block-post-content{display:flow-root}' . $css))->resolve($postContent, array('display'), array())['display'] ?? '';
};
$reduced = $collapse('');
$assert(str_contains($reduced, EditorCanvasBodyBackground::POST_CONTENT_FLOW_RULE), 'a UA body margin over a margined first block emits the post-content collapse rule');
$assert('block' === $postContentDisplay($reduced), 'the page post content renders as block, so body 8px and .content 35px collapse to y=35 (got ' . $postContentDisplay($reduced) . ')');
$assert('flow-root' === $postContentDisplay($reduced, '<ul class="wp-block-post-template"><li class="wp-block-post">'), 'post content inside a query loop card keeps core\'s flow-root');
$assert(str_contains($collapse('body{margin:20px 0 0}'), EditorCanvasBodyBackground::POST_CONTENT_FLOW_RULE), 'an authored nonzero top margin collapses too');
$assert(str_contains($collapse('body{padding:0;border:none}'), EditorCanvasBodyBackground::POST_CONTENT_FLOW_RULE), 'zero padding and no border leave the margins collapsing');
foreach (array(
    'body{margin:0}' => 'a zero body margin',
    'body{padding:10px}' => 'body padding',
    'body{border-top:1px solid #000;border-bottom:1px solid #000}' => 'body borders',
    'body{display:flex}' => 'a flex body',
) as $bodyCss => $reason) {
    $assert(str_contains($collapse($bodyCss), EditorCanvasBodyBackground::POST_CONTENT_FLOW_RULE), $reason . ' still has no post-content wrapper in the source');
}
$assert(! str_contains($collapse('', false), EditorCanvasBodyBackground::POST_CONTENT_FLOW_RULE), 'a fragment leaves the host post content alone');

// A header whose floated full-width column overhangs it by 1px leaves that
// float in the root flow. The source content flows under it (h1 at x=150);
// core's flow-root post content is a new formatting context that must not
// overlap the float, so it sat beside it in the 150px right gutter (x=1290).
// The source never has the post-content wrapper, whatever its body margin.
$overhang = (new HtmlTransformer())->transform('<!DOCTYPE html><html><head><title>Reduced</title><style>body{margin:0}.container{width:600px;margin:0 auto}.container:after{content:"";display:table;clear:both}.col{float:left;width:100%}.header{height:100px}.header .col{height:101px}</style></head><body><header class="header"><div class="container"><div class="col">Example Shop</div></div></header><div class="container"><h1>Welcome</h1></div></body></html>')->toArray();
$overhangCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($overhang['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
$assert('block' === $postContentDisplay($overhangCss), 'with body{margin:0} the page post content still renders as block, so it flows under a header float as the source content does (got ' . $postContentDisplay($overhangCss) . ')');
$assert('flow-root' === $postContentDisplay($overhangCss, '<ul class="wp-block-post-template"><li class="wp-block-post">'), 'a query loop card keeps core\'s flow-root with body{margin:0}');

if ($failures > 0) {
    fwrite(STDERR, "editor-canvas-body-background: {$failures} failure(s), {$passes} passed\n");
    exit(1);
}
echo "editor-canvas-body-background: {$passes} passed\n";
