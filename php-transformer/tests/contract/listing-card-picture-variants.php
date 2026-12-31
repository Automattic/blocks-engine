<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Each post's picture is the background of an empty box, by a class of its
// own. A post without one has other card classes, and one picture is broken.
$check = static function (bool $ok, string $message, mixed $actual = null): void {
    if (!$ok) throw new RuntimeException($message . (null === $actual ? '' : "\n" . (is_string($actual) ? $actual : var_export($actual, true))));
};
$posts = array(
    'oak' => array('Oak', 'trees', 11, '/media/oak.png', 0), 'elm' => array('Elm', 'trees', 12, null, 0), 'ash' => array('Ash', 'trees', 13, '/media/ash.png', 2), 'fir' => array('Fir', 'trees', 14, 'about:blank#source-failed', 0),
    'pike' => array('Pike', 'fish', 21, '/media/pike.png', 0), 'carp' => array('Carp', 'fish', 22, null, 0), 'eel' => array('Eel', 'fish', 23, '/media/eel.png', 0),
);
$day = 28;
$css = '.card{width:300px;background:#eee}.box{height:120px;background-color:#ccd}.none .title{margin-top:-60px}.thumb{height:120px;background-size:cover}.labels a{color:#a00}.comments a{color:#0a0}.snippet{display:block;height:48px}';
$cards = $files = array();
foreach ($posts as $slug => [$title, $label, $number, $picture, $comments]) {
    if (null !== $picture) $css .= ".thumb-$number{background-image:url($picture)}";
    if (str_starts_with((string) $picture, '/')) $files[ltrim($picture, '/')] = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==') . $slug;
    $row = '<span class="term"><a href="/tag/' . $label . '/" rel="tag">' . ucfirst($label) . '</a></span>';
    $date = sprintf('2026-05-%02d', $day--);
    $cards[$label][] = '<article class="item"><div class="card post-' . $number . ' ' . (null === $picture ? 'none' : 'pictured') . '"><div class="box"><div class="thumb thumb-' . $number . '"></div></div><div class="copy"><h3 class="title"><a href="/notes/' . $slug . '/"><span class="snippet">' . $title . '</span></a></h3>'
        . '<p class="labels"><span class="more" style="display:none" aria-hidden="true"><a href="/notes/' . $slug . '/">+0</a></span>' . $row . '</p>'
        . '<p class="comments"><a href="/notes/' . $slug . '/#comments"><b>' . $comments . '</b></a></p></div></div></article>';
    $files["notes/$slug/index.html"] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . 'T12:00:00Z"></head><body><main><h1>' . $title . '</h1><img src="/media/icon.png" alt=""><p>All about the ' . $slug . ' this year.</p><p class="labels">' . $row . '</p></main></body></html>';
}
foreach ($cards as $label => $list) {
    // One archive's pager leads back to itself; the other archive's is empty.
    $pager = 'trees' === $label ? '<a href="/tag/trees/">Older notes</a>' : '';
    $files["tag/$label/index.html"] = '<html><head><title>' . ucfirst($label) . '</title><style>' . $css . '</style></head><body><main><p class="filter">Notes labelled <span class="term-name">' . ucfirst($label) . '</span></p><section class="list">' . implode('', $list) . '</section><div class="pager">' . $pager . '</div></main></body></html>';
}
$files['media/icon.png'] = $files['media/oak.png'] . 'icon';
$files['index.html'] = '<html><head><title>Field notes</title></head><body><main><h1>Field notes</h1></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$declined = array_column(array_filter($plan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_listing_query_declined' === $row['code']), 'reason_code', 'source_path');
$check(array() === $declined, 'Posts with, without and with a broken picture share one card.', $declined);

$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$tag = preg_replace_callback('/<!-- wp:template-part \{"slug":"([^"]+)".*?\/-->/', static fn(array $match): string => $parts[$match[1]] ?? '', $templates['tag'] ?? '');
$check(1 === substr_count($tag, '"inherit":true'), 'A new tag gets the design of the imported tag archives.', array_keys($templates));
$check(!str_contains($tag, 'Older notes'), 'A new tag does not get the pager of one archive.', $tag);
$check(1 === substr_count($tag, '<!-- wp:post-featured-image ') && 1 === substr_count($tag, '<!-- wp:post-terms '), 'The card shows each post\'s own picture and tags.', $tag);
$check(!preg_match('/(?:post|thumb)-\d\d|(?:Trees|Fish)<|href="\/notes\//', $tag), 'The card names no single post, tag or picture.', $tag);
$check(str_contains($tag, 'href="#blocks-engine-archive-post-comments"'), 'The comment link follows the listed post.', $tag);

$check(1 === preg_match('/"blocksEngineTitleWrappers":\["\\\\u003c(mark|span) class=\\\\u0022snippet/', $tag), 'The title keeps the box the source set around its text.', $tag);

preg_match_all('/"blocksEngineWithoutPicture":\{"class":"([^"]*)"/', $tag, $boxes);
$classes = implode(' ', $boxes[1]);
$check(str_contains($classes, 'none') && !str_contains($classes, 'pictured') && !preg_match('/post-\d/', $classes), 'A post without a picture gets the classes of the cards without one.', $boxes[1]);
$meta = array_map(static fn(array $page): array => $page['metadata']['post_meta'] ?? array(), array_column($plan['pages'], null, 'slug'));
$check(array('fir') === array_keys(array_filter($meta, static fn(array $fields): bool => 'missing' === ($fields['blocks_engine_listing_picture'] ?? null))), 'Only the post whose picture is broken keeps the pictured card.', $meta);
$check('2' === ($meta['ash']['blocks_engine_listing_comments'] ?? null) && !isset($meta['oak']['blocks_engine_listing_comments']), 'A captured comment count stays with its post.', $meta);
$images = array_filter(array_map(static fn(array $page): string => basename($page['metadata']['featured_image']['target_path'] ?? ''), array_column($plan['pages'], null, 'slug')));
ksort($images);
$check(array('ash' => 'ash.png', 'eel' => 'eel.png', 'oak' => 'oak.png', 'pike' => 'pike.png') === $images, 'Each post gets the picture its card showed, not one from its page.', $images);
echo "listing-card-picture-variants: passed\n";
