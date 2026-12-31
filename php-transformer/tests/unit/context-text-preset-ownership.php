<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><style>
body{color:#222;background:#fff;font-family:Arial,sans-serif}
.banner p{color:#77716a;font-family:Georgia,serif}.gallery .caption .caption-heading{font-family:Georgia,serif;font-weight:700}.serif{font-family:Georgia,serif}.variant p{color:#77716a}
.banner h2{color:#77716a;font-family:Georgia,serif}.variant p:hover{color:red}.responsive p{color:#77716a}
@media(max-width:600px){.responsive p{color:red}}
#content :where(.rich-copy,.list-copy,.title-copy,.quote-copy,.dynamic-copy,.nested-quote-copy,.state-copy,.mixed-copy){--copy-color:var(--copy-ink);color:var(--copy-color);font:var(--copy-font)}
#content{--copy-ink:#694f23;--copy-font:16px Georgia,serif;--swap-font:16px Georgia,serif}
#content :where(.swap-copy){color:var(--copy-ink);font:var(--swap-font)}
#content > .literal-copy{color:#694f23;font:var(--copy-font)}
#content > .color-only-copy{color:var(--copy-ink)}
#content > .plain-copy,#content > .plain-hover-copy,#content > .plain-narrow-copy{color:#694f23}#content > .plain-hover-copy:hover{color:red}
@media(max-width:600px){#content > .plain-narrow-copy{color:red}}
@media(max-width:600px){#content > .every-width-copy{color:#694f23}#content > .changing-width-copy{color:red}}@media(min-width:601px){#content > .every-width-copy,#content > .changing-width-copy{color:#694f23}}
#content .state-copy:hover{--copy-ink:red}
@media(max-width:600px){#content{--copy-font:14px Georgia,serif;--swap-font:14px Verdana,sans-serif}#content .dynamic-copy{--copy-ink:red}}
</style></head><body><main><div class="banner"><p>Context paint</p><h2>Heading paint</h2></div>
<div class="variant"><p>State paint</p></div>
<div class="gallery"><div class="caption"><div class="caption-heading">Classed paint</div></div></div>
<div class="responsive"><p>Responsive paint</p></div><p class="serif">Serif</p>
<section id="content"><div class="rich-copy"><p>Inherited copy</p><p>More copy</p></div>
<div class="list-copy" data-testid="richTextElement"><ul><li><p>Listed copy</p></li><li><p>More listed copy</p></li></ul></div>
<div class="title-copy"><h3>Title copy</h3></div>
<div class="quote-copy" data-testid="richTextElement"><blockquote>Quoted copy</blockquote></div>
<div class="nested-quote-copy"><blockquote><div><p>Nested quote copy</p></div></blockquote></div>
<div class="dynamic-copy"><p>Dynamic copy</p><p>More dynamic copy</p></div>
<div class="state-copy"><p>State copy</p><p>More state copy</p></div>
<div class="literal-copy"><p>Literal copy</p><p>More literal copy</p></div>
<div class="swap-copy"><p>Swapped copy</p><p>More swapped copy</p></div>
<div class="color-only-copy"><p>Color only</p><p>More copy</p></div>
<div class="plain-copy"><p>Plain copy</p><p>More plain copy</p></div>
<div class="plain-hover-copy"><p>Hover copy</p><p>More hover copy</p></div>
<div class="plain-narrow-copy"><p>Narrow copy</p><p>More narrow copy</p></div>
<div class="every-width-copy"><p>Every width</p><p>More every width</p></div>
<div class="changing-width-copy"><p>Changing width</p><p>more changing width</p></div>
<div class="mixed-copy"><p>Card copy</p><div><p>Nested layout copy</p><p>More layout copy</p></div></div></section></main></body></html>';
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
// Class-list observations see only the class recipe, so an author-classed
// paragraph's contextual font needs the same native owner, as a preset and
// never as a second literal copy.
if (!preg_match('/<p\b([^>]*)>Classed paint<\/p>/', $markup, $match)) throw new RuntimeException('Classed paragraph stays native.');
if (!preg_match('/has-[a-z0-9-]+-font-family/', $match[1]) || str_contains($match[1], 'font-family:')) throw new RuntimeException('A classed paragraph must own its contextual font as a preset.');
// A classless heading's contextual colour reaches native colour support too;
// its font stays with the Global Styles heading element, to which its rule yields.
if (!preg_match('/<h2\b([^>]*)>Heading paint<\/h2>/', $markup, $match)) throw new RuntimeException('Context heading stays native.');
if (!str_contains($match[1], 'has-text-color')) throw new RuntimeException('Classless context heading colour must be owned by native block colour support.');
if (str_contains($match[1], 'font-family') || preg_match('/\.banner h2\{[^}]*font-family/', implode("\n", array_column($plan['assets'], 'content')))) throw new RuntimeException('Context heading font must follow the Global Styles heading element.');
// The source paint belongs to the intermediate group, not to each of its
// paragraphs, including a rich-text wrapper whose only flow is a list of
// paragraphs, a heading or a quotation of text. Ancestor controls can distinguish that explicit color boundary.
$palette = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
    $palette = array_column($theme['settings']['color']['palette'] ?? array(), 'color', 'slug');
    $families = array_column($theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug');
}
foreach (array('rich-copy' => true, 'list-copy' => true, 'title-copy' => true, 'quote-copy' => true, 'nested-quote-copy' => false, 'dynamic-copy' => false, 'state-copy' => false, 'literal-copy' => true, 'color-only-copy' => true, 'plain-copy' => true, 'plain-hover-copy' => false, 'plain-narrow-copy' => false, 'every-width-copy' => true, 'changing-width-copy' => false, 'mixed-copy' => false) as $class => $ownsColor) {
    if (!preg_match('/<!-- wp:group (\{[^<]*\}) --><div\b(?=[^>]*\b' . $class . '\b)([^>]*)>/', $markup, $match)) throw new RuntimeException('Copy group stays native.');
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    if ($ownsColor !== (isset($attrs['textColor']) || isset($attrs['style']['color']['text']))) throw new RuntimeException('Only paragraph wrappers with a static contextual color own that color: ' . $class);
    if ($ownsColor !== str_contains($match[2], 'has-text-color')) throw new RuntimeException('The saved group must expose its native color ownership.');
    if ($ownsColor) {
        $value = $palette[$attrs['textColor'] ?? ''] ?? $attrs['style']['color']['text'] ?? '';
        if ('#694f23' !== strtolower($value)) throw new RuntimeException('Native ownership must preserve the original color.');
    }
}
// The wrapper's typography recipe reads a token each breakpoint redefines
// only to scale the size: its family is one value at every width, so native
// typography support owns it, while the responsive size stays in CSS. A
// family a breakpoint swaps stays in the stylesheet.
foreach (array('rich-copy' => true, 'list-copy' => true, 'swap-copy' => false) as $class => $ownsFamily) {
    if (!preg_match('/<!-- wp:group (\{[^<]*\}) --><div\b(?=[^>]*\b' . $class . '\b)([^>]*)>/', $markup, $match)) throw new RuntimeException('Copy group stays native: ' . $class);
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $family = isset($attrs['fontFamily']) ? ($families[$attrs['fontFamily']] ?? null) : ($attrs['style']['typography']['fontFamily'] ?? null);
    if (is_string($family) && str_starts_with($family, 'var:preset|font-family|')) $family = $families[substr($family, strlen('var:preset|font-family|'))] ?? null;
    if ($ownsFamily !== (null !== $family)) throw new RuntimeException('Only a breakpoint-invariant contextual font family is owned by group typography support: ' . $class);
    if ($ownsFamily && !str_contains(strtolower((string) $family), 'georgia')) throw new RuntimeException('Native ownership must preserve the original family.');
    if ($ownsFamily !== (1 === preg_match('/has-[a-z0-9-]+-font-family|font-family:/', $match[2]))) throw new RuntimeException('The saved group must expose its native font-family ownership: ' . $class);
    if (str_contains($match[2], 'font-size')) throw new RuntimeException('The responsive size stays with the stylesheet: ' . $class);
}
if (!preg_match('/<p\b([^>]*)>Inherited copy<\/p>/', $markup, $match) || str_contains($match[1], 'has-text-color')) throw new RuntimeException('The paragraph must still inherit its color from the group.');
if (!preg_match('/<p\b([^>]*)>Quoted copy<\/p>/', $markup, $match) || str_contains($match[1], 'has-text-color')) throw new RuntimeException('The quoted paragraph must inherit its color from the group.');
// Every rule of a device-captured document carries the capture's device gate,
// which is no author context: its text styles still reach the native owners
// Global Styles changes, wherever the author stated them.
$gate = ':where([data-blocks-engine-capture-device-document="desktop"]) ';
$css = ':root{--title:normal 700 30px/1.2 Georgia,serif;--note:normal 14px/1.4 Arial,sans-serif;--ink:64,54,47}'
    . 'body{font:16px/1.5 Arial,sans-serif;color:rgb(64,54,47)}h2{font-family:Georgia,serif}'
    . implode('', array_map(static fn (string $rule): string => $gate . $rule, array(
        '.tone{text-align:center}',
        // `--unset-ink` reads a missing property, so the fallback applies.
        '.name{--unset-ink:var(--missing);--base:rgb(var(--ink));color:var(--unset-ink,var(--base));font-family:Arial,sans-serif;font-size:28px}',
        '.label{font-family:Arial,sans-serif;color:rgb(var(--ink))}', '.code{font:var(--note);color:rgb(var(--ink))}', '.title{font:var(--title)}',
        '.card .price{font:var(--note);color:rgb(var(--ink))}',
        '.card .teaser{font:var(--note);color:rgb(var(--ink))}.teaser{position:relative}.fade{position:absolute;right:0;bottom:0;width:40px;height:20px;background:linear-gradient(to right,transparent,#fff)}',
        '.card .sale{font:var(--note);color:rgb(var(--ink))}', '.card .sale:hover{color:red}',
    )));
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><div data-blocks-engine-capture-device-document="desktop"><main>'
    . '<h1 class="name">Product name</h1><section class="box"><div class="tone"><p class="label">Label 12</p></div><p>More.</p></section><section class="box"><div class="tone"><p class="code">Code 12</p></div><p>More.</p></section>'
    . '<h2 class="title">Section two</h2><h2 class="title">Section three</h2>'
    . '<div class="card"><div class="price"><div class="line"><span>12 euros</span><span class="hint">Price</span></div></div></div>'
    . '<div class="card"><div class="sale"><div class="line"><span>9 euros</span><span class="hint">Sale</span></div></div></div>'
    . '<div class="card"><h3>Story</h3><div class="body"><div class="teaser"><div class="line">First words of a story</div><a class="fade" href="/story"></a></div></div></div>'
    . '<p>Body copy that is long enough to be the text of this page.</p><p>More body copy for the page.</p></main></div></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['pages'], $plan['template_parts']), 'canonical_block_markup'));
foreach (array(
    'a heading coloured by a fallback' => array('name', true, true),
    'a text folded with its wrapper' => array('label', true, true),
    'a folded text whose font shorthand is a token' => array('code', true, true),
    'a heading whose font shorthand is a token' => array('title', false, true),
    'a wrapper of loose text' => array('price', true, true),
    'a wrapper of loose text under an empty link' => array('teaser', true, true),
    'a wrapper whose colour a state changes' => array('sale', false, true),
) as $case => [$class, $ownsColor, $ownsFont]) {
    if (!preg_match('/<(?:h1|h2|p|div)\b[^>]*class="[^"]*\b' . $class . '\b[^>]*>/', $markup, $match)) throw new RuntimeException("Device-captured text stays native: {$case}.");
    $tag = str_replace('has-text-color', '', $match[0]);
    if ($ownsColor !== (1 === preg_match('/\bhas-[a-z0-9-]+-color\b|--wp--preset--color--/', $tag))) throw new RuntimeException("Device-captured text colour has the wrong owner: {$case}.");
    if ($ownsFont !== (1 === preg_match('/\bhas-[a-z0-9-]+-font-family\b|--wp--preset--font-family--/', $tag))) throw new RuntimeException("Device-captured text font has the wrong owner: {$case}.");
}
// A lone link's paragraph does not carry the link's class, so nothing else
// gives it the family of the link's font shorthand.
$html = '<!doctype html><html><head><style>:root{--serif:Georgia,serif;--swap:20px Georgia,serif}body{font:16px/1.5 sans-serif}.brand{font:1.7rem var(--serif)}.swap{font:var(--swap)}.hover:hover,.hover{font:1.7rem var(--serif)}'
    . '.hover:hover{font:1.7rem monospace}@media(max-width:600px){:root{--swap:20px Verdana,sans-serif}}</style></head><body><main><h1>Title</h1><div><a class="brand" href="/">Brand link</a></div><div><a class="swap" href="/">Swap link</a></div><div><a class="hover" href="/">Hover link</a></div></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
foreach (array('Brand link' => true, 'Swap link' => false, 'Hover link' => false) as $text => $ownsFont) {
    if (!preg_match('/<p\b([^>]*)>(?:(?!<\/p>).)*' . $text . '/', $markup, $match)) throw new RuntimeException("A lone link stays in a paragraph: {$text}.");
    if ($ownsFont !== str_contains($match[1], '-font-family')) throw new RuntimeException("A lone link's font shorthand has the wrong owner: {$text}.");
}
// A menu's items take their font from a contextual rule whose shorthand reads a
// token, and the links inherit it: the item is the block that can own it.
$html = '<!doctype html><html><head><style>:root{--menu:Arial,sans-serif}body{font:16px/1.5 Georgia,serif}.bar li,.card .blurb{font:700 12px var(--menu)}</style></head><body><main><p>Body copy that is long enough to be the text of this page.</p>'
    . '<div class="bar"><p>Intro</p><ul><li>Pies and <a href="/pies">more</a></li></ul></div><section class="card"><div class="blurb"><div><p>Short words.</p></div><p>More words.</p></div></section></main></body></html>';
$markup = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
if (!preg_match('/<!-- wp:list-item \{[^>]*"fontFamily":"[a-z0-9-]+"/', $markup)) throw new RuntimeException('A list item owns the font a contextual rule gives it: ' . $markup);
if (!preg_match('/<!-- wp:group \{"className":"blurb[^>]*"fontFamily":"[a-z0-9-]+"/', $markup)) throw new RuntimeException('A group owns the font a contextual rule gives it: ' . $markup);
// Folding a card's body into the wrapper around its excerpt gives the group a
// class list no source element had, so the group names the class's font itself.
$html = '<!doctype html><html><head><style>body{font:16px/1.5 Arial,sans-serif}.body{margin:0}.excerpt{font:italic 14px Georgia,serif;color:#345}.lively{font:14px Georgia,serif}.lively:hover{font-family:monospace}</style></head><body><main><p>Body copy that is long enough to be the text of this page.</p>'
    . '<div class="body"><div class="excerpt"><p>First.</p><p>Second.</p></div></div><div class="body"><div class="lively"><p>Third.</p><p>Fourth.</p></div></div></main></body></html>';
$markup = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'];
foreach (array('excerpt' => true, 'lively' => false) as $class => $ownsFont) {
    if (!preg_match('/<!-- wp:group (\{[^>]*"className":"[^"]*\bbody\b[^"]*\b' . $class . '\b[^>]*\}) -->/', $markup, $match)) throw new RuntimeException("The two wrappers fold into one group: {$class}. " . $markup);
    if ($ownsFont !== str_contains($match[1], '"fontFamily"')) throw new RuntimeException("A folded group's class font has the wrong owner: {$class}. " . $match[1]);
}
// A heading owns the font a contextual rule gives it, also when a breakpoint or
// the heading's own class states the same one. Where the rule yields to the
// Global Styles heading element instead, the heading keeps following that.
$headings = static function (string $css, string $body): array {
    $html = '<!doctype html><html><head><style>body{font:16px/1.5 Georgia,serif}' . $css . '</style></head><body><main><p>Body copy that is long enough to be the text of this page.</p>' . $body . '</main></body></html>';
    $markup = implode("\n", array_column((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['wordpress_site_plan']['pages'], 'canonical_block_markup'));
    preg_match_all('/<!-- wp:heading (\{.*?\}) -->\s*<h\d[^>]*>(?:<a [^>]*>)?([^<]+)/', $markup, $match);
    return array_map(static fn (string $attributes): bool => isset(json_decode($attributes, true)['fontFamily']), array_combine($match[2], $match[1]));
};
$body = '<div class="brand"><h1><a href="/">Shop name</a></h1></div><div class="panel"><h2>Panel title</h2><p>Text.</p></div>';
$css = 'h2{font-family:Georgia,serif}.brand h1{font:700 36px Georgia,serif}.panel h2{font-family:Georgia,serif}';
$owned = $headings($css . 'h3{font-family:Caudex,serif}@media(min-width:700px){.brand h1{font:700 62px Georgia,serif}}'
    . '.grid .title{font-family:Karla,sans-serif}.grid .lively{font-family:Karla,sans-serif}.grid .lively:hover{font-family:monospace}'
    . '.grid .wide{font:20px Karla,sans-serif}@media(min-width:700px){.grid .wide{font:20px Verdana,sans-serif}}',
    $body . '<h3>Plain title</h3><div class="grid"><h3 class="title">Mug</h3><p>Text.</p><h3 class="lively">Cup</h3><p>Text.</p><h3 class="wide">Bowl</h3><p>Text.</p></div>');
if (array('Shop name' => true, 'Panel title' => true, 'Plain title' => false, 'Mug' => true, 'Cup' => false, 'Bowl' => false) !== $owned) throw new RuntimeException('A contextual heading font has the wrong owner: ' . json_encode($owned));
$owned = $headings($css, $body);
if (array('Shop name' => false, 'Panel title' => false) !== $owned) throw new RuntimeException('A heading whose rule yields must follow Global Styles: ' . json_encode($owned));
echo "Context text preset ownership passed.\n";
