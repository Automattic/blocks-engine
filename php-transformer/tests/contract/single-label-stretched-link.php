<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A text link whose one label paragraph sits inside a chain of plain div
// wrappers, undecorated by an inline style (#5249): a row of page links in
// body content. The label paragraph is a complete link label, so it carries
// the destination as an editable inline link and the wrappers stay native
// groups behind one stretched hitbox, not a layout shell. The destination
// can be a same-page fragment or a route path.
$link = static fn (string $href, string $label): string => '<div class="cell"><a href="' . $href . '" target="_self" rel="noopener nofollow" style="text-decoration: none;">'
    . '<div class="tile" style="writing-mode: horizontal-tb;"><div><div class="frame"><div><div lang="en" class="label">'
    . '<p class="text" style="color: rgb(255, 255, 255); line-height: 22px;"><span class="run" style="font-size: 1em; text-decoration-line: none;">' . $label . '</span></p>'
    . '</div></div></div></div></div></a></div>';
foreach ( array('#page-two', '/studio-work/') as $href ) {
    $page = '<style>.tile{padding:8px 12px;background:#222}.label p{margin:0;color:#fff}</style><main><div class="row">'
        . $link($href, 'Studio Work') . $link($href . 'x', 'About') . '</div></main>';
    $result = (new HtmlTransformer())->transform($page)->toArray();
    $markup = $result['serialized_blocks'];
    if (str_contains($markup, '/layout-shell')) {
        throw new RuntimeException($href . ': a single-label text link must not become a layout shell: ' . $markup);
    }
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $markup);
    $xpath = new DOMXPath($dom);
    $anchors = $xpath->query('//p[contains(concat(" ", @class, " "), " text ")]/a[@href="' . $href . '" and @target="_self" and @rel="noopener nofollow"]');
    if (1 !== $anchors->length || 'Studio Work' !== trim((string) $anchors->item(0)?->textContent)
        || 2 !== $xpath->query('//a')->length
        || 2 !== $xpath->query('//div[contains(concat(" ", @class, " "), " blocks-engine-stretched-link ")][.//div[contains(concat(" ", @class, " "), " tile ")]]')->length) {
        throw new RuntimeException($href . ': the label paragraph must own the one editable destination inside a native stretched group: ' . $markup);
    }
    // Each link stays one content unit, as its layout shell was: lowering it
    // natively must not spend the document's wrapper budget (which would fold
    // unrelated group chains into layout shells).
    $metrics = (new EditabilityReport())->fromBlocks($result['blocks'])['metrics'];
    if ($metrics['wrapper_block_count'] !== substr_count($markup, '<!-- wp:group ') - 2) {
        throw new RuntimeException($href . ': a stretched-link group counts as content, not a wrapper: ' . json_encode($metrics));
    }
}
// A visible inline decoration stays on the source wrapper.
$underlined = str_replace('text-decoration: none;', 'text-decoration: underline;', $link('/studio-work/', 'Studio Work'));
if (!str_contains((new HtmlTransformer())->transform('<main>' . $underlined . '</main>')->toArray()['serialized_blocks'], '/layout-shell')) {
    throw new RuntimeException('An inline-underlined label link must keep its source wrapper.');
}

// A product card's details: the name paragraph opens the link and the price
// follows it in boxes of its own, beside a screen-reader label. The name
// carries the destination and the card stays native Groups.
$details = static fn (string $extra = '', string $css = '.details{color:#222;text-decoration:none}'): string => '<style>' . $css . 'p{margin:0}.price{display:flex;gap:4px}.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}.badge{position:absolute;top:0}</style>'
    . '<main><ul><li><a href="/shop/lamp/" class="thumb"><img src="lamp.jpg" alt="Lamp" width="200" height="200"></a>'
    . '<a class="details" data-hook="details-link" href="/shop/lamp/"><div><div class="stack"><div><p class="name">Desk lamp</p></div>'
    . '<div class="price"><span class="sr">Price</span><span class="amount">$20</span></div>' . $extra . '</div></div></a></li></ul></main>';
$markup = (new HtmlTransformer())->transform($details())->toArray()['serialized_blocks'];
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . $markup);
$xpath = new DOMXPath($dom);
if (str_contains($markup, '/layout-shell')
    || 1 !== $xpath->query('//div[contains(@class, "details blocks-engine-stretched-link")]//p[contains(@class, "name")]/a[@href="/shop/lamp/" and text()="Desk lamp"]')->length
    || 1 !== $xpath->query('//div[contains(@class, "details blocks-engine-stretched-link")]//*[contains(text(), "$20")]')->length
    || 2 !== $xpath->query('//a[@href="/shop/lamp/"]')->length || 0 !== $xpath->query('//a//a')->length) {
    throw new RuntimeException('A headingless details link must lower to native Groups with one link on its name: ' . $markup);
}
// A positioned box would lie over the stretched hitbox and take its clicks.
if (!str_contains((new HtmlTransformer())->transform($details('<div class="badge">New</div>'))->toArray()['serialized_blocks'], '/layout-shell')) {
    throw new RuntimeException('A details link with a positioned box inside must keep its source wrapper.');
}
// Only the name stays a link: a price painted by the browser's own link
// colour or underline would lose it.
foreach (array('', '.details{color:#222}', '.details{text-decoration:none}') as $css) {
    if (!str_contains((new HtmlTransformer())->transform($details('', $css))->toArray()['serialized_blocks'], '/layout-shell')) {
        throw new RuntimeException('A details link painted by the browser must keep its source wrapper: ' . $css);
    }
}
echo "Single-label stretched link contract passed.\n";
