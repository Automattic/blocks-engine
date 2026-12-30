<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A centred fixed-width frame whose only content is a cover-image ratio box
// that fills it (`width:100%; padding-bottom:100%`) is one box: the image's
// figure. The frame folds into the core/image (#4397): the figure takes the
// frame's classes and place, and the box's ratio padding and rounding are
// restated on it as `aspect-ratio` and `border-radius`. The box's own classes
// leave, so its `width:100%` no longer competes with the frame's width.
$compile = static function (string $frameRule, string $portraitRule = '.portrait{width:100%;max-width:100%;padding-bottom:100%;background-size:cover;background-position:center;border-radius:50%}'): array {
    $source = '<!doctype html><html><head><style>'
        . '.people{display:flex;flex-wrap:wrap;margin:0;padding:0;list-style:none}'
        . '.person{width:33%;text-align:center}'
        . $frameRule
        . '.center{margin-left:auto;margin-right:auto}'
        . $portraitRule
        . '@media (max-width:640px){.person{width:100%}}'
        . '</style></head><body><ul class="people">'
        . '<li class="person"><div class="frame center"><div class="portrait center" style="background-image:url(a.png)"></div></div><p>Name one</p></li>'
        . '<li class="person"><div class="frame center"><div class="portrait center" style="background-image:url(b.png)"></div></div><p>Name two</p></li>'
        . '</ul></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray();

    return array(
        (string) $result['serialized_blocks'],
        implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
    );
};
$fail = static function (string $message, string $markup): never {
    throw new RuntimeException($message . "\n" . $markup);
};

[$markup, $css] = $compile('.frame{width:200px;max-width:100%;margin-bottom:20px}@media (max-width:640px){.frame{width:160px}}');
if (str_contains($markup, 'wp-block-group frame')) {
    $fail('An unpadded frame around a filling ratio box must fold into the image figure.', $markup);
}
if (2 !== preg_match_all('/<li class="wp-block-group person[^"]*">(?:\s|<!--[^>]*-->)*<figure class="wp-block-image frame center [^"]*blocks-engine-background-image-figure-host blocks-engine-background-image-figure-host-cover\b/', $markup)) {
    $fail('Each figure must take the frame\'s classes and place.', $markup);
}
if (str_contains($markup, 'portrait')) {
    $fail('The ratio box\'s classes must leave the figure, so its width:100% does not override the frame width.', $markup);
}
if (!preg_match('/\.(be-inline-geometry-[a-f0-9]+)\{aspect-ratio:100 \/ 100;border-radius:50%\}/', $css, $restated)
    || 2 !== preg_match_all('/<figure class="wp-block-image frame center [^"]*\b' . $restated[1] . '\b/', $markup)) {
    $fail('The ratio padding and rounding must be restated on the figure.', $markup . "\n" . $css);
}
if (!str_contains($css, '.frame{width:200px;max-width:100%') || !str_contains($css, 'border-radius:inherit')) {
    $fail('The frame rule must still size the figure, whose image inherits its rounding.', $css);
}

// The frame folds only when it adds nothing but a horizontal size and place.
foreach (array(
    'padded frame' => array('.frame{width:200px;max-width:100%;margin-bottom:20px;padding:4px}', null),
    'frame with its own height' => array('.frame{width:200px;height:240px}', null),
    'painted frame' => array('.frame{width:200px;background-color:#eee}', null),
    'frame changed at a breakpoint' => array('.frame{width:200px}@media (max-width:640px){.frame{padding-top:8px}}', null),
    'box that does not fill the frame' => array('.frame{width:200px}', '.portrait{width:80%;padding-bottom:80%;background-size:cover}'),
    'box with a margin' => array('.frame{width:200px}', '.portrait{width:100%;padding-bottom:100%;margin-top:10px;background-size:cover}'),
    'box with ratios that differ by viewport' => array('.frame{width:200px}', '.portrait{width:100%;padding-bottom:100%;background-size:cover}@media (max-width:640px){.portrait{padding-bottom:50%}}'),
) as $case => [$frameRule, $portraitRule]) {
    [$kept] = null === $portraitRule ? $compile($frameRule) : $compile($frameRule, $portraitRule);
    if (!str_contains($kept, 'class="wp-block-group frame')) {
        $fail('The ' . $case . ' must keep its group.', $kept);
    }
}

echo "Background figure frame fold contract passed.\n";
