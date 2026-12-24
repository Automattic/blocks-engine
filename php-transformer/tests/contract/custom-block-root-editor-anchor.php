<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A deeply nested component kept as a generated companion block sets its font through a
// custom property on its id. The editor renders that root as the block wrapper
// and replaces its id with `block-<clientId>`, so the id rule has to reach the
// root another way or its text falls back to a different font.
$html = '<html><head><link rel="stylesheet" href="site.css"></head><body><main><h1>Welcome</h1>'
    . str_repeat('<div>', 16) . '<x-card-grid id="site-cards" class="cards"><div><article><h3 class="label">One</h3></article><article><h3 class="label">Two</h3></article><article><h3 class="label">Three</h3></article></div></x-card-grid>' . str_repeat('</div>', 16) . '</main></body></html>';
$css = '#site-cards{--fnt:16px/1.5 serif}.label{font:var(--fnt,16px sans-serif)}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css)))->toArray()['source_reports']['wordpress_site_plan'];

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$content = null;
$find = static function (mixed $node) use (&$find, &$content): void {
    if (is_string($node) && str_contains($node, '<!-- wp:') && preg_match_all('/<!-- wp:\S+ (\{(?:(?!-->).)*\}) \/-->/s', $node, $matches)) {
        foreach ($matches[1] as $json) {
            $candidate = json_decode($json, true)['content'] ?? null;
            if (is_string($candidate) && str_contains($candidate, 'id="site-cards"')) $content ??= $candidate;
        }
    } elseif (is_array($node)) {
        foreach ($node as $child) $find($child);
    }
};
$find($plan);
$assert(null !== $content, 'The component is kept as a generated companion block.');

// The root as each surface renders it: the custom tag lowered to a div, and in
// the editor the wrapper id in place of the source id.
$root = static function (bool $editor) use ($content): DOMElement {
    $document = new DOMDocument();
    @$document->loadHTML('<html><body>' . str_replace('x-card-grid', 'div', $content) . '</body></html>');
    $element = $document->getElementById('site-cards');
    if ($editor) $element->setAttribute('id', 'block-0');
    return $element;
};
$font = static function (DOMElement $element, bool $editor) use ($plan): ?string {
    $value = null;
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '') || !in_array($asset['stylesheet_target'] ?? 'both', array($editor ? 'editor' : 'frontend', 'both'), true)) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use ($element, &$value): void {
            if (!preg_match('/(?:^|;)\s*--fnt:([^;]+)/', $body, $declaration)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                if (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector), true)['matches']) $value = trim($declaration[1]);
            }
        });
    }
    return $value;
};
$frontend = $font($root(false), false);
$assert(null !== $frontend, 'The component id sets the component font on the front end.');
$assert($frontend === $font($root(true), true), 'The component id rule reaches the component in the editor canvas.');
echo "custom-block-root-editor-anchor: passed\n";
