<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><style>
body{color:#222;background:#fff;font-family:Arial,sans-serif}
.banner p{color:#77716a;font-family:Georgia,serif}.gallery .caption .caption-heading{font-family:Georgia,serif;font-weight:700}.serif{font-family:Georgia,serif}.variant p{color:#77716a}
.banner h2{color:#77716a;font-family:Georgia,serif}.variant p:hover{color:red}.responsive p{color:#77716a}
@media(max-width:600px){.responsive p{color:red}}
#copy{--ink:#77716a;--type:16px/1.4 Georgia,serif;--variable-ink:var(--changing-ink);--changing-ink:#77716a;--hover-ink:#77716a;--space:16px}
#copy :where(.copy){color:var(--ink);font:var(--type)}
#copy :where(.padded){color:var(--ink);padding:var(--space)}
#copy :where(.responsive-ink){color:var(--variable-ink);font:var(--type)}
#copy :where(.hover-ink){color:var(--hover-ink);font:var(--type)}
#copy:hover{--hover-ink:#f00}
@media(max-width:600px){#copy{--type:14px/1.4 Georgia,serif;--changing-ink:#f00;--space:8px}}
</style></head><body><main><div class="banner"><p>Context paint</p><h2>Heading paint</h2></div>
<div class="variant"><p>State paint</p></div>
<div class="gallery"><div class="caption"><div class="caption-heading">Classed paint</div></div></div>
<div class="responsive"><p>Responsive paint</p></div><p class="serif">Serif</p>
<section id="copy"><div id="static-copy" class="copy"><p><strong>Inherited</strong> paint</p><p>More inherited paint</p></div>
<div id="responsive-copy" class="responsive-ink"><p>Responsive ink</p><p>More responsive ink</p></div>
<div id="hover-copy" class="hover-ink"><p>Hover ink</p><p>More hover ink</p></div>
<div id="padded-copy" class="padded"><p>Padded copy</p><p>More padded copy</p></div>
<div id="linked-copy" class="copy"><p>Read <strong><a href="/details/">the details</a></strong>.</p></div>
</section></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
if (!preg_match('/<p\b([^>]*)>Context paint<\/p>/', $markup, $match)) throw new RuntimeException('Context paragraph stays native.');
if (!str_contains($match[1], 'has-text-color') || !preg_match('/has-[a-z0-9-]+-color/', $match[1])) throw new RuntimeException('Classless context paint must be owned by native block colour support.');
if (!preg_match('/has-[a-z0-9-]+-font-family/', $match[1])) throw new RuntimeException('Classless context font must be owned by native block typography support.');
foreach (array('State paint', 'Responsive paint') as $text) {
    if (!preg_match('/<p\b([^>]*)>' . $text . '<\/p>/', $markup, $match)) throw new RuntimeException('Variant paragraph stays native.');
    if (str_contains($match[1], 'has-text-color') || str_contains($match[1], 'color:')) throw new RuntimeException('Native binding must not freeze a selector variant.');
}
// An element with its own author class is identified by class-list
// observations, which own its paint through that class: the context handoff
// must not bind a second, literal copy of it.
if (!preg_match('/<p\b([^>]*)>Classed paint<\/p>/', $markup, $match)) throw new RuntimeException('Classed paragraph stays native.');
if (str_contains($match[1], 'font-family')) throw new RuntimeException('Context paint handoff must leave an author-classed paragraph to its class.');
// A classless heading's contextual colour reaches native colour support too;
// its font stays with the Global Styles heading element.
if (!preg_match('/<h2\b([^>]*)>Heading paint<\/h2>/', $markup, $match)) throw new RuntimeException('Context heading stays native.');
if (!str_contains($match[1], 'has-text-color')) throw new RuntimeException('Classless context heading colour must be owned by native block colour support.');
if (str_contains($match[1], 'font-family')) throw new RuntimeException('Context heading font must follow the Global Styles heading element.');
foreach (array('static-copy', 'responsive-copy', 'hover-copy', 'padded-copy', 'linked-copy') as $anchor) {
    if (!preg_match('/<!-- wp:group (\{[^<>]*?"anchor":"' . $anchor . '"[^<>]*?\}) -->/', $markup, $match)) {
        throw new RuntimeException("{$anchor} must remain a native group.");
    }
    $group = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    $ownsColor = isset($group['textColor']) || isset($group['style']['color']['text']);
    if (('static-copy' === $anchor) !== $ownsColor) {
        throw new RuntimeException("{$anchor}: only the static ink from the responsive text recipe of a prose-only group belongs on the group.");
    }
    if ('static-copy' === $anchor) {
        $slug = $group['textColor'] ?? '';
        if ('' === $slug || !preg_match('/<div id="static-copy" class="[^"]*\bhas-' . preg_quote($slug, '/') . '-color\b/', $markup)) {
            throw new RuntimeException('The inherited colour must render from the group preset.');
        }
    }
    if (isset($group['fontFamily']) || isset($group['style']['typography'])) {
        throw new RuntimeException("{$anchor}: do not move responsive typography into the block.");
    }
}
echo "Context text preset ownership passed.\n";
