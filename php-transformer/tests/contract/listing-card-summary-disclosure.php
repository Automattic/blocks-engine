<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$files = array('index.html' => '<main><h1>Field journal</h1></main>');
$cards = '';
$snippets = array();
foreach (array('river', 'wood') as $slug) {
    $href = '/notes/' . $slug . '/';
    $title = ucfirst($slug);
    $intro = 'Our survey of the ' . $slug . ' began early in the morning so that we could count birds before the weather changed.';
    $detail = 'We recorded twenty observations before noon and went back the next day.';
    $snippets[$slug] = 'river' === $slug ? 'A short note from the river.' : $intro . ' Survey details ' . substr($detail, 0, 39) . '…';
    $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2><div class="teaser">' . $snippets[$slug] . '</div></article>';
    $description = 'river' === $slug ? $snippets[$slug] : 'Woodland survey results.';
    $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="' . $description . '"></head><body><main><h1>' . $title . '</h1><p>' . $intro . '</p><details><summary>Survey details</summary><p>' . $detail . '</p></details><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
}
$files['tag/field-notes/index.html'] = '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
if (!str_contains($template, '"inherit":true') || !str_contains($template, '<!-- wp:post-excerpt ') || str_contains($template, '<!-- wp:post-content')) throw new RuntimeException('The mixed descriptions and disclosure snippets must bind as excerpts, not post bodies.');
$posts = array_column($plan['pages'], null, 'source_path');
foreach ($snippets as $slug => $excerpt) {
    if ($excerpt !== ($posts['notes/' . $slug . '/index.html']['metadata']['excerpt'] ?? null)) throw new RuntimeException('The post must keep its captured excerpt: ' . $slug);
}
echo "listing-card-summary-disclosure: passed\n";
