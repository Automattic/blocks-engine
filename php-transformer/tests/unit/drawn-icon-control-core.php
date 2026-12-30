<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/fixtures/published-control-boxes.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A labelled icon-only control has no RichText label, whatever draws its icon:
// an empty list painted by styles, an SVG in an unpainted span, or that SVG in
// a control that opens a captured panel. Each is a tree of selectable core
// boxes and images that publishes as the source button, not an opaque
// authored-button companion.
$failures = array();
$css = '<style>.more{display:flex;width:24px;height:24px;padding:0;border:0}.dots{display:flex;list-style:none;margin:0;padding:0}'
    . '.dots li::before{content:"";display:block;width:6px;height:6px;background:#345}</style>';
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="19" viewBox="0 0 19 19" aria-hidden="true" class="glyph"><path d="M2 5h3v3H2z"></path></svg>';
$panel = '<div id="tray" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener" data-blocks-engine-presentation="dropdown"><p>Share this recipe</p></div>';
$cases = array(
    'list painted by styles' => array('type="submit"', '<ul class="dots"><li class="one"></li><li class="two"></li><li class="three"></li></ul>', '', 'ul/li,li,li', 0),
    'SVG in a span' => array('type="button" aria-expanded="false"', '<span class="host">' . $svg . '</span>', '', 'span', 1),
    'SVG in a span, opening a captured panel' => array('type="button" id="opener" aria-controls="tray" aria-haspopup="menu"', '<span class="host">' . $svg . '</span>', $panel, 'span', 1),
);
foreach ($cases as $label => list($attributes, $artwork, $after, $shape, $images)) {
    $html = $css . '<main><h1>Bread</h1><button class="more" aria-label="More actions" ' . $attributes . '>' . $artwork . '</button>' . $after . '</main>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $markup = (string) $result['serialized_blocks'];
    $check = static function (bool $ok, string $message) use (&$failures, $label, $markup): void {
        if (!$ok) $failures[] = $label . ': ' . $message . "\n" . $markup;
    };
    $check(!str_contains($markup, '/authored-button') && !str_contains($markup, '<!-- wp:html'), 'the control uses only core blocks');
    $check('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'the blocks are valid');
    $check($images === substr_count($markup, '<!-- wp:image '), 'each SVG is a core image');

    $document = new DOMDocument();
    @$document->loadHTML('<html><body>' . published_control_boxes($markup) . '</body></html>');
    $button = $document->getElementsByTagName('button')->item(0);
    $check($button instanceof DOMElement && 1 === $document->getElementsByTagName('button')->length, 'it publishes as one native button');
    if (!$button instanceof DOMElement) continue;
    preg_match_all('/([\w-]+)="([^"]*)"/', 'class="more" aria-label="More actions" ' . $attributes, $pairs, PREG_SET_ORDER);
    foreach ($pairs as list(, $name, $value)) $check($value === $button->getAttribute($name), 'the button keeps its ' . $name);
    $host = $button->firstElementChild;
    $children = array();
    foreach ($host?->childNodes ?? array() as $child) if ($child instanceof DOMElement && 'figure' !== $child->tagName) $children[] = $child->tagName;
    $check($shape === ($host?->tagName ?? '') . (array() === $children ? '' : '/' . implode(',', $children)), 'the artwork keeps its source elements');
}

// The editor draws that button as a div, so its icon would inherit the page's
// text colour and font where the published button takes the browser's. What the
// author states on the button wins, and is not restated.
$defaults = array('blocks-engine-user-agent-button-color' => 'color:buttontext', 'blocks-engine-user-agent-button-font' => 'font-family:Arial');
$texts = array('' => array(true, true), 'color:inherit' => array(false, true), 'font:inherit' => array(true, false), 'color:#123;font-family:serif' => array(false, false));
foreach ($texts as $declared => $expected) {
    $html = $css . '<style>main{color:#04f;font-family:Georgia,serif}.more{' . $declared . '}</style><main><button type="button" class="more" aria-label="More actions"><span>' . $svg . '</span></button></main>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $sheet = implode("\n", array_column($result['assets'] ?? array(), 'content'));
    preg_match('/<div class="([^"]*\bmore\b[^"]*)"/', (string) $result['serialized_blocks'], $box);
    foreach (array_keys($defaults) as $index => $class) {
        $marked = in_array($class, explode(' ', $box[1] ?? ''), true);
        $ruled = str_contains($sheet, ':where(div.' . $class . '){' . $defaults[$class] . '}');
        if ($expected[$index] !== $marked || $expected[$index] !== $ruled) $failures[] = 'editor box of a button declaring "' . $declared . '": ' . $defaults[$class] . ' must ' . ($expected[$index] ? '' : 'not ') . "be restated\n" . $result['serialized_blocks'];
    }
}

foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
if (array() !== $failures) exit(1);
echo "Drawn icon control core: passed\n";
