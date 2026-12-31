<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * Text in one device's captured document states its colour on its block.
 *
 * The capture gates each device's sheet to that device's own document, so the
 * phone sheet never matches the desktop copy. Its silence there is not another
 * colour, and must not keep the copy's colour out of the block.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$gate = static fn (string ...$devices): string => ':where(' . implode(',', array_map(static fn (string $device): string => '[data-blocks-engine-capture-device-document="' . $device . '"]', $devices)) . ') ';
$compile = static function (string $head, string $body): string {
    return (string) ((new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Bakery</title>'
            . '<style>:root{--ink:0,71,255;--type:normal 14px/1.4 Georgia,serif}</style>' . $head
            . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
            . '</head><body>' . $body . '</body></html>'),
    ))->toArray()['serialized_blocks'] ?? '');
};
$colors = static function (string $head, string $body) use ($compile): array {
    $markup = $compile($head, $body);
    preg_match_all('/<!-- wp:paragraph (\{.*?\}) -->\s*<p[^>]*>(Bread[^<]*)</', $markup, $found);

    return array_map(static fn (string $attrs): ?string => json_decode($attrs, true)['style']['color']['text'] ?? null, array_combine($found[2], $found[1]));
};
$document = static fn (string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
    . '<main><h1>Fresh today</h1><p class="note">Bread on ' . $device . '</p><p>Open daily</p></main></div>';
$rule = '.note{color:rgb(var(--ink))}';

$found = $colors(
    $sheet('desktop tablet', $gate('desktop', 'tablet') . $rule) . $sheet('mobile', $gate('mobile') . $rule),
    $document('desktop') . $document('mobile') . $document('tablet')
);
$assert(
    array('Bread on desktop' => 'rgb(0,71,255)', 'Bread on mobile' => 'rgb(0,71,255)', 'Bread on tablet' => 'rgb(0,71,255)') === $found,
    'Each device document states the colour its own sheet gives it. Got: ' . json_encode($found)
);

// A device without a document of its own shows the desktop's, not the phone's.
$found = $colors(
    $sheet('desktop tablet', $gate('desktop', 'tablet') . $rule) . $sheet('mobile', $gate('mobile') . $rule),
    $document('desktop') . $document('mobile')
);
$assert(
    array('Bread on desktop' => 'rgb(0,71,255)', 'Bread on mobile' => 'rgb(0,71,255)') === $found,
    'The phone document states its colour when the tablet has no document. Got: ' . json_encode($found)
);

// One document can hold every device's markup, marked with the devices that
// show it. The other devices' sheets say nothing about it either.
$found = $colors(
    $sheet('desktop tablet', $gate('desktop') . $rule) . $sheet('mobile', $gate('desktop') . '.tiny-note{color:#aa0000}'),
    '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><main><h1>Fresh today</h1>'
        . '<section data-blocks-engine-capture-device-hide="mobile"><p class="note">Bread on wide screens</p><p>Open daily</p></section>'
        . '<section data-blocks-engine-capture-device-only="mobile"><p class="tiny-note">Bread on phones</p><p>Open daily</p></section></main></div>'
);
$assert(
    array('Bread on wide screens' => 'rgb(0,71,255)', 'Bread on phones' => '#aa0000') === $found,
    'Text only some devices show states the colour they give it. Got: ' . json_encode($found)
);

// A class whose whole font is one token gives its family to the block too.
$markup = $compile(
    $sheet('desktop tablet mobile', $gate('desktop') . '.note{font:var(--type)}'),
    str_replace('<p class="note">', '<p class="note" style="font-size:14px">', $document('desktop'))
);
$assert(
    1 === preg_match('/<!-- wp:paragraph (\{[^>]*?\}) -->\s*<p[^>]*>Bread on desktop</', $markup, $found) && str_contains($found[1], 'amily'),
    'A paragraph names the family its class recipe holds in a token. Got: ' . ($found[1] ?? $markup)
);

// Negative: one paragraph every device shows, in a colour only one of them
// changes, stays with the author's stylesheets.
$found = $colors(
    $sheet('desktop tablet', 'main ' . $rule) . $sheet('mobile', 'main .note{color:#aa0000}'),
    '<main><h1>Fresh today</h1><p class="note">Bread everywhere</p><p>Open daily</p></main>'
);
$assert(array('Bread everywhere' => null) === $found, 'A colour the devices disagree on is not frozen into the block. Got: ' . json_encode($found));

// A shared heading takes a different class and stylesheet on the phone.
// Its colour comes from an inherited alias, while its size remains responsive.
$heading = static function (string $phoneInk) use ($sheet, $gate): array {
    $head = $sheet('desktop', $gate('desktop') . '.wide-title{color:var(--title-ink);font-size:32px}' . $gate('desktop') . '.form-copy{--paint:#793852}')
        . $sheet('mobile', $gate('desktop') . '.small-title{color:var(--title-ink);font-size:20px}' . $gate('desktop') . '.form-copy{--paint:' . $phoneInk . '}');
    $classes = htmlspecialchars('{"desktop":"wide-title","mobile":"small-title"}', ENT_QUOTES);
    $body = '<div data-blocks-engine-capture-device-document="desktop" class="data-blocks-engine-capture-desktop-document"><main>'
        . '<div class="form-copy" style="--title-ink:var(--paint)"><form method="post"><h2 class="wide-title" data-blocks-engine-capture-device-class="' . $classes . '"><span class="title-run"><span>Our menu</span></span></h2><label>Email <input type="email" name="email"></label><button type="submit">Join</button></form></div></main></div>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><html lang="en"><head><title>Bakery</title>' . $head . '</head><body>' . $body . '</body></html>',
    )))->toArray();
    $form = current(array_filter($result['fallbacks'], static fn (array $finding): bool => 'html_form_fallback' === ($finding['diagnostic_code'] ?? null)));
    $walk = static function (array $blocks) use (&$walk): ?array {
        foreach ($blocks as $block) {
            if ('core/heading' === $block['blockName'] && str_contains($block['attrs']['content'] ?? '', 'Our menu')) return $block;
            $heading = $walk($block['innerBlocks'] ?? array());
            if (null !== $heading) return $heading;
        }
        return null;
    };
    $block = $walk($form['readable_blocks'] ?? array());
    if (null === $block) throw new RuntimeException('Expected a native heading in the readable form.');
    return $block;
};
$varied = $heading('#297542');
$assert(!isset($varied['attrs']['style']['color']['text']), 'A phone stylesheet that changes the inherited token must still own its colour.');
$shared = $heading('#793852');
$style = $shared['attrs']['style'] ?? array();
$assert('#793852' === ($style['color']['text'] ?? null) && !isset($style['typography']['fontSize']), 'The heading must own its invariant colour without freezing the size: ' . json_encode($style));
$assert(str_contains($shared['innerHTML'], 'color:#793852'), 'The readable form heading also renders the block-owned colour.');

