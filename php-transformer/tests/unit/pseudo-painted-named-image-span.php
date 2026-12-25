<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// An empty role=img element drawn only by its ::before/::after is a named
// graphic: its role, name, class and inline custom properties must survive.
$css = '.meter{display:inline-block;width:90px;height:18px;position:relative}'
    . '.glyph::before{content:"\\2605\\2605"}'
    . 'span.trail::after{content:"\\2605\\2605";width:calc(var(--level) * 20%)}'
    . '.bar::before{content:"";position:absolute;inset:0;background:#fb0;width:calc(var(--level) * 20%)}'
    . '.blank::before{content:""}'
    . '.off::before{content:none}'
    . '.filled{background:#fb0}';
$transform = static fn (string $body, string $extraCss = ''): string => (new HtmlTransformer())
    ->transform('<style>' . $css . $extraCss . '</style><main>' . $body . '</main>')->toArray()['serialized_blocks'];
$card = '<div class="card"><p>Before</p>%s<p>After</p></div>';
$named = ' role="img" aria-label="Level: 4 of 5" style="--level:4"';
$failures = array();
$check = static function (string $case, bool $ok, string $markup) use (&$failures): void {
    if (!$ok) $failures[] = "$case\n$markup";
};

$keepsNamedGraphic = static function (string $markup, string $class): bool {
    $document = new DOMDocument();
    @$document->loadHTML('<html><body>' . $markup . '</body></html>');
    $graphics = (new DOMXPath($document))->query('//span[@role="img"]');
    $graphic = $graphics->item(0);
    return 1 === $graphics->length && $graphic instanceof DOMElement
        && in_array($class, explode(' ', $graphic->getAttribute('class')), true)
        && 'Level: 4 of 5' === $graphic->getAttribute('aria-label')
        && str_contains($graphic->getAttribute('style'), '--level:4')
        && !str_contains($markup, 'wp:html');
};
foreach (array('glyph', 'trail', 'bar') as $class) {
    foreach (array('sized' => "meter $class", 'unsized' => $class) as $size => $classes) {
        $span = '<span class="' . $classes . '"' . $named . '></span>';
        foreach (array('block flow' => '', 'flex row' => '.card{display:flex}') as $layout => $layoutCss) {
            $markup = $transform(sprintf($card, $span), $layoutCss);
            $check("$size $class in $layout is lost", $keepsNamedGraphic($markup, $class), $markup);
        }
    }
}

// Nothing draws these, so a name alone does not keep them.
foreach (array('plain', 'meter', 'blank', 'glyph off') as $classes) {
    $markup = $transform(sprintf($card, '<span class="' . $classes . '"' . $named . '></span>'));
    $check("unpainted .$classes is kept", $markup === $transform(sprintf($card, '')), $markup);
}

// Without both the role and a name, the empty visual group stays the carrier.
foreach (array(
    'unnamed glyph' => '<span class="glyph"></span>',
    'role without a name' => '<span class="glyph" role="img" aria-label=" "></span>',
    'name without the role' => '<span class="glyph" aria-label="Level"></span>',
) as $case => $span) {
    $markup = $transform(sprintf($card, $span));
    $check("$case left its group", str_contains($markup, 'blocks-engine-empty-visual-group') && !str_contains($markup, '<span'), $markup);
}

// A box the element paints itself, with no pseudo-element, stays a spacer.
$markup = $transform(sprintf($card, '<span class="meter filled"' . $named . '></span>'));
$check('own paint left its spacer', str_contains($markup, '<!-- wp:spacer ') && !str_contains($markup, '<span'), $markup);

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Pseudo-painted named image span contracts passed.\n";
