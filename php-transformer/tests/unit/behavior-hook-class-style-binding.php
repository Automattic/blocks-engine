<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// An unstyled behavior hook (`js-block-header-descr`, Tilda's section
// headers) is dropped from the emitted className. Its class-style
// observation must be keyed the same way, or text that only differs from a
// bound sibling by a hook class keeps its colour and font CSS-owned, and a
// Global Styles change never reaches it.
$css = ".descr{font-family:'Sans',Arial,sans-serif;color:#000000}.js-styled{margin:0}";
$html = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body>'
    . '<div class="plain descr">Plain copy</div>'
    . '<div class="js-hook descr">Hooked copy</div>'
    . '<div class="js-styled descr">Styled hook copy</div>'
    . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html, 'site.css' => $css),
))->toArray();

$rows = $result['source_reports']['compiled_site']['pages'][0]['design_usage']['class_styles'];
$keys = array_column($rows, 'classes');
$assert(in_array('descr', $keys, true), 'hooked text records under its emitted classes: ' . implode(', ', $keys));
$assert(!in_array('descr js-hook', $keys, true), 'unstyled hook does not key a class-style row');
$assert(in_array('descr js-styled', $keys, true), 'a styled js- class stays in the key');

$markup = $result['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
preg_match_all('/<!-- wp:paragraph (\{.*?\}) -->/', $markup, $matches);
$assert(3 === count($matches[1]), 'three paragraphs: ' . $markup);
foreach ($matches[1] as $json) {
    $attributes = json_decode($json, true);
    $assert('contrast' === ($attributes['textColor'] ?? null), 'paragraph binds its class colour: ' . $json);
    $assert(isset($attributes['fontFamily']), 'paragraph binds its class font: ' . $json);
}

echo "Behavior hook class-style binding tests passed.\n";
