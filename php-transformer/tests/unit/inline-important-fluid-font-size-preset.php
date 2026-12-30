<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline fluid font size with `!important` names the same size as the
// value without the flag. It must become a font-size preset like any other
// fluid size, and bind to one that already exists, while keeping `!important`
// so the author's `!important` size rule still loses to it.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><style>'
    . 'body{font-family:Arial,sans-serif;font-size:16px}'
    . 'h2,p{font-size:20px !important}'
    . '</style></head><body><main>'
    . '<h2 style="font-size: clamp(31px, 4vw, 42px) !important">Post A</h2>'
    . '<p style="font-size: clamp(16px, 1.2vw, 17px) !important">Café text one.</p>'
    . '<p style="font-size: clamp(16px, 1.2vw, 17px) !important">Café text two.</p>'
    . '<h3 style="font-size: clamp(31px, 4vw, 42px)">Post B</h3>'
    . '</main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
$theme = null;
foreach ($plan['writes'] as $write) {
    if (str_ends_with($write['target_path'], 'theme.json')) $theme = json_decode((string) ($write['payload']['data'] ?? ''), true);
}
$assert(is_array($theme), 'The plan writes theme.json');
$sizes = array_column($theme['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug');

foreach (array(array('h2', 'Post A', 'clamp(31px, 4vw, 42px)'), array('p', 'Café text one.', 'clamp(16px, 1.2vw, 17px)'), array('p', 'Café text two.', 'clamp(16px, 1.2vw, 17px)')) as [$tag, $text, $size]) {
    $assert(1 === preg_match('#<' . $tag . '\b([^>]*)>' . preg_quote($text, '#') . '</' . $tag . '>#', $markup, $element), "\"$text\" is emitted: $markup");
    $assert(!preg_match('/has-[a-z0-9-]+-font-size/', $element[1]), "\"$text\" carries no preset size class: {$element[1]}");
    $assert(1 === preg_match('/font-size:\s*var\(--wp--preset--font-size--([a-z0-9-]+)\) !important/', $element[1], $slug), "\"$text\" binds its inline size to a preset and keeps !important: {$element[1]}");
    $assert(($sizes[$slug[1]] ?? null) === $size, "\"$text\" names the preset for $size: " . json_encode($sizes));
}
$assert(!array_filter($sizes, static fn(string $size): bool => str_contains($size, 'important')), 'No preset size carries !important: ' . json_encode($sizes));
echo "Inline important fluid font size preset passed\n";
