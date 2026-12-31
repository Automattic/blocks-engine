<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The name is not visible text: an icon-only link can use core/button's title.
// A text link with an explicit button role still needs the typed companion.
$html = '<style>.control{display:inline-flex;padding:8px;background:#222;color:white;width:40px;height:40px}</style>'
    . '<div><a class="control" href="/profile" aria-label="Visit profile"><svg class="profile-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M0 0h24v24H0z"/></svg></a></div>'
    . '<div><a class="control" href="/empty" aria-label="Empty control"></a></div>'
    . '<div><a class="control" href="/account" role="button" aria-label="Open account">Go</a></div>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$buttons = array();
$visit = static function (array $blocks) use (&$visit, &$buttons): void {
    foreach ($blocks as $block) {
        if ('core/button' === ($block['blockName'] ?? '')) $buttons[] = $block;
        $visit($block['innerBlocks'] ?? array());
    }
};
$visit($result['blocks']);
if (2 !== count($buttons)
    || 'Visit profile' !== ($buttons[0]['attrs']['title'] ?? '')
    || '/profile' !== ($buttons[0]['attrs']['url'] ?? '')
    || !str_contains($buttons[0]['attrs']['text'] ?? '', '<img')
    || 'Empty control' !== ($buttons[1]['attrs']['title'] ?? '')
    || !str_contains($buttons[1]['attrs']['text'] ?? '', 'Empty control')
    || 1 !== substr_count($result['serialized_blocks'], '<!-- wp:custom/accessible-link ')
    || 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) {
    throw new RuntimeException('Icon-only and empty named controls must use core buttons without losing their artwork or name: ' . json_encode($result));
}
// The source's fixed icon geometry must beat Core's two-class width:100%
// reset after the button wrapper is flattened.
$inline = (new HtmlTransformer())->transform('<style>.icon{display:inline-flex;padding:8px;width:40px;height:40px;background:#222}</style><div><a class="icon" href="/a" aria-label="First"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></a> <a class="icon" href="/b" aria-label="Second"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></a></div>')->toArray();
$css = implode("\n", array_column($inline['assets'], 'content'));
if (!str_contains($inline['serialized_blocks'], 'wp:button ')
    || !str_contains($css, '.blocks-engine-layout-child-button> :where(.wp-block-button__link)') || !str_contains($css, 'width:40px')) {
    throw new RuntimeException('Flattened icon button geometry must override Core link sizing.');
}
// An inline SVG with no role, name or description of its own adds nothing to
// its labelled link: it lowers to an empty-alt image inside a core button, in a
// row of icon links and in a fixed floating control, with no link companion.
$unnamed = (new HtmlTransformer())->transform('<style>.contact{display:flex;gap:12px}.contact a,.float{display:flex;align-items:center;justify-content:center;width:40px;height:40px;border:1px solid #ccc;border-radius:8px;color:#555}.float{position:fixed;right:24px;bottom:24px;background:#25d366;border-radius:50%}</style>'
    . '<footer><div class="contact"><a href="https://example.com/a" aria-label="First network"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="20" height="20" rx="5"></rect></svg></a>'
    . '<a href="https://example.com/b" aria-label="Second network"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path></svg></a></div></footer>'
    . '<a class="float" href="https://example.com/chat" aria-label="Start a chat" target="_blank" rel="noopener"><svg width="28" height="28" viewBox="0 0 24 24" fill="white"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z"></path></svg></a>')->toArray();
$buttons = array();
$visit($unnamed['blocks']);
$titles = array_map(static fn (array $button): string => (string) ($button['attrs']['title'] ?? ''), $buttons);
if (array('First network', 'Second network', 'Start a chat') !== $titles
    || 3 !== substr_count($unnamed['serialized_blocks'], 'alt=""')
    || str_contains($unnamed['serialized_blocks'], 'accessible-link')
    || str_contains($unnamed['serialized_blocks'], 'wp:html')
    || 'pass' !== ($unnamed['source_reports']['wp_block_validity']['status'] ?? '')) {
    throw new RuntimeException('Links named by aria-label around unnamed SVG icons must be core buttons titled with that name: ' . $unnamed['serialized_blocks']);
}
// Named graphics and nested controls retain their semantic surface.
$semantic = (new HtmlTransformer())->transform('<style>.control{display:inline-flex;padding:8px;background:#222}</style><main><a class="control" href="/graphic" aria-label="Graphic"><svg role="img" aria-label="Chart" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></a><a href="/nested" aria-label="Nested"><button class="control"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></button></a></main>')->toArray();
if (2 !== substr_count($semantic['serialized_blocks'], '<!-- wp:custom/accessible-link ')
    || !str_contains($semantic['serialized_blocks'], '<button class="control">')) {
    throw new RuntimeException('Named graphical links and nested controls must retain their semantic surface.');
}
// A named logo whose text uses an author web font cannot become a RichText
// image (the image document cannot load the font). The link keeps the source
// SVG, its name included, instead of saving an empty link.
$logo = (new HtmlTransformer())->transform('<style>@font-face{font-family:"Brand Sans";src:url(data:font/woff2;base64,AAAA) format("woff2")}.logo{display:inline-flex;align-items:center;padding:8px;border-radius:16px}</style>'
    . '<header><a class="logo" href="#top" aria-label="Brand"><svg viewBox="0 0 330 148" role="img" aria-label="Brand logo"><circle cx="249" cy="49" r="4.5" fill="#540c0d"></circle><text x="157" y="138" fill="#6d90c2" font-family="Brand Sans, sans-serif">Mark</text></svg></a></header><main id="top"><p>Body</p></main>')->toArray();
$logoLink = '';
$findLink = static function (array $blocks) use (&$findLink, &$logoLink): void {
    foreach ($blocks as $block) {
        if ('custom/accessible-link' === ($block['blockName'] ?? '')) $logoLink = $block;
        $findLink($block['innerBlocks'] ?? array());
    }
};
$findLink($logo['blocks']);
$logoContent = (string) ($logoLink['attrs']['content'] ?? '');
if ('raw-source' !== ($logoLink['attrs']['contentMode'] ?? '')
    || !str_contains($logoContent, 'aria-label="Brand logo"') || !str_contains($logoContent, '<circle') || !str_contains($logoContent, '>Mark</text>')
    || !str_contains($logo['serialized_blocks'], '<a href="#top" aria-label="Brand" class="logo">' . $logoContent . '</a>')
    || 'pass' !== ($logo['source_reports']['wp_block_validity']['status'] ?? '')) {
    throw new RuntimeException('A labelled link around a named web-font logo must keep its SVG artwork: ' . $logo['serialized_blocks']);
}
echo "Core icon button accessible name contract passed.\n";
