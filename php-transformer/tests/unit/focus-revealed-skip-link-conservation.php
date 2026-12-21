<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceContentConservationReporter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Issue #6600: the focus-revealed skip link is intentionally omitted because
// Core renders its own, so content conservation must not report it as dropped.

$html = '<!DOCTYPE html><html lang="en"><head><title>Skip</title>'
    . '<style>.visually-hidden-focusable:not(:focus):not(:focus-within){position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}</style>'
    . '</head><body><a class="visually-hidden-focusable" href="#main">Skip to content</a>'
    . '<main id="main"><h1>Welcome</h1><p>Page copy.</p></main></body></html>';

$result = ( new HtmlTransformer() )->transform($html)->toArray();
$dropped = array_values(array_filter(
    $result['diagnostics'] ?? array(),
    static fn (array $diagnostic): bool => SourceContentConservationReporter::CODE === ( $diagnostic['code'] ?? null )
        && in_array('Skip to content', (array) ( $diagnostic['lost_text'] ?? array() ), true)
));

if ( array() !== $dropped ) {
    throw new RuntimeException('The omitted focus-revealed skip link is reported as html_content_dropped: ' . json_encode($dropped, JSON_UNESCAPED_SLASHES));
}
if ( str_contains((string) $result['serialized_blocks'], 'Skip to content') ) {
    throw new RuntimeException('The focus-revealed skip link is still omitted from the blocks');
}

// Issue #8057: a skip link translated out of its own box at rest, and back on
// :focus, is the same shortcut; a half-height nudge leaves it painted.
$page = (string) file_get_contents(dirname(__DIR__) . '/fixtures/transform-hidden-skip-link.html');
$markup = (string) ( new HtmlTransformer() )->transform($page)->toArray()['serialized_blocks'];
if ( str_contains($markup, 'Skip to content') || 1 !== preg_match('/<main\\b[^>]*\\bid="main"/', $markup) ) {
    throw new RuntimeException('The transform-hidden skip link is not omitted, or main lost its anchor: ' . $markup);
}
if ( ! str_contains((string) ( new HtmlTransformer() )->transform(str_replace('translateY(-150%)', 'translateY(-50%)', $page))->toArray()['serialized_blocks'], 'Skip to content') ) {
    throw new RuntimeException('A skip link only nudged by a transform is painted at rest and must stay.');
}

// A skip link whose fragment names no element (a page with no main) is the
// same shortcut: it only reaches the page's top. A fragment link to a real
// section that is not main is in-page navigation and stays.
$page = (string) file_get_contents(dirname(__DIR__) . '/fixtures/dangling-target-skip-link.html');
$markup = (string) ( new HtmlTransformer() )->transform($page)->toArray()['serialized_blocks'];
if ( str_contains($markup, 'Skip to main content') || ! str_contains($markup, 'Body text.') ) {
    throw new RuntimeException('A focus-revealed skip link to a missing target is not omitted: ' . $markup);
}
if ( ! str_contains((string) ( new HtmlTransformer() )->transform(str_replace('<div class="footer">', '<div class="footer" id="main-content">', $page))->toArray()['serialized_blocks'], 'Skip to main content') ) {
    throw new RuntimeException('A focus-revealed link to a real section other than main must stay.');
}

echo "focus-revealed skip link conservation: ok\n";
