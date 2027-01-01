<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A gallery script draws the archive's cards at coordinates in a box of fixed
// height. The query loop repeats one card for every post, so the cards become
// a grid of the drawn columns and the box grows with its posts. The category
// button names another category on each card, so it follows its own post.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$files = array('index.html' => '<main><h1>Field journal</h1></main>');
$cards = '';
foreach (array('river' => array(0, 193, 'Walks'), 'wood' => array(223, 194, 'Trees')) as $slug => [$left, $width, $category]) {
    $title = ucfirst($slug);
    $summary = 'Notes from the ' . $slug . ', written on the bank after a long wet morning of counting birds, drying boots and drawing maps.';
    $snippet = substr($summary, 0, 110); // The gallery cuts mid-word, without an ellipsis.
    $files[$slug . '.png'] = $png;
    $files['notes/' . $slug . '/index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="Written for search."><meta property="og:description" content="' . $summary . '"></head><body><main><h1>' . $title . '</h1><p>The path was wet.</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
    $cards .= '<div class="link-wrapper"><div class="item" id="item-' . $slug . '" style="position:absolute;inset:0px auto auto ' . $left . 'px;overflow:hidden;width:' . $width . 'px;height:394px">'
        . '<div class="media" style="width:' . $width . 'px;height:144px"><img src="/' . $slug . '.png" alt="' . $title . '" style="width:' . $width . 'px;height:144px"></div>'
        . '<div class="info"><a class="label" style="display:inline-block;padding:8px 16px;background:#123456;color:#fff" href="/topics/' . strtolower($category) . '/">' . $category . '</a><h2><a href="/notes/' . $slug . '/">' . $title . '</a></h2><p class="snippet">' . $snippet . '</p></div></div></div>';
}
$files['tag/field-notes/index.html'] = '<head><style>.gallery .item{position:absolute}.gallery .media{position:absolute;overflow:hidden}</style></head><main><h1>Field Notes</h1><section><div class="gallery" id="gallery" style="position:relative;width:640px;height:394px">' . $cards . '</div></section></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
if (!preg_match('~<!-- wp:post-template (\{.*?\}) -->(.*?)<!-- /wp:post-template -->~s', $template, $loop)) throw new RuntimeException('The placed cards must become a query loop: ' . $template);
$attrs = json_decode($loop[1], true);
$published = array_column($plan['pages'], null, 'source_path');
$checks = array(
    'three 193px columns fit the 640px box' => array('type' => 'grid', 'columnCount' => 3) === ($attrs['layout'] ?? null),
    'the drawn gap is kept' => '30px' === ($attrs['style']['spacing']['blockGap']['left'] ?? null),
    'the picture keeps its box shape' => str_contains($loop[2], '"aspectRatio":"193/144"') && !str_contains($loop[2], '"width":"193px"'),
    'the card and its picture take height from the flow, whatever the author positioned' => 1 === preg_match('/class="[^"]*\bitem\b[^"]*\bblocks-engine-listing-flow\b/', $loop[2]) && 1 === preg_match('/class="[^"]*\bmedia\b[^"]*\bblocks-engine-listing-flow\b/', $loop[2]),
    'the cut summary is the excerpt of any post' => str_contains($loop[2], '<!-- wp:post-excerpt ') && !str_contains($loop[2], 'Notes from'),
    'posts added later stay on the page' => str_contains($template, '"perPage":10'),
    'the container grows' => (bool) preg_match('/class="[^"]*\bgallery\b[^"]*\bblocks-engine-listing-flow\b/', $template),
    'the button follows its post' => 2 === preg_match_all('/"(?:text|url)":\{"source":"core\/post-meta"/', $loop[2])
        && in_array('/topics/trees/', $published['notes/wood/index.html']['metadata']['post_meta'] ?? array(), true)
        && in_array('Walks', $published['notes/river/index.html']['metadata']['post_meta'] ?? array(), true),
);
foreach ($checks as $name => $passed) if (!$passed) throw new RuntimeException($name . "\n" . $template . "\n" . json_encode(array_column($plan['pages'], 'metadata', 'source_path')));

// One wide card with its picture beside the text: the picture keeps its own shape, not the card's.
$wide = '<div class="link-wrapper"><div class="item" style="position:absolute;inset:0px auto auto 0px;overflow:hidden;width:940px;height:340px">'
    . '<div class="media" style="float:left;width:454px;height:340px"><a href="/notes/river/"><img src="/river.png" alt="River" style="width:454px;height:340px"></a></div>'
    . '<div class="info" style="float:left;width:480px"><h2><a href="/notes/river/">River</a></h2><p class="snippet">Notes from the river, written on the bank after a long wet morning of counting birds, drying boots and drawing</p></div></div></div>';
$files['tag/field-notes/index.html'] = '<head><style>.gallery .item{position:absolute}</style></head><main><h1>Field Notes</h1><section><div class="gallery" id="gallery" style="position:relative;width:940px;height:340px">' . $wide . '</div></section></main>';
$files['notes/wood/index.html'] = str_replace('<a rel="tag" href="/tag/field-notes/">Field Notes</a>', '', $files['notes/wood/index.html']);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
if (!str_contains($template, '"aspectRatio":"454/340"')) throw new RuntimeException('A picture beside the text keeps its own box shape: ' . $template);
// The text float copied the positioned card's outer height. Once the card
// grows in flow, that height must not push the row past the media and borders.
$files['tag/field-notes/index.html'] = str_replace(
    array('overflow:hidden;width:940px', 'float:left;width:454px;height:340px', 'float:left;width:480px'),
    array('overflow:hidden;box-sizing:border-box;border:2px solid #123456;width:940px', 'float:left;width:454px;height:336px', 'float:right;width:480px;height:340px'),
    $files['tag/field-notes/index.html'],
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
$themeFunctions = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'] ?? '';
if (!preg_match('/class="[^"]*\binfo\b[^"]*\bblocks-engine-listing-flow-height\b/', $template)
    || !preg_match('/<!-- wp:post-featured-image \{[^}]*"className":"[^"]*\bblocks-engine-listing-flow\b/', $template)
    || !str_contains($themeFunctions, '.is-layout-grid>.wp-block-post:has(.wp-block-post-featured-image.blocks-engine-listing-flow img) .blocks-engine-listing-flow-height:not(#be-i-0):not(#be-i-0){height:auto!important}')) {
    throw new RuntimeException('Only a row with its own rendered featured image can relinquish the text float height: ' . $template);
}

// A phone draws the same card with the picture above the text, so the capture
// keeps the phone's copy of the picture in the text column. The column stays
// as wide as the desktop drew it.
$gate = '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="desktop"]){display:none!important}</style>';
$columns = str_replace(
    array('<div class="info" style="float:left;width:480px">', '<div class="media"'),
    array('<div class="info" style="float:left;width:480px"><div class="phone" data-blocks-engine-capture-device-only="mobile"><a href="/notes/river/"><img src="/river.png" alt="River" style="width:320px;height:213px"></a></div>', '<div class="media" data-blocks-engine-capture-device-hide="mobile"'),
    $wide,
);
foreach (array('selected by document' => $gate, 'selected by viewport' => '') as $mode => $head) {
    $files['tag/field-notes/index.html'] = '<head>' . $head . '<style>.gallery .item{position:absolute}</style></head><main><h1>Field Notes</h1><section><div class="gallery" id="gallery" style="position:relative;width:940px;height:340px">' . $columns . '</div></section></main>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
    if (!str_contains($template, '<!-- wp:post-template ') || 1 !== preg_match('/class="([^"]*\binfo\b[^"]*)"/', $template, $info)) throw new RuntimeException("The card with a phone copy must become a query loop ({$mode}): " . $template);
    if (1 === preg_match('/\bblocks-engine-listing-flow(?![\w-])/', $info[1])) throw new RuntimeException("The text column beside the picture keeps its width ({$mode}): " . $template);
}
echo "listing-cards-placed-by-coordinates: passed\n";
