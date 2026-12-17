<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$files = array('index.html' => '<main><h1>Field journal</h1></main>');
$cards = '';
foreach (array('river', 'wood') as $slug) {
    $title = ucfirst($slug);
    $href = '/notes/' . $slug . '/';
    $body = 'Notes from the ' . $slug . '.';
    $share = '<div class="post-share-buttons"><div class="sharing" data-title="' . $title . '">'
        . '<button class="sharing-button" id="show-' . $slug . '" aria-controls="options-' . $slug . '">Share</button>'
        . '<div class="share-buttons-container"><ul class="share-buttons" id="options-' . $slug . '"><li>Get link</li><li>Email</li></ul></div></div></div>';
    $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2><div>' . $share . '<p>' . $body . '</p></div></article>';
    $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="' . $body . '"></head><body><main><h1>' . $title . '</h1>' . $share . '<p>' . $body . '</p><p>Additional survey findings.</p><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
}
$files['tag/field-notes/index.html'] = '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
if (!str_contains($template, '"inherit":true') || !str_contains($template, '<!-- wp:details ') || !str_contains($template, 'Get link') || !str_contains($template, 'Email') || str_contains($template, '<!-- wp:post-content') || str_contains($template, 'options-river') || str_contains($template, 'options-wood')) {
    throw new RuntimeException('The query must keep its own ID-free share disclosure, not render the single post’s menu or body.');
}
echo "listing-card-share-menu: passed\n";
