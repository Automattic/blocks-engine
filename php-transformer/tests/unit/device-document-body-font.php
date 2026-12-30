<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * The font a captured device document repeats from `<body>` follows Global Styles.
 *
 * A capture that keeps one document per device puts each in a group that
 * stands for its body, and copies the body rule onto that group. The copy
 * stated the font again above all of the document's text, so a new site font
 * in Global Styles stopped there.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$gate = ':where([data-blocks-engine-capture-device-document="desktop"])';
/** Published author rules for the device document itself, not for text inside it. */
$standIn = static function (string $css, ?string $contactCss = null) use ($gate): string {
    $page = static fn (string $title, string $css): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title>'
        . '<style data-blocks-engine-capture-device-style="desktop tablet mobile" data-blocks-engine-capture-source-media="all" media="not all">' . $css
        // The caption's font is around text in the site font, so the site font has a competitor.
        . $gate . ' .caption{font-family:Karla,sans-serif}' . $gate . ' .plain{font-family:Lora,serif}</style>'
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><main><h1>' . $title . '</h1>'
        . '<p>Bread is baked every morning and sold until noon.</p><div class="caption"><p>Rye</p><p class="plain">Wheat</p></div></main></div></body></html>';
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => $page('Bakery', $css), 'about/index.html' => $page('About', $css), 'contact/index.html' => $page('Contact', $contactCss ?? $css)),
    ))->toWordPressSitePlanView();
    $rules = array();
    array_walk_recursive($plan, static function (mixed $value, int|string $key) use (&$rules): void {
        if ('content' !== $key || !is_string($value) || str_contains($value, '<?php')) return;
        preg_match_all('/(?<=^|})[^{}]*\[data-be-d="desktop"\][^{}]*\{[^}]*\}/', $value, $found);
        $found[0] = array_filter($found[0], static fn (string $rule): bool => 1 !== preg_match('/\.(?:caption|plain)\b/', $rule));
        array_push($rules, ...$found[0]);
    });

    return implode("\n", $rules);
};

$css = $standIn('body{font-family:Lora,serif;font-size:18px}' . $gate . '{font-family:Lora,serif;font-size:18px}');
$assert(str_contains($css, 'font-size') && !str_contains($css, 'font-family'), 'The group inherits the body font it repeats, and keeps the rest of its rule. Got: ' . $css);

$css = $standIn('body{font:400 18px/1.5 Lora,serif}' . $gate . '{font:400 18px/1.5 Lora,serif}');
$assert(str_contains($css, 'font-size') && !str_contains($css, 'font-family') && !str_contains($css, 'Lora'), 'A font shorthand yields its family too. Got: ' . $css);

// A capture also copies the body's size and scroll rules onto the group.
$css = $standIn('body{font-family:Lora,serif;height:100%}' . $gate . '{font-family:Lora,serif;height:100%}');
$assert(str_contains($css, ':where([data-be-d="desktop"]){height:100%}'), 'A rule with a box size stays on the group and yields the font too. Got: ' . $css);

// The theme states the stack most text uses. It can name other fallbacks than the body rule.
$css = $standIn('body{font-family:Lora,serif;font-size:18px}' . $gate . '{font-family:Lora,serif;font-size:18px}' . $gate . ' p{font-family:Lora,Georgia,serif}' . $gate . ' .plain.plain{font-family:Lora,Georgia,serif}');
$css = (string) preg_replace('/^.*source-p-.*$/m', '', $css);
$assert(str_contains($css, 'font-size') && !str_contains($css, 'font-family'), 'A body font with other fallbacks yields too. Got: ' . $css);

// Negative: one page whose document has a font of its own keeps it. Karla is the theme's second font.
$css = $standIn('body{font-family:Lora,serif}' . $gate . '{font-family:Lora,serif}', 'body{font-family:Lora,serif}' . $gate . '{font-family:Karla,sans-serif}');
$assert(str_contains($css, 'font-family--heading'), 'A document font that differs from the site font stays. Got: ' . $css);

// Negative: without the last rule the group would show the one before it.
$css = $standIn('body{font-family:Lora,serif}' . $gate . '{font-family:Karla,sans-serif}' . $gate . '{font-family:Lora,serif}');
$assert(2 === substr_count($css, 'font-family'), 'The body font stays where it covers another font on the same group. Got: ' . $css);

echo "device-document-body-font: ok\n";
