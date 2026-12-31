<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A paragraph's static font belongs to its native typography support, as an
// editable preset, whether a class recipe or a context rule sets it, and
// whether it is a longhand or a `font` shorthand kept whole for its fluid
// size or custom property. A quote owns its font for the paragraphs in it.
$css = '<style>
:root{--serif:Georgia,"Times New Roman",serif;--swap:16px Georgia,serif}
body{font:17px/1.6 Arial,sans-serif;color:#222;background:#fff}
h1,h2{font-family:var(--serif)}
.fluid{font:clamp(22px,2.3vw,32px)/1.3 var(--serif)}
.fixed{font:22px/1.3 var(--serif)}
.literal{font:clamp(22px,2.3vw,32px)/1.3 Georgia,"Times New Roman",serif}
.copy .sub{font:clamp(22px,2.5vw,31px)/1.3 var(--serif)}
.copy .plain{font-family:var(--serif)}
.copy .scaled{font:22px/1.3 var(--serif)}
@media(max-width:600px){.copy .scaled{font-size:18px}}
.copy .responsive{font:22px/1.3 var(--serif)}
@media(max-width:600px){.copy .responsive{font-family:Verdana,sans-serif}}
.copy .stateful{font:22px/1.3 var(--serif)}
.copy .stateful:hover{font-family:Verdana,sans-serif}
.copy .important{font:22px/1.3 var(--serif)!important}
.copy .token{font:var(--swap)}
@media(max-width:600px){:root{--swap:14px Verdana,sans-serif}}
.recipe-responsive{font:clamp(22px,2.3vw,32px)/1.3 var(--serif)}
.recipe-important{font:clamp(22px,2.3vw,32px)/1.3 var(--serif)!important}
@media(max-width:600px){.recipe-responsive{font-family:Verdana,sans-serif}}
.closing h2{font:700 15px/1.4 Arial,sans-serif}
.words blockquote{font:1.3rem/1.5 var(--serif)}
.words p{margin:0}
.resized blockquote{font:1.3rem/1.5 var(--serif)}
@media(max-width:600px){.resized blockquote{font-size:1.1rem}}
.swapped blockquote{font:1.3rem/1.5 var(--serif)}
@media(max-width:600px){.swapped blockquote{font-family:Verdana,sans-serif}}
</style>';
$home = '<!doctype html><html><head>' . $css . '</head><body><main><h1>Title</h1><h2>Second</h2>
<p class="fluid">Fluid recipe</p><p class="fixed">Fixed recipe</p><p class="literal">Literal recipe</p><p class="recipe-responsive">Responsive recipe</p><p class="recipe-important">Important recipe</p>
<div class="copy"><p class="sub">Context fluid</p><p class="plain">Context longhand</p><p class="scaled">Context scaled</p>
<p class="responsive">Context responsive</p><p class="stateful">Context stateful</p><p class="important">Context important</p><p class="token">Context token</p></div>
<div class="words"><blockquote><p>Quote static</p><p>Quote second</p></blockquote></div>
<div class="resized"><blockquote><p>Quote resized</p></blockquote></div><div class="swapped"><blockquote><p>Quote swapped</p></blockquote></div>
<section class="closing"><h2>Closing heading</h2></section><a href="/other/">Other</a></main></body></html>';
// The same class outside the context renders the inherited font.
$other = '<!doctype html><html><head>' . $css . '</head><body><main><h1>Other</h1><p class="sub">Outside context</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $home, 'other/index.html' => $other)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$families = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    $families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
}
$block = static function (string $type, string $text) use ($markup): array {
    $tag = 'paragraph' === $type ? 'p' : 'h[1-6]';
    if (!preg_match('/<!-- wp:' . $type . '(?: (\{[^<]*\}))? --><' . $tag . '\b([^>]*)>' . $text . '<\//', $markup, $match)) throw new RuntimeException('Block stays native: ' . $text . "\n" . $markup);
    return array('' === $match[1] ? array() : json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
};
foreach (array('Fluid recipe', 'Fixed recipe', 'Literal recipe', 'Context fluid', 'Context longhand', 'Context scaled') as $text) {
    [$attrs, $tag] = $block('paragraph', $text);
    $slug = $attrs['fontFamily'] ?? null;
    if (null === $slug || !str_contains($tag, 'has-' . $slug . '-font-family')) throw new RuntimeException('A static paragraph font must be a font preset: ' . $text . ' ' . json_encode($attrs));
    if (!str_starts_with((string) ($families[$slug] ?? ''), 'Georgia')) throw new RuntimeException('The preset must hold the source family: ' . $text);
    if (str_contains($tag, 'font-size:')) throw new RuntimeException('Only the family moves; the size stays in the stylesheet: ' . $text);
}
foreach (array('Responsive recipe', 'Important recipe', 'Context responsive', 'Context stateful', 'Context important', 'Context token', 'Outside context') as $text) {
    [$attrs, $tag] = $block('paragraph', $text);
    if (isset($attrs['fontFamily']) || isset($attrs['style']['typography']['fontFamily']) || str_contains($tag, 'font-family')) throw new RuntimeException('A varying, !important or absent font must stay with the stylesheet: ' . $text);
}
foreach (array('Quote static' => true, 'Quote resized' => true, 'Quote swapped' => false) as $text => $ownsFont) {
    if (!preg_match('/<!-- wp:quote (?:(\{[^<]*\}) )?--><blockquote\b([^>]*)><!-- wp:paragraph[^<]*--><p\b([^>]*)>' . $text . '<\//', $markup, $match)) throw new RuntimeException('Quote stays native: ' . $text . "\n" . $markup);
    $slug = json_decode($match[1] ?: '{}', true, 512, JSON_THROW_ON_ERROR)['fontFamily'] ?? null;
    if ($ownsFont && (null === $slug || !str_contains($match[2], 'has-' . $slug . '-font-family') || !str_starts_with((string) ($families[$slug] ?? ''), 'Georgia'))) throw new RuntimeException('A static quote font must be its font preset: ' . $text . ' ' . $match[0]);
    if (!$ownsFont && str_contains($match[1] . $match[2], 'font')) throw new RuntimeException('A quote font a breakpoint swaps must stay with the stylesheet: ' . $match[0]);
    if (str_contains($match[2], 'font-size:') || str_contains($match[3], 'font-family')) throw new RuntimeException('Only the family moves, to the quote, and its paragraphs inherit it: ' . $match[0]);
}
[$attrs, $tag] = $block('heading', 'Closing heading');
if (!isset($attrs['fontFamily']) || !str_contains($tag, 'has-' . $attrs['fontFamily'] . '-font-family')) throw new RuntimeException('A contextual heading font that differs from the Global Styles heading element is the heading\'s own preset.');
echo "Paragraph font shorthand preset ownership passed.\n";
