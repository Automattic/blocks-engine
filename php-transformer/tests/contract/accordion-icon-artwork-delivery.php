<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if (! $condition) throw new RuntimeException($message . ' ' . $detail);
};

// The theme renders an accordion icon's SVG into every page a visitor opens.
// Only the editor needs the background artwork that stands in for it. Rows
// whose icons differ in artwork alone share the rest of their rules.
$row = static fn (string $name, string $path): string => '<div class="row"><button type="button" aria-expanded="false" aria-controls="' . $name . '">Question ' . $name
    . '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#345678" stroke-width="2"><path d="' . $path . '"/></svg></button><div role="region" id="' . $name . '" hidden><p>Answer</p></div></div>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><head><title>Page</title><link rel="stylesheet" href="site.css"></head><body><main><h1>Help</h1><section>'
            . $row('one', 'M5 12h14') . $row('two', 'M5 12h14M12 5v14') . '</section></main></body></html>',
        'site.css' => 'h1{color:#123456}.row{border-bottom:1px solid #ccc}.row button{display:flex;padding:0}',
    ),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$frontend = $editor = '';
foreach ($plan['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null)) continue;
    if ('editor' === ($asset['stylesheet_target'] ?? 'both')) $editor .= $asset['content'];
    else $frontend .= $asset['content'];
}
$assert(str_contains(json_encode($plan['writes']) ?: '', 'render_block_core\/accordion-heading'), 'The theme renders the icons.');
$assert(! str_contains($frontend, 'data:image/svg+xml'), 'Visitors do not download the artwork.', $frontend);
$assert(2 === substr_count($editor, 'data:image/svg+xml') && str_contains($editor, '.editor-styles-wrapper .wp-block-accordion-heading.'), 'The editor canvas paints both icons.', $editor);
$assert(1 === substr_count($frontend, '__toggle-icon>svg{display:block'), 'Rows that share a presentation state it once.', $frontend);

echo "accordion-icon-artwork-delivery: ok\n";
