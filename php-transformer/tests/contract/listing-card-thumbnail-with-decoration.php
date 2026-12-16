<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A decorative image in a card is not a second thumbnail candidate.
foreach (array(true, false) as $optional) {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $files = array('index.html' => '<main><h1>Field journal</h1></main>', 'icon.png' => $png, 'river.png' => $png, 'wood.png' => $png);
    $cards = '';
    foreach (array('river', 'wood') as $slug) {
        $href = '/notes/' . $slug . '/';
        $title = ucfirst($slug);
        $snippet = 'Notes from the ' . $slug . '.';
        $showImage = !$optional || 'wood' === $slug;
        $image = $showImage ? '<div class="thumb"><img src="/' . $slug . '.png" srcset="/' . $slug . '.png 320w, /' . $slug . '.png 640w" sizes="50vw" alt="' . $title . '"></div>' : '';
        $cards .= '<article><h2><a href="' . $href . '">' . $title . '</a></h2><img class="edition-icon" src="/icon.png" alt="">' . $image . '<p>' . $snippet . '</p></article>';
        $files[ltrim($href, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-02T12:00:00Z"><meta name="description" content="' . $snippet . '"></head><body><main><p>' . $snippet . '</p><aside><p>Field journal edition</p></aside><a rel="tag" href="/tag/field-notes/">Field Notes</a></main></body></html>';
    }
    $files['tag/field-notes/index.html'] = '<main><h1>Field Notes</h1><section>' . $cards . '</section><aside><p>Field journal edition</p></aside></main>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
    if (!preg_match('~<!-- wp:post-template -->(.*?)<!-- /wp:post-template -->~s', $template, $match)
        || !str_contains($template, '"inherit":true') || !str_contains($match[1], 'edition-icon')
        || !str_contains($match[1], 'wp:post-excerpt') || 1 !== substr_count($match[1], 'wp:post-featured-image')
        || str_contains($match[1], 'wp:post-content') || str_contains($match[1], 'Field journal edition')
        || $optional !== str_contains($match[1], 'blocksEngineOptionalListingField')) {
        throw new RuntimeException('Bind the thumbnail and snippet without replaying the post or losing the decorative icon. Optional: ' . (int) $optional);
    }
}
echo "listing-card-thumbnail-with-decoration: passed\n";
