<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'outer size' => array('<p><span style="font-size:20px"><span style="color:#f79122"><strong>MISSÃO</strong></span></span></p>', '20px'),
    'inner size' => array('<p><span style="color:#f79122"><span style="font-size:20px"><strong>VISÃO</strong></span></span></p>', '20px'),
    'host size' => array('<p style="font-size:16px"><span style="font-size:20px">Text</span></p>', '20px'),
    'stylesheet heading' => array('<div class="cs-text-widget"><div class="text-editor"><h5 style="text-align:center"><span style="color:#333333"><strong>Serviços</strong></span></h5></div></div>', null),
    'unsized heading' => array('<h5><span style="color:#333333"><strong>Heading</strong></span></h5>', null),
    'mixed sizes' => array('<p><span style="font-size:20px">Large</span> normal</p>', null),
);

foreach (array('', 'p,h5,span{font-size:100%}') as $reset) {
    foreach ($cases as $name => [$html, $expected]) {
        $result = (new HtmlTransformer())->transform('<style>' . $reset . '.cs-text-widget .text-editor h5{font-size:24px}</style>' . $html)->toArray();
        $markup = (string) $result['serialized_blocks'];
        $document = new DOMDocument();
        @$document->loadHTML('<html><body>' . $markup . '</body></html>');
        $host = $document->getElementsByTagName(str_contains($html, '<h5') ? 'h5' : 'p')->item(0);
        $style = $host instanceof DOMElement ? $host->getAttribute('style') : '';
        if (null !== $expected && ! str_contains($style, 'font-size:' . $expected)) {
            throw new RuntimeException($name . ': missing size: ' . $markup);
        }
        // A host's own authored reset may remain, but no neutral inline span
        // may invent one when the host has no font-size declaration.
        if ('' === $reset && null === $expected && str_contains($style, 'font-size:')) {
            throw new RuntimeException($name . ': unexpected block size: ' . $markup);
        }
        if ('stylesheet heading' === $name && str_contains($style, 'font-size:100%')) {
            throw new RuntimeException($name . ': inline reset overrides stylesheet: ' . $markup);
        }
        if ('mixed sizes' === $name && ! str_contains($markup, 'font-size:20px')) {
            throw new RuntimeException('Mixed-size content lost its inline size');
        }
    }
}

// The host's own font still sets the source line box (the strut) and the
// text sits on its baseline. When moving the span's size onto the host would
// change that line box, the size stays on the inline content and the host
// keeps its own size and line height.
$lineBoxes = array(
    'unitless strut' => array('<style>.t h2{font-size:60px;line-height:1}</style><div class="t"><h2><span style="color:#0bc"><span style="font-size:28px">Awards</span></span></h2></div>', 'h2', true),
    'em on host' => array('<style>p{font-size:15px;line-height:1.6em}</style><p><span style="font-size:18px">Text</span></p>', 'p', true),
    'larger span' => array('<style>p{font-size:15px;line-height:1.5}</style><p><span style="font-size:18px">Text</span></p>', 'p', false),
    'absolute host' => array('<style>p{font-size:15px;line-height:24px}</style><p><span style="font-size:18px">Text</span></p>', 'p', false),
    'normal line height' => array('<style>h3{font-size:18px}</style><h3><span style="font-size:14px">Text</span></h3>', 'h3', true),
    'unsized heading' => array('<h3><span style="font-size:14px">Text</span></h3>', 'h3', true),
    'larger span, normal line height' => array('<style>p{font-size:15px}</style><p><span style="font-size:18px">Text</span></p>', 'p', false),
    'span line height' => array('<style>h2{font-size:60px;line-height:1}</style><h2><span style="font-size:28px;line-height:1.2">Awards</span></h2>', 'h2', false),
);
foreach ($lineBoxes as $name => [$html, $tag, $keptInline]) {
    $markup = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    $document = new DOMDocument();
    @$document->loadHTML('<html><body>' . $markup . '</body></html>');
    $host = $document->getElementsByTagName($tag)->item(0);
    $style = $host instanceof DOMElement ? $host->getAttribute('style') : '';
    $inline = $host instanceof DOMElement && 1 === preg_match('/<\w+[^>]*style="[^"]*font-size:\d+px/', $document->saveHTML($host) ?: '') && ! str_contains($style, 'font-size');
    if ($keptInline !== $inline || ($keptInline && str_contains($style, 'line-height'))) {
        throw new RuntimeException($name . ': unexpected font size placement: ' . $markup);
    }
    if ('unitless strut' === $name && ! str_contains($style, 'color:#0bc')) {
        throw new RuntimeException($name . ': outer span color not hoisted: ' . $markup);
    }
}

// A heading sets its own default size, so it does not inherit the body's.
// A span size equal to the body's size is still the text's size.
$markup = (string) (new HtmlTransformer())->transform('<html><head><style>body{font-size:14px}</style></head><body><h3><span style="font-size:14px">Heading</span></h3></body></html>')->toArray()['serialized_blocks'];
if (! str_contains($markup, 'font-size:14px')) {
    throw new RuntimeException('default heading size: span size dropped: ' . $markup);
}

// The host's own font and colour only reach the text through the span, so the
// span's values are the ones to keep when both move onto one block.
foreach (array(
    'font-family' => array('Georgia,serif', 'Arial,sans-serif'),
    'font-weight' => array('700', '400'),
    'font-style' => array('italic', 'normal'),
    'letter-spacing' => array('2px', '1px'),
    'text-transform' => array('uppercase', 'none'),
    'color' => array('#c00', '#00c'),
) as $property => [$host, $span]) {
    $markup = (string) (new HtmlTransformer())->transform("<p style=\"{$property}:{$host}\"><span style=\"{$property}:{$span}\">Step nine</span></p>")->toArray()['serialized_blocks'];
    if (! str_contains($markup, "{$property}:{$span}") || str_contains($markup, "{$property}:{$host}")) {
        throw new RuntimeException("host {$property} replaced the span's own: " . $markup);
    }
}

// A span's background covers its text. On the host it would cover the whole
// line, so the painted box stays inline while the text style still moves.
$paints = array(
    'paragraph' => '<p><span style="background-color:#fff">Leek soup</span></p>',
    'heading' => '<h3><span style="background-color:#fff"><span style="font-weight:normal">Leek</span> soup</span></h3>',
    'list item' => '<ul><li><span style="background:#fff;font-size:20px">Leek soup</span></li></ul>',
    'text division' => '<div style="line-height:22px"><span style="background-color:#fff">Leek soup</span></div>',
    'blank line' => '<p><span style="background-color:#fff"><br></span></p>',
);
foreach ($paints as $name => $html) {
    $markup = (string) (new HtmlTransformer())->transform('<main>' . $html . '<p>Serve hot.</p></main>')->toArray()['serialized_blocks'];
    if (str_contains($markup, 'has-background') || 1 !== preg_match('/<mark\b[^>]*style="[^"]*background(?:-color)?:#fff/', $markup)) {
        throw new RuntimeException($name . ': a text background must stay on the text: ' . $markup);
    }
}
$markup = (string) (new HtmlTransformer())->transform('<main><p><span style="background-color:#fff;color:#123456">Leek soup</span></p></main>')->toArray()['serialized_blocks'];
if (! str_contains($markup, '"color":{"text":"#123456"}')) {
    throw new RuntimeException('The colour of a painted span must stay a block control: ' . $markup);
}

echo "Hoisted font sizes passed.\n";
