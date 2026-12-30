<?php
/**
 * A footer authored as two responsive copies (one shown on wide screens, one
 * on narrow screens) at the end of every page is site chrome. Each copy is a
 * div named `page-footer`, not a <footer> element, and has no navigation. The
 * first copy is followed only by its sibling copy, so it still ends the page.
 */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$css = '.hide-sm{display:none}@media (min-width:640px){.hide-sm{display:block}.only-sm{display:none}}.page-footer{padding:16px;background:#eee}';
$footer = '<div class="page-footer"><p>&copy; 2026 Example Co.</p><ul class="social"><li><a href="https://example.com/a"><i class="icon-a"></i>A</a></li><li><a href="https://example.com/b"><i class="icon-b"></i>B</a></li></ul></div>';
$plan = static function (string $tail) use ($css): array {
    $files = array();
    foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact') as $path => $title) {
        $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body><div id="app"><div class="page">'
            . '<div class="content"><h1>' . $title . '</h1><p>Body of ' . $title . '.</p></div>'
            . $tail . '</div></div></body></html>';
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

// Both copies end every page: they share one footer part.
$copies = $plan('<div><div class="hide-sm">' . $footer . '</div><div class="only-sm">' . $footer . '</div></div>');
$parts = array_values(array_filter($copies['template_parts'], static fn(array $part): bool => 'footer' === $part['area']));
$partMarkup = implode('', array_column($parts, 'canonical_block_markup'));
$retained = array_column(array_filter($copies['pages'], static fn(array $page): bool => str_contains($page['canonical_block_markup'], 'page-footer')), 'source_path');
$evidence = json_encode(array('footer_parts' => array_column($parts, 'slug'), 'footer_in_content' => $retained));
if (array() === $parts) $failures[] = 'responsive copies: no footer part was extracted: ' . $evidence;
if (array() !== $retained) $failures[] = 'responsive copies: footer copies stay in page content: ' . $evidence;
if (1 !== count($parts) || 1 !== substr_count($partMarkup, '<!-- wp:group {"className":"page-footer"')) $failures[] = 'responsive copies: the copies do not share one footer part: ' . $evidence;
foreach ($copies['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    if (!str_contains($markup, 'Body of ' . $page['title'])) $failures[] = 'responsive copies: page body lost on ' . $page['source_path'];
    // Each visibility wrapper keeps its place and now holds the shared part.
    foreach (array('hide-sm', 'only-sm') as $wrapper) {
        if (1 !== preg_match('/<!-- wp:group \{"className":"' . $wrapper . '"\} -->[^<]*<div[^>]*>\s*<!-- wp:template-part \{"slug":"' . preg_quote((string) ($parts[0]['slug'] ?? ''), '/') . '"/', $markup)) $failures[] = "responsive copies: {$wrapper} wrapper does not hold the footer part on " . $page['source_path'];
    }
}

// A named footer followed by page content does not end the page: it stays.
$followed = $plan('<div><div class="page-footer"><p>&copy; 2026 Example Co.</p></div><p>Closing note.</p></div>');
if (array() !== array_filter($followed['template_parts'], static fn(array $part): bool => 'footer' === $part['area'])) $failures[] = 'followed footer: a named footer followed by content became a footer part.';

// A wrapper around a later copy does not make unrelated blocks in that wrapper ignorable.
$interrupted = $plan('<div><div class="hide-sm">' . $footer . '</div><div class="only-sm">' . $footer . '<p>Closing note.</p></div></div>');
foreach ($interrupted['pages'] as $page) {
    $markup = $page['canonical_block_markup'];
    if (!str_contains($markup, 'Closing note.') || 2 !== preg_match_all('/<!-- wp:group \{"className":"page-footer[ "]/', $markup)) $failures[] = 'interrupted copies: the closing note and both non-final footers should stay on ' . $page['source_path'];
}

if (array() !== $failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
fwrite(STDOUT, "Named footer responsive copies contract passed.\n");
