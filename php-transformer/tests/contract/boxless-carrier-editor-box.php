<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Carrier paragraphs the front end keeps boxless (`display:contents`) could
// not be edited: in the editor such a paragraph is the RichText root, an
// element with no box cannot take focus, and a click on its text selected the
// group around it (#5797). This covers the carriers earlier fixes left
// boxless: links that wrap other elements, a link alone in its block, a
// non-link inline layout carrier, and a link that is a flex item with its own
// margin and `order`. In the editor canvas each now takes a block box, and the
// box restates what the link owned as the item, so the canvas keeps the
// front-end order. The front end keeps the boxless carriers.
$page = '<!DOCTYPE html><html><head><style>'
    . 'body{font:16px/1.5 sans-serif}a{color:#165525}'
    . '.site-title a{text-decoration:none;font-size:24px}'
    . '.hero-link{display:grid;grid-template-columns:1fr 1fr;gap:16px;text-decoration:none}'
    . '.meta span{display:block;font-size:12px}.meta strong{display:block;font-size:20px}'
    . '.byline{display:flex;gap:12px}.byline strong{display:block;margin-bottom:4px}.byline span{display:block}'
    . '.entry{display:flex;flex-direction:column}.more{display:block;margin-top:20px;text-decoration:none;order:4;align-self:flex-start}'
    . '</style></head><body>'
    . '<header><div class="site-title"><a class="brand" href="/">Brand Name</a></div></header>'
    . '<main>'
    . '<a class="hero-link" href="/video/"><div class="meta"><span>Start here · Topic</span><strong>Post A title</strong></div><div class="note"><b>Video and article</b><span>Watch the explanation first.</span></div></a>'
    . '<div class="byline"><div class="avatar">AB</div><div><strong>Author Name</strong><span>Role line.</span></div></div>'
    . '<article class="entry"><h2>Post B</h2><a class="more" href="/post-b/">Read More</a><p>Excerpt.</p></article>'
    . '</main></body></html>';

$result = (new HtmlTransformer())->transform($page)->toArray();
$blocks = (string) ($result['serialized_blocks'] ?? '');
if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) {
    throw new RuntimeException('the page is not editor-valid');
}
$css = static function (string $exclude) use ($result): string {
    $parts = array();
    foreach ((array) ($result['assets'] ?? array()) as $asset) {
        if ('css' === ($asset['kind'] ?? '') && $exclude !== ($asset['stylesheet_target'] ?? null)) $parts[] = (string) ($asset['content'] ?? '');
    }
    return implode("\n", $parts);
};
$editor = $css('frontend');
$frontEnd = $css('editor');

// The shapes this covers import as boxless carriers.
$shapes = array(
    'link around other elements' => '/<p class="blocks-engine-inline-layout-carrier[^"]*blocks-engine-propagated-link[^"]*"[^>]*><a href="\/video\/"><strong>Post A title/',
    'non-link inline layout carrier' => '/<p class="blocks-engine-inline-layout-carrier"><strong>Author Name/',
    'flex item link' => '/<p class="[^"]*blocks-engine-synthetic-paragraph[^"]*"[^>]*><a class="more"/',
);
foreach ($shapes as $name => $pattern) {
    if (1 !== preg_match($pattern, $blocks)) throw new RuntimeException($name . ': the shape no longer imports as a boxless carrier: ' . $blocks);
}

// Editor: each boxless default is followed by a block box for the canvas.
$expected = array(
    'synthetic link carrier' => array(
        ':where(p.blocks-engine-synthetic-paragraph:not(.blocks-engine-source-box-paragraph):has(>a)){display:contents}',
        ':where(:root .editor-styles-wrapper p.blocks-engine-synthetic-paragraph:not(.blocks-engine-source-box-paragraph,.blocks-engine-inline-anchor-carrier):has(>a))[contenteditable="true"]{display:block}',
    ),
    'inline layout carrier' => array(
        ':where(p.blocks-engine-inline-layout-carrier){display:contents}',
        ':where(:root .editor-styles-wrapper p.blocks-engine-inline-layout-carrier:not(.blocks-engine-inline-anchor-carrier,[style*=margin],[style*=padding],[style*=border]))[contenteditable="true"]{display:block}',
    ),
);
foreach ($expected as $name => [$boxless, $box]) {
    $boxlessAt = strpos($editor, $boxless);
    $boxAt = strpos($editor, $box);
    if (false === $boxlessAt || false === $boxAt || $boxAt < $boxlessAt) {
        throw new RuntimeException($name . ': the editor canvas gives the boxless carrier no focusable box');
    }
}

// The flex item link's box takes its order and alignment, and none of the
// margin the link applies itself.
if (1 !== preg_match('/<p class="[^"]*\b(blocks-engine-editor-carrier-box-[0-9a-f]{16})\b[^"]*"[^>]*><a class="more"/', $blocks, $match)) {
    throw new RuntimeException('the flex item link carrier has no editor box marker: ' . $blocks);
}
$boxRule = ':root .editor-styles-wrapper p.' . $match[1] . '[contenteditable="true"]{margin-top:0;order:4;align-self:flex-start}';
if (!str_contains($editor, $boxRule)) {
    throw new RuntimeException('the editor box does not restate the link item placement: ' . $boxRule);
}

// Front end: the carriers stay boxless; the box rules match only in the canvas.
if (!str_contains($frontEnd, $expected['synthetic link carrier'][0]) || !str_contains($frontEnd, $expected['inline layout carrier'][0])) {
    throw new RuntimeException('the front end lost a boxless carrier default');
}

echo "Boxless carrier editor box passed\n";
