<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$files = array('index.html' => '<main><h1>Field journal</h1></main>');
$cards = '';
foreach (array('river' => '', 'wood' => '<div class="thumb"><img src="/media/wood.png" srcset="/media/wood.png 320w, /media/wood.png 640w" sizes="50vw" alt="Woodland"></div>') as $slug => $image) {
    $href = '/notes/' . $slug . '/';
    $cards .= '<article><h2><a href="' . $href . '">' . ucfirst($slug) . '</a></h2><div class="teaser">' . $image . '<div class="copy"><p>Notes from the ' . $slug . '.</p></div></div></article>';
    $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . ucfirst($slug) . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="Notes from the ' . $slug . '."></head><body><main><p>Read the field journal.</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
}
$files['tag/field-notes/index.html'] = '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$files['media/wood.png'] = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
$posts = array_column($plan['pages'], null, 'source_path');
if (!str_contains($template, '"inherit":true') || 1 !== substr_count($template, '<!-- wp:post-featured-image ') || str_contains($template, '/responsive-media ')) throw new RuntimeException('The optional thumbnail must render as a featured-image slot: ' . $template);
if (isset($posts['notes/river/index.html']['metadata']['featured_image']) || 'Woodland' !== ($posts['notes/wood/index.html']['metadata']['featured_image']['alt'] ?? null)) throw new RuntimeException('Only the card that supplied a thumbnail owns its featured image.');
if (!preg_match('/"blocksEngineOptionalListingField":"([^"]+)"/', $template, $field)
    || '0' !== ($posts['notes/river/index.html']['metadata']['post_meta'][$field[1]] ?? null)
    || '1' !== ($posts['notes/wood/index.html']['metadata']['post_meta'][$field[1]] ?? null)) {
    throw new RuntimeException('Omit the entire thumbnail box when the card did not show one, independently of the post’s featured image.');
}
echo "listing-card-optional-media: passed\n";
