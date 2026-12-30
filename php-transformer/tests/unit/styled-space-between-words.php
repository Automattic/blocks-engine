<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A space takes its width from its own font. When the span around it sets a
// font size or family, that font must survive, or the words around it move.
$fail = static function (string $message): void {
    fwrite(STDERR, "FAIL: $message\n");
    exit(1);
};
$convert = static fn (string $html): string => (string) (new HtmlTransformer())->transform(
    '<style>.wide{font-size:16px;font-family:Georgia}</style>' . $html
)->toArray()['serialized_blocks'];

$inline = $convert('<p style="font-size:10px"><span style="font-size:16px">Phone:</span><span style="font-size:16px;font-family:Georgia"> </span><a href="tel:5550100"><span style="font-size:16px">555 0100</span></a></p>');
if (1 !== preg_match('/<mark[^>]*font-size:16px;font-family:Georgia[^>]*> <\/mark>/', $inline)) {
    $fail('a space keeps the font its own span declares: ' . $inline);
}

$nested = $convert('<p style="font-size:10px"><b>Phone:</b><span style="letter-spacing:normal"><span style="font-size:16px"> </span></span><b>555 0100</b></p>');
if (1 !== preg_match('/<mark[^>]*font-size:16px[^>]*> <\/mark>/', $nested)) {
    $fail('a space keeps its font inside another span: ' . $nested);
}

$class = $convert('<p style="font-size:10px"><b>Phone:</b><span class="wide"> </span><b>555 0100</b></p>');
if (1 !== preg_match('/<mark[^>]*class="[^"]*wide[^"]*"[^>]*> <\/mark>/', $class)) {
    $fail('a space keeps the class that sets its font: ' . $class);
}

// A space with no font of its own, or at the edge of the line, needs no mark.
foreach (array(
    '<p><b>One</b><span> </span><b>two</b></p>',
    '<p><b>One</b><span style="color:red"> </span><b>two</b></p>',
    '<p><b>One two</b><span style="font-size:16px"> </span></p>',
    '<p><span style="font-size:16px"> </span><b>One two</b></p>',
) as $plain) {
    $markup = $convert($plain);
    if (str_contains($markup, '<mark') || str_contains($markup, '<span')) {
        $fail('an unstyled or edge space stays plain text: ' . $markup);
    }
}

echo "ok - a space keeps its own font between words\n";
