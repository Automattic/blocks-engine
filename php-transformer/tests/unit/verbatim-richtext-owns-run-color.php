<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// RichText kept verbatim, outside paragraph lowering, must give a colour an
// author rule paints a native owner, as paragraph RichText does: an inline
// colour mark. Two runs had none. A format tag (`<strong>`) in an inline
// layout carrier: RichText keeps it by name only, so a style on it would be
// dropped. An image caption coloured by a rule on the caption itself:
// core/image has no caption colour support. A colour a breakpoint or a state
// varies stays with its rule, and a run no rule paints gets no mark. An author
// custom property is owned as its static value, which needs no stylesheet.
// A table cell is RichText too, and core/table has no cell colour support: a
// header cell an author rule paints owns that colour with the same mark, so a
// block colour control around the table is not silently overridden by a
// stylesheet colour on the cell.
// A loose link becomes its own paragraph holding the link verbatim. An
// `aria-hidden` span in it cannot become a mark (the attribute would be lost),
// so it owns its rule colour in its own style and keeps its attributes.
$html = '<!doctype html><html><head><style>
body{color:#131310;background:#f8f4ea}:root{--paper:#f8f4ea}
.kicker{display:flex;gap:9px}.kicker strong{color:#ab2911}
.plain{display:flex;gap:9px}
.art{position:relative}.art figcaption{position:absolute;bottom:0;right:0;background:#131310;color:var(--paper)}
.varied figcaption{color:#534d42}@media(max-width:600px){.varied figcaption{color:#ab2911}}
.hovered figcaption{color:#534d42}.hovered figcaption:hover{color:#ab2911}
.grid{width:100%;border-collapse:separate}.grid thead th{background:#edf4e7;color:#165525;font-weight:800}
.details b{color:var(--detail-ink)}
@media(max-width:600px){.details .adaptive b{color:#165525}}
a{color:inherit;text-decoration:none}:root{--cue:#a87980}
.more{color:#493c3d}.more:hover{color:var(--cue)}.more span{margin-left:6px;color:var(--cue)}
.brand .name{font-weight:700}.brand .name b{color:#a87980}
.lively:hover span{color:#165525}
@media(max-width:600px){.fluid span{color:#165525}}
#notes .who{color:#ab2911}#notes .same{color:#131310}#notes .tag{color:#165525}#notes time:hover{color:#165525}#notes time{color:#534d42}
.bare{color:#493c3d}.bare span{margin-left:6px}
</style></head><body><main>
<section><h2>Stories</h2><div class="kicker"><strong>Kicker run</strong><span>Dakar</span></div>
<div class="plain"><strong>Plain run</strong><span>Lagos</span></div></section>
<section><figure class="art"><img src="a.jpg" alt="Art" width="100" height="80"><figcaption>Painted caption</figcaption></figure>
<figure class="varied"><img src="b.jpg" alt="Varied" width="100" height="80"><figcaption>Varied caption</figcaption></figure>
<figure class="hovered"><img src="c.jpg" alt="Hovered" width="100" height="80"><figcaption>Hovered caption</figcaption></figure>
<figure><img src="d.jpg" alt="Bare" width="100" height="80"><figcaption>Bare caption</figcaption></figure></section>
<section><h2>Prices</h2><table class="grid"><thead><tr><th scope="col">Stay</th><th scope="col">Price</th></tr></thead><tbody><tr><th scope="row">One night</th><td>Plain cell</td></tr></tbody></table></section>
<section><h2>Details</h2><ul class="details" style="--detail-ink:#ab2911">
<li><b>Static label</b> One</li><li class="adaptive"><b>Adaptive label</b> Two</li></ul></section>
<section><h2>Links</h2><div><a class="more" href="#one">Static link <span aria-hidden="true">↗</span></a></div>
<div><a class="brand" href="#two"><span class="name">Brand <b>link</b></span></a></div>
<div><a class="more lively" href="#three">Hover link <span aria-hidden="true">↗</span></a></div>
<div><a class="more fluid" href="#four">Fluid link <span aria-hidden="true">↗</span></a></div>
<div><a class="bare" href="#five">Bare link <span aria-hidden="true">↗</span></a></div></section>
<section id="notes"><h2>Notes</h2><div><cite class="who">Mina</cite> <span class="tag">New</span> wrote</div>
<p>Reply by <cite class="same">Olav</cite> <span class="tag">Old</span></p><p>Seen <time>today</time> by <cite>Ines</cite></p></section>
</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
}
// The colour a mark owns, as a literal or as a palette preset class.
$markColor = static function (string $mark) use ($palette): string {
    if (preg_match('/style="[^"]*(?<![-\w])color:\s*([^;"]+)/', $mark, $match)) return strtolower(trim($match[1]));
    preg_match_all('/\bhas-([a-z0-9-]+)-color\b/', $mark, $matches);
    foreach ($matches[1] as $slug) if (isset($palette[$slug])) return strtolower($palette[$slug]);
    return '';
};
foreach (array('<strong>(<mark\b[^>]*>)Kicker run</mark></strong>' => '#ab2911', '<figcaption\b[^>]*>(<mark\b[^>]*>)Painted caption</mark></figcaption>' => '#f8f4ea', '<thead><tr><th scope="col">(<mark\b[^>]*>)Stay</mark></th>' => '#165525') as $pattern => $color) {
    if (!preg_match('#' . $pattern . '#', $markup, $match)) throw new RuntimeException('A rule-painted run must own its colour with an inline colour mark: ' . $color);
    if ($color !== $markColor($match[1])) throw new RuntimeException('The colour mark must keep the source colour: ' . $color);
    if (!str_contains($match[1], 'role="none"')) throw new RuntimeException('The colour mark must not announce itself as highlighted text.');
}
if (!str_contains($markup, '<strong>Plain run</strong>')) throw new RuntimeException('A run no rule paints keeps no colour mark.');
if (!str_contains($markup, '<th scope="row">One night</th><td>Plain cell</td>')) throw new RuntimeException('A table cell no rule paints keeps no colour mark.');
foreach (array('Varied caption', 'Hovered caption', 'Bare caption') as $text) {
    if (!preg_match('#<figcaption\b[^>]*>' . $text . '</figcaption>#', $markup)) throw new RuntimeException('A caption colour a breakpoint or state varies, or no rule paints, stays with the stylesheet: ' . $text);
}
if (!preg_match('#<li\b[^>]*><b>(<mark\b[^>]*>)Static label</mark></b>\s*One</li>#', $markup, $match) || '#ab2911' !== $markColor($match[1])) throw new RuntimeException('A list label must own the static colour resolved against its source list.');
if (!str_contains($markup, '<b>Adaptive label</b>')) throw new RuntimeException('A responsive list label must not freeze its colour in a mark.');
if (!preg_match('#Static link (<span\b[^>]*>)↗</span></a></p>#', $markup, $match)) throw new RuntimeException('A loose link must keep its inline span.');
if (!str_contains($match[1], 'aria-hidden="true"')) throw new RuntimeException('The span in a loose link must keep its attributes.');
if (!preg_match('/style="[^"]*(?<![-\w])color:\s*(?:var\(--wp--preset--color--([a-z0-9-]+)\)|(#[0-9a-f]{6}))/i', $match[1], $color)
    || '#a87980' !== strtolower($color[2] ?? $palette[$color[1]] ?? '')) throw new RuntimeException('A rule-painted span in a loose link must own its colour inline: ' . $match[1]);
if (!preg_match('#<mark\b[^>]*font-weight:700[^>]*>Brand <b>#', $markup)) throw new RuntimeException('A styled span that becomes a mark must keep carrying its own styles around a coloured format tag.');
foreach (array('Hover link', 'Fluid link', 'Bare link') as $text) {
    if (!preg_match('#' . $text . ' (<span\b[^>]*>)↗</span></a></p>#', $markup, $match) || preg_match('/(?<![-\w])color:/', $match[1])) throw new RuntimeException('A span colour a state or breakpoint varies, or no rule paints, stays with the stylesheet: ' . $text);
}
// RichText keeps `<cite>` with its class, so the rule colour would hide one set
// on the block: the text-colour format states it, where the editor can change
// it, equal to the inherited colour or not.
foreach (array('who' => '#ab2911', 'same' => '#131310') as $class => $expected) {
    if (!preg_match('#<cite class="' . $class . '"><mark\b([^>]*)>#', $markup, $match) || !str_contains($match[1], 'has-inline-color')) throw new RuntimeException('A rule-painted cite must hold the text-colour format: ' . $class);
    $actual = preg_match('/\bhas-([a-z0-9-]+)-color\b(?<!has-inline-color)/', $match[1], $slug) ? ($palette[$slug[1]] ?? '') : (preg_match('/(?<![-\w])color:([^;"]+)/', $match[1], $literal) ? $literal[1] : '');
    if ($expected !== strtolower($actual)) throw new RuntimeException('The format must state the rule colour: ' . $class . ' ' . $actual);
}
if (!str_contains($markup, 'Seen <time>today</time> by <cite>Ines</cite>')) throw new RuntimeException('A kept tag whose colour a state varies, or no rule paints, stays with the stylesheet.');
echo "Verbatim RichText run colour ownership passed.\n";
