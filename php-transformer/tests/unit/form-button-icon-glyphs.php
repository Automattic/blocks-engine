<?php
declare(strict_types=1);

/** Empty icon-font elements beside a button caption are reported with their side. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<form method="post" action="/contact">'
    . '<input name="email" type="email">'
    . '<button name="after" type="button" class="action"><span>Send note</span> <i class="icon icon-plane"></i></button>'
    . '<button name="before" type="button"><i class="icon icon-star"></i>Save</button>'
    . '<button name="plain" type="button"><span>Plain</span><span class="badge">2</span></button>'
    . '<button name="hidden" type="button">Wait<i class="icon icon-spin" hidden></i></button>'
    . '<button type="submit">Send</button></form>';
$result = ( new HtmlTransformer() )->transform($html)->toArray();
$fallbacks = array_values(array_filter($result['fallbacks'] ?? array(), static fn (array $finding): bool => 'html_form_fallback' === ($finding['diagnostic_code'] ?? null)));
$controls = array_column($fallbacks[0]['controls'] ?? array(), null, 'name');
$glyphs = static fn (string $name): array => array_map(static fn (array $glyph): string => $glyph['side'] . ':' . $glyph['tag'] . ':' . $glyph['classes'], $controls[$name]['icon_glyphs'] ?? array());

$failures = 0;
foreach ( array(
    'a glyph after the caption is reported after it' => array( 'after:i:icon icon-plane' ) === $glyphs('after'),
    'a glyph before the caption is reported before it' => array( 'before:i:icon icon-star' ) === $glyphs('before'),
    'an element with text is caption, not a glyph' => array() === $glyphs('plain'),
    'a hidden glyph is not reported' => array() === $glyphs('hidden'),
    'the caption text is unchanged' => 'Send note' === ($controls['after']['text'] ?? null),
) as $message => $passed ) {
    if ( ! $passed ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
}

fwrite(STDOUT, sprintf('form-button-icon-glyphs: %d failed%s', $failures, PHP_EOL));
exit($failures > 0 ? 1 : 0);
