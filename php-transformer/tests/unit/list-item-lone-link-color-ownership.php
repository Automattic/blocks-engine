<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A list item whose only content is a link painted by its own class owns that
// colour as its link control, like a paragraph made from a link, so changing
// it in the editor has an effect. An item with more text keeps the class,
// and a link painted by a container's rule (`.foot a`) is the container's.
$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) $failures[] = $message;
};
$css = 'body{font-family:sans-serif;color:#1f2937;background:#f3f4f6}a{color:inherit;text-decoration:inherit}'
    . '.muted{color:#4b5563}.hover-dark:hover{color:#1f2937}.bar{display:flex;justify-content:space-between}.row{display:flex;gap:16px;list-style:none;margin:0;padding:0}.foot a{color:#ffffff}';
$item = static fn(string $href, string $label): string => '<li><a href="' . $href . '" class="muted hover-dark">' . $label . '</a></li>';
$html = '<!doctype html><html><head><title>Home</title><link rel="stylesheet" href="/site.css"></head><body>'
    . '<nav><div class="bar"><a href="#" class="brand">Brand</a><ul class="row">' . $item('/', 'Home') . $item('#about', 'About') . $item('#more', 'More') . '</ul></div></nav>'
    . '<main><h1>Welcome</h1><p class="muted">Muted words.</p><ul><li>Read <a href="#about" class="muted">the story</a> first</li></ul><div class="foot"><ul><li><a href="#terms">Terms</a></li><li><a href="#help">Help</a></li></ul></div></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'site.css' => $css, 'index.html' => $html ) ))->toArray()['source_reports']['wordpress_site_plan'];
$home = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];
$theme = array();
foreach ( $plan['writes'] as $write ) {
    if ( 'theme.json' === $write['target_path'] ) $theme = json_decode((string) ($write['payload']['data'] ?? ''), true);
}
$palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
$item = static function (string $label) use ($home): array {
    preg_match('/<!-- wp:list-item (?:(\{(?:(?!-->).)*\}) )?-->\s*<li([^>]*)>(?:(?!<\/li>).)*' . $label . '/s', $home, $match);
    return array( json_decode(($match[1] ?? '') ?: '[]', true), $match[2] ?? '' );
};

foreach ( array( 'Home', 'About', 'More' ) as $label ) {
    [$attributes, $tag] = $item($label);
    $stated = str_replace('var:preset|color|', '', (string) ($attributes['style']['elements']['link']['color']['text'] ?? ''));
    $assert('#4b5563' === strtolower((string) ($palette[$stated] ?? $stated)), "The $label item states its link's class colour: " . json_encode($attributes));
    $assert(str_contains($tag, 'has-link-color'), "and marks it on the item: $tag");
}
[$attributes] = $item('the story');
$assert(! isset($attributes['style']['elements']['link']), 'An item with text beside its link states no link colour: ' . json_encode($attributes));

[$attributes] = $item('Terms');
$assert(! isset($attributes['style']['elements']['link']), 'An item whose link a container rule paints states no link colour: ' . json_encode($attributes));

if ( array() !== $failures ) throw new RuntimeException("\n- " . implode("\n- ", $failures));
echo "List item lone link colour ownership passed\n";