// A shared title takes one more class on the phone, whose rule restates the
// whole font. The title names the family unless some device shows another one.
// The record leaves out the tablet, which keeps the served classes.
$title = static function (string $phoneRules, string $served = 'title') use ($compile, $sheet, $gate): array {
    $rules = $gate('desktop') . '.shop .title{font:18px/22px Karla,sans-serif;color:#112233}' . $phoneRules;
    $classes = htmlspecialchars('{"desktop":"' . $served . '","mobile":"title compact"}', ENT_QUOTES);
    $markup = $compile(
        $sheet('desktop tablet', $rules) . $sheet('mobile', $rules),
        '<div data-blocks-engine-capture-device-document="desktop" class="data-blocks-engine-capture-desktop-document"><main><h1>Fresh today</h1><p>Open daily</p>'
            . '<div class="shop"><h3 class="' . $served . '" data-blocks-engine-capture-device-class="' . $classes . '">Sourdough</h3><p>Baked daily</p></div></main></div>'
    );
    if (1 !== preg_match('/<!-- wp:heading (\{[^>]*?\}) -->\s*<h3[^>]*>Sourdough</', $markup, $found)) throw new RuntimeException('Expected a native title: ' . $markup);
    return json_decode($found[1], true);
};
$compact = $gate('desktop') . '.shop .title.compact';
foreach (array(
    'restates the family' => $compact . '{font:14px/20px Karla,sans-serif}',
    'names another family but loses to a later rule' => $compact . '{font:14px/20px Lora,serif}' . $compact . '{font:14px/20px Karla,sans-serif}',
) as $name => $rules) {
    $attributes = $title($rules);
    $assert('Karla,sans-serif' === ($attributes['style']['typography']['fontFamily'] ?? null), "The title owns its font when the phone rule {$name}: " . json_encode($attributes));
    $assert(!isset($attributes['fontSize']) && !isset($attributes['style']['typography']['fontSize']), 'The size the phone changes stays in the stylesheet: ' . json_encode($attributes));
}
foreach (array(
    'the phone' => array($compact . '{font:14px/20px Lora,serif}', 'title'),
    'the served classes, which the tablet keeps' => array($gate('desktop') . '.shop .title.wide{font:18px/22px Lora,serif}', 'title wide'),
    'a token on the phone' => array($compact . '{font:var(--compact,14px/20px Lora,serif)}', 'title'),
) as $name => $case) {
    $attributes = $title(...$case);
    $assert(!isset($attributes['fontFamily']) && !isset($attributes['style']['typography']['fontFamily']), "Another font from {$name} stays in the stylesheet: " . json_encode($attributes));
}

echo "device-document-text-style-ownership: ok\n";
