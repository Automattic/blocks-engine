<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

require_once dirname(__DIR__) . '/fixtures/captured-components.php';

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

// A button that opens the page's category dialog sits beside the only card.
// The dialog finds it by id, so it must keep that id and not join the loop.
$panel = '<div role="dialog" aria-modal="true" style="display:block"><ul><li><a href="/blog/">All posts</a></li><li><a href="/category/news/">News</a></li></ul></div>';
$state = array('status' => 'captured', 'trigger' => array('selector' => '#choose', 'tag' => 'button', 'label' => 'Choose category', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > div:nth-of-type(2)', 'tag' => 'div', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false));
$plain = static fn(string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><header class="site-header"><a href="/">Example</a></header><main class="site-main">' . $main . '</main><footer class="site-footer"><p>Example footer</p></footer></body></html>';
$files = array(
    'index.html' => $plain('Example', '<h1>Home</h1><a href="/sample-post/">Sample post</a>'),
    'sample-post/index.html' => str_replace('<head>', '<head><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-29T11:11:39+00:00">', $plain('Sample post | Example', '<article><h1>Sample post</h1><p>Sample post body.</p><a href="/category/news/">News</a></article>')),
    'category/news/index.html' => $plain('News | Example', '<div class="listing"><button id="choose" type="button">Choose category</button><div class="post-list"><article class="post-card"><h2><a href="/sample-post/">Sample post</a></h2><p>Sample post summary.</p></article></div></div>'),
);
$routes = array();
foreach (array_keys($files) as $path) $routes[] = array('url' => 'https://example.test/' . substr($path, 0, -strlen('index.html')), 'path' => $path);
$files['capture-receipt.json'] = json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes), JSON_UNESCAPED_SLASHES);
$files['interaction-states.json'] = json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/category/news/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$archive = array_column($plan['templates'], 'canonical_block_markup', 'slug')['category-news'] ?? '';
if (!str_contains($archive, '"data-blocks-engine-triggers":"choose"')) throw new RuntimeException('The archive keeps its category dialog.');
if (!str_contains($archive, 'id="choose"')) throw new RuntimeException('The button that opens the category dialog keeps the id the dialog binds.');
if (preg_match('/<!-- wp:post-template\b.*?Choose category.*?<!-- \/wp:post-template -->/s', $archive)) throw new RuntimeException('The query loop repeats the category button for each post.');

// The post's own menu button stands among the links to the post, or in a row
// with the post's date. It repeats with the post, so the archive still becomes
// a loop that lists new posts.
foreach (array(
    'among the links' => '<h2><a href="/sample-post/">Sample post</a></h2><button id="choose" type="button">More actions</button><p>Sample post summary text.</p><a href="/sample-post/">Read more</a>',
    'beside the date' => '<div class="title"><h2><a href="/sample-post/">Sample post</a></h2></div><div class="meta"><p>May 29, 2026</p><button id="choose" type="button">More actions</button></div>',
) as $place => $card) {
    $own = $files;
    $own['category/news/index.html'] = $plain('News | Example', '<div class="listing"><div class="post-list"><article class="post-card">' . $card . '</article></div></div>');
    $own['interaction-states.json'] = str_replace('Choose category', 'More actions', $own['interaction-states.json']);
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $own))->toArray());
    $archive = array_column($plan['templates'], 'canonical_block_markup', 'slug')['category-news'] ?? '';
    if (!str_contains($archive, '"data-blocks-engine-triggers":"choose"')) throw new RuntimeException("The archive keeps the menu of its post ($place).");
    if (!preg_match('/<!-- wp:post-template\b.*?More actions.*?<!-- \/wp:post-template -->/s', $archive)) throw new RuntimeException("An archive whose post has its own menu button lists new posts ($place).");
}

echo "single-post-archive-card-stays-in-main: passed\n";
