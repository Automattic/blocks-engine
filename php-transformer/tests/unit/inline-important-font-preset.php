<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline `font-family: … !important` outranks every author rule, including
// `h1{font-family:… !important}` and heavier `.wrap p{… !important}` rules.
// Binding it to a font preset must keep that rank: an inline preset variable
// without the flag, or a preset class, lets the author rule repaint the text in
// the stylesheet's family instead.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $source) use ($assert): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))
        ->toArray()['source_reports']['wordpress_site_plan'];
    $theme = null;
    foreach ($plan['writes'] as $write) {
        if (str_ends_with($write['target_path'], 'theme.json')) $theme = json_decode((string) ($write['payload']['data'] ?? ''), true);
    }
    $assert(is_array($theme), 'The plan writes theme.json');
    return array(
        implode("\n", array_column($plan['pages'], 'canonical_block_markup')),
        array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug'),
    );
};
$assertKeepsRank = static function (string $markup, array $families, string $tag, string $text, string $family) use ($assert): void {
    $assert(1 === preg_match('#<' . $tag . '\b([^>]*)>' . preg_quote($text, '#') . '</' . $tag . '>#', $markup, $element), "\"$text\" is emitted: $markup");
    $attributes = $element[1];
    $assert(!preg_match('/has-[a-z0-9-]+-font-family/', $attributes), "\"$text\" carries no preset font class an author !important rule can outrank: $attributes");
    $assert(1 === preg_match('/font-family:\s*([^;"]+)/', $attributes, $declaration), "\"$text\" keeps an inline font-family: $attributes");
    $value = trim($declaration[1]);
    $assert(1 === preg_match('/!\s*important$/i', $value), "\"$text\" keeps the source's !important on its inline font-family: $value");
    $assert(1 === preg_match('/^var\(--wp--preset--font-family--([a-z0-9-]+)\)/', $value, $slug), "\"$text\" names its font preset: $value");
    $assert(str_contains($families[$slug[1]] ?? '', $family), "\"$text\" resolves to $family: " . json_encode($families));
};

// Important element rules: the binding keeps the value inline, where it must
// keep the flag.
[$markup, $families] = $compile('<!doctype html><html><head><style>'
    . ':root{--body:"Brand Sans",sans-serif;--display:"Brand Serif",serif}'
    . 'body{font-family:var(--body)}'
    . 'h1,h2,h3{font-family:var(--display) !important}'
    . 'p{font-family:var(--body) !important}'
    . '</style></head><body><main>'
    . '<h1 style="font-family: \'Alt Serif\', Georgia, serif !important">Post A</h1>'
    . '<p style="font-family: \'Alt Sans\', Arial, sans-serif !important">Café text.</p>'
    . '<p>Plain text.</p>'
    . '<h1>Post B</h1>'
    . '</main></body></html>');
$assertKeepsRank($markup, $families, 'h1', 'Post A', 'Alt Serif');
$assertKeepsRank($markup, $families, 'p', 'Café text.', 'Alt Sans');

// Plain text keeps the stylesheet family, with no inline override.
$assert(1 === preg_match('#<p\b([^>]*)>Plain text\.</p>#', $markup, $plain) && !str_contains($plain[1], 'font-family'), 'Plain text has no inline font-family: ' . $markup);

// A heavier rule that outranks a preset class: the important literal must not
// move into one.
[$markup, $families] = $compile('<!doctype html><html><head><style>'
    . 'body{font-family:"Brand Sans",sans-serif}'
    . '.wrap p{font-family:"Brand Serif",serif !important}'
    . '</style></head><body><main><div class="wrap">'
    . '<p style="font-family: \'Alt Sans\', Arial, sans-serif !important">Wrapped text.</p><p>Wrapped plain.</p>'
    . '</div></main></body></html>');
$assertKeepsRank($markup, $families, 'p', 'Wrapped text.', 'Alt Sans');
echo "Inline important font preset passed\n";
