<?php
declare(strict_types=1);

// A whitespace-only inline still separates the words around it. Dropping its
// wrapper must keep the space, or "advancing<span> </span>civic" reads
// "advancingcivic" (#2366).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<!doctype html><html><head><meta charset="utf-8"><title>T</title></head><body><main><h4>My work focuses on advancing<span class="color_18"> </span><span style="font-family:serif"><span style="font-weight:400;"><span class="color_18">civic participation</span></span></span><span style="font-family:serif"><span style="font-weight:400;"> </span></span>through research.</h4><p>One<span>&#10;</span>two<span></span>three</p></main></body></html>';
$markup = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
$text = static fn(string $tag): string => preg_match('#<' . $tag . '[^>]*>(.*?)</' . $tag . '>#s', $markup, $m) ? preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]))) : '';

foreach (array(
    'h4' => 'My work focuses on advancing civic participation through research.',
    'p'  => 'One twothree',
) as $tag => $expected) {
    if ($expected !== $text($tag)) {
        fwrite(STDERR, "FAIL: {$tag} text is \"{$expected}\", got \"{$text($tag)}\"\n{$markup}\n");
        exit(1);
    }
}
// Reduced centred shadow layer from #5199. Its trailing space is layout,
// not collapsible formatting whitespace, and needs a styled RichText carrier.
foreach (array(
    'author pre' => array('.pre{white-space:pre}', 'class="pre"', 'white-space:pre'),
    'inline pre-wrap' => array('', 'style="white-space:pre-wrap"', 'white-space:pre-wrap'),
    'inline break-spaces' => array('', 'style="white-space:break-spaces"', 'white-space:break-spaces'),
    'author preserve' => array('.pre{white-space-collapse:preserve}', 'class="pre"', 'white-space-collapse:preserve'),
    'author important' => array('.pre{white-space:pre!important}', 'class="pre" style="white-space:normal"', 'white-space:pre'),
) as $label => [$css, $attributes, $declaration]) {
    $html = '<style>' . $css . '</style><p style="text-align:center;white-space:nowrap;width:200px"><span style="color:transparent;text-shadow:#fcba1f 1.5px 1.5px 0">Cheesy</span><span ' . $attributes . '> </span></p>';
    $markup = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    if ('author pre' === $label && isset($argv[1])) {
        file_put_contents($argv[1], '<!doctype html><body style="font:32px monospace"><section id="source">' . $html . '</section><section id="compiled">' . $markup . '</section></body>');
    }
    if (!preg_match('#<mark\b[^>]*style="[^"]*' . preg_quote($declaration, '#') . '(?:;|"|\s)[^>]*> </mark>#', $markup)) {
        fwrite(STDERR, "FAIL: {$label}: preserved trailing space must retain its whitespace style in a RichText mark\n{$markup}\n");
        exit(1);
    }
}
foreach (array('normal', 'nowrap', 'pre-line') as $whiteSpace) {
    $markup = (string) (new HtmlTransformer())->transform('<p>Cheesy<span style="white-space:' . $whiteSpace . '"> </span></p>')->toArray()['serialized_blocks'];
    if (str_contains($markup, '<mark')) {
        fwrite(STDERR, "FAIL: collapsible {$whiteSpace} space unexpectedly retained its wrapper\n{$markup}\n");
        exit(1);
    }
}
// A painted run of spaces between words (a `pre-wrap` gap) must survive
// RichText, which collapses every run of two or more spaces to one in the
// editor. No-break spaces alternate into the run: the editor and the front end
// then paint the same gap and read the same text.
foreach (array(
    'author pre-wrap gap' => array('.gap{white-space:pre-wrap}', 'class="gap"', 2),
    'inline break-spaces gap' => array('', 'style="white-space:break-spaces"', 3),
    'inherited pre gap' => array('p{white-space:pre}', '', 2),
) as $label => [$css, $attributes, $width]) {
    $gap = str_repeat(' ', $width);
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main><p>Management of<span ' . $attributes . '>' . $gap . '</span><span>two platforms</span></p></main></body></html>')->toArray()['serialized_blocks'];
    $paragraph = preg_match('#<p\b[^>]*>(.*?)</p>#s', $markup, $m) ? html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    if (str_contains($paragraph, '  ') || !preg_match('/^Management of([ \x{00A0}]+)two platforms$/u', $paragraph, $run) || $width !== mb_strlen($run[1])) {
        fwrite(STDERR, "FAIL: {$label}: a painted {$width}-space gap must keep its width without a run RichText collapses, got " . json_encode($paragraph) . "\n{$markup}\n");
        exit(1);
    }
}
// RichText also drops a space that meets another space across an element
// boundary. When the cascade paints either one, both must survive; two
// collapsible ones paint as one space and stay plain. The gap must end with a
// plain space: a line that breaks there starts at the next word.
foreach (array(
    'two pre-wrap spans' => array('<span>Community</span><span class="gap"> </span><span class="gap"> </span><span>through aspens</span>', 2),
    'three pre-wrap spans' => array('Community<span class="gap"> </span><span class="gap"> </span><span class="gap"> </span>through aspens', 3),
    'painted after collapsible' => array('Community <span class="gap"> through aspens</span>', 2),
    'collapsible after painted' => array('<span class="gap">Community </span><span> through aspens</span>', 2),
    'collapsible run before painted' => array('Community<span> </span><span class="gap"> </span>through aspens', 2),
    'collapsible pair' => array('<span>Community </span><span> through aspens</span>', 0),
    'line break between' => array('<span class="gap">Community </span><br><span class="gap"> through aspens</span>', 0),
) as $label => [$content, $painted]) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.gap{white-space:pre-wrap}</style></head><body><main><p>' . $content . '</p></main></body></html>')->toArray()['serialized_blocks'];
    $paragraph = preg_match('#<p\b[^>]*>(.*?)</p>#s', $markup, $m) ? html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    $kept = preg_match('/^Community([ \x{00A0}]+)through aspens$/u', $paragraph, $run) ? $run[1] : '';
    $passes = 0 === $painted ? '' !== $kept && !str_contains($kept, "\u{00A0}") : $painted === mb_strlen($kept) && !str_contains($kept, '  ') && ('collapsible run before painted' === $label || str_ends_with($kept, ' '));
    if (!$passes) {
        fwrite(STDERR, "FAIL: {$label}: spaces that meet across elements must read the same in the editor, got " . json_encode($paragraph) . "\n{$markup}\n");
        exit(1);
    }
}
// Spaces that end a line hang unpainted. A no-break space there would shift a
// centred line, so they stay plain.
foreach (array('', '<br>next line') as $after) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.gap{white-space:pre-wrap}</style></head><body><main><p>Community<span class="gap"> </span><span class="gap"> </span>' . $after . '</p></main></body></html>')->toArray()['serialized_blocks'];
    if (str_contains($markup, "\u{00A0}") || str_contains($markup, '&nbsp;')) {
        fwrite(STDERR, "FAIL: spaces that end a line must not gain no-break spaces\n{$markup}\n");
        exit(1);
    }
}
// A longer run hangs there too, once its line is full. As no-break spaces it
// would wrap onto a line of its own. `pre` spaces never hang. A run at the end
// of the value is kept: it shifts a centred line that has room for it.
foreach (array(
    'end of paragraph' => array('<a href="/shows">Shows</a>     ', false),
    'before a break' => array('Shows     <br>next line', false),
    'inside a trailing span' => array('Shows<span>   </span>', false),
    'pre' => array('<span style="white-space:pre">Shows   </span>', true),
) as $label => [$content, $kept]) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><body><main><p style="white-space:pre-wrap">' . $content . '</p></main></body></html>')->toArray()['serialized_blocks'];
    if ($kept !== str_contains(html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8'), "\u{00A0}")) {
        fwrite(STDERR, "FAIL: {$label}: a run that ends its line " . ($kept ? 'must stay painted' : 'must not gain no-break spaces') . "\n{$markup}\n");
        exit(1);
    }
    if ('end of paragraph' === $label && !str_contains($markup, '</a>     </p>')) {
        fwrite(STDERR, "FAIL: {$label}: the painted spaces must be kept\n{$markup}\n");
        exit(1);
    }
}
$markup = (string) (new HtmlTransformer())->transform('<p>Two  spaces</p>')->toArray()['serialized_blocks'];
if (str_contains($markup, "\u{00A0}") || str_contains($markup, '&nbsp;')) {
    fwrite(STDERR, "FAIL: a collapsible run must not gain no-break spaces\n{$markup}\n");
    exit(1);
}
// A paragraph or heading holding one painted space is a blank line: RichText
// must not empty it, or the lines below move up. A collapsed space, and a
// block with other content, stay as they were.
foreach (array(
    'pre-wrap span' => array('<p><span class="keep"> </span></p>', true),
    'pre-wrap paragraph' => array('<p class="keep"> </p>', true),
    'pre heading' => array('<h2 style="white-space:pre"> </h2>', true),
    'collapsed paragraph' => array('<p> </p>', false),
    'collapsed span' => array('<p><span> </span></p>', false),
    'pre-line paragraph' => array('<p style="white-space:pre-line"> </p>', false),
    'empty paragraph' => array('<p class="keep"></p>', false),
    'one space beside a word' => array('<p class="keep">word </p>', false),
) as $label => [$block, $kept]) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.keep{white-space:pre-wrap}</style></head><body><main><p>Above</p>' . $block . '<p>Below</p></main></body></html>')->toArray()['serialized_blocks'];
    if ($kept !== str_contains(html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8'), "\u{00A0}")) {
        fwrite(STDERR, "FAIL: {$label}: " . ($kept ? 'a painted blank line must keep its line box' : 'must not gain a no-break space') . "\n{$markup}\n");
        exit(1);
    }
}
// `white-space` also sets the wrap mode. Restated inline it would override an
// author `text-wrap` rule and let the line wrap; only the space handling moves.
foreach (array(
    'text-wrap rule' => array('.gap{white-space:pre-wrap}.line .gap{text-wrap:nowrap}', '', 'white-space-collapse:preserve'),
    'text-wrap-mode rule' => array('.gap{white-space:break-spaces}.gap{text-wrap-mode:nowrap}', '', 'white-space-collapse:break-spaces'),
    'no wrap rule' => array('.gap{white-space:pre-wrap}', '', 'white-space:pre-wrap'),
    'inline white-space' => array('.line .gap{text-wrap:nowrap}', ' style="white-space:pre-wrap"', 'white-space:pre-wrap'),
) as $label => [$css, $style, $expected]) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main><p class="line"><span>One</span><span class="gap"' . $style . '>  </span><span>two</span></p></main></body></html>')->toArray()['serialized_blocks'];
    preg_match('#<mark\b[^>]*class="gap[^>]*style="([^"]*)"#', $markup, $m);
    preg_match_all('/white-space(?:-collapse)?:[a-z-]+/', $m[1] ?? '', $found);
    if (array($expected) !== $found[0]) {
        fwrite(STDERR, "FAIL: {$label}: the gap must carry only {$expected}\n{$markup}\n");
        exit(1);
    }
}
// A span around a block's whole content is unwrapped. The space painted at its
// edge takes part in centring, so dropping it moves the line by half a space.
$figure = '<figure><div><img src="/tower.png" alt="" width="200" height="100"></div><div><div><figcaption><span>Harbour view </span></figcaption></div></div></figure>';
foreach (array(
    'figcaption' => array($figure, 'Harbour view '),
    'paragraph' => array('<p><span> Harbour view  </span></p>', ' Harbour view  '),
    'spaces on both sides of the tag' => array('<p> <span>Harbour view</span> </p>', ' Harbour view '),
    'heading' => array('<h2><span>Harbour view </span></h2>', 'Harbour view '),
) as $label => [$block, $painted]) {
    foreach (array('break-spaces' => $painted, 'normal' => 'Harbour view') as $whiteSpace => $expected) {
        $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.post{white-space:' . $whiteSpace . ';text-align:center}</style></head><body><main><div class="post"><p>Above</p>' . str_replace('<span>', '<span style="color:#123456">', $block) . '</div></main></body></html>')->toArray()['serialized_blocks'];
        $text = preg_match('#<(p|h2)\b[^>]*>((?:(?!</\1>).)*Harbour view.*?)</\1>#s', $markup, $m) ? $m[2] : null;
        $text = null === $text ? null : str_replace("\u{00A0}", ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($expected !== $text) {
            fwrite(STDERR, "FAIL: {$label}: under {$whiteSpace} the text must be " . json_encode($expected) . ', got ' . json_encode($text) . "\n{$markup}\n");
            exit(1);
        }
    }
}
echo "rich-text-whitespace-inline: passed\n";
