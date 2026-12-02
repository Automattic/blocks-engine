<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A category archive that lists one post, captured as desktop and mobile
// documents. Nothing outside the card links to the post, so every ancestor of
// the card up to the device document links only to that post. The card is
// still the post's teaser inside main: the query loop must not repeat the
// page's header, main, category menu and footer for each post.
$document = static function (string $title, string $main): string {
    $copy = static fn(string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-document-scope=""><div class="site"><header class="site-header"><a href="/">Example</a><nav><a href="/about/">About</a></nav></header><main class="site-main">' . $main . '</main><footer class="site-footer"><p>Example footer</p></footer></div></div>';
    return '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>' . $copy('desktop') . $copy('mobile') . '</body></html>';
};
$post = str_replace('<head>', '<head><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-29T11:11:39+00:00">', $document('Sample post | Example', '<article><h1>Sample post</h1><p>Sample post body.</p><a href="/category/news/">News</a></article>'));
$files = array(
    'site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}',
    'index.html' => $document('Example', '<h1>Home</h1><a href="/sample-post/">Sample post</a>'),
    'about/index.html' => $document('About | Example', '<h1>About</h1><p>About text.</p>'),
    'sample-post/index.html' => $post,
    'category/news/index.html' => $document('News | Example', '<nav class="category-menu"><a href="/blog/">All posts</a> <a href="/category/news/">News</a></nav><div class="post-list"><article class="post-card"><h2><a href="/sample-post/">Sample post</a></h2><p>Sample post summary.</p></article></div>'),
);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$archive = $templates['category-news'] ?? null;
if (!is_string($archive)) throw new RuntimeException('The single-post category archive gets its own template.');
if (!preg_match_all('/<!-- wp:post-template\b.*?<!-- \/wp:post-template -->/s', $archive, $loops) || array() === $loops[0]) throw new RuntimeException('The archive lists its post through a query loop.');
foreach ($loops[0] as $loop) {
    foreach (array('site-header', 'site-main', 'site-footer', 'category-menu', 'data-blocks-engine-capture-') as $chrome) {
        if (str_contains($loop, $chrome)) throw new RuntimeException('The query loop card repeats page chrome (' . $chrome . ') for each post.');
    }
    if (!str_contains($loop, 'post-card')) throw new RuntimeException('The query loop card is the captured post card.');
}
$headerReferenced = str_contains($archive, '"area":"header"') || str_contains($archive, 'site-header');
if (!$headerReferenced) throw new RuntimeException('The archive template keeps its header.');

echo "single-post-archive-card-stays-in-main: passed\n";
