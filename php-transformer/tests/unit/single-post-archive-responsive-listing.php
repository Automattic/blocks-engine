<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$document = static fn(string $title, string $main, string $meta = ''): string => '<!doctype html><html><head><title>' . $title . '</title>' . $meta . '</head><body><main>' . $main . '</main></body></html>';
$link = '<a href="/journal/sourdough/">Sourdough</a>';
$visibility = '<style>@media (max-width:600px){[data-blocks-engine-capture-device-hide~="mobile"]{display:none}}@media (min-width:601px){[data-blocks-engine-capture-device-only="mobile"]{display:none}}</style>';
$desktop = '<div id="feed" data-blocks-engine-capture-device-hide="mobile"><article class="wide-card"><div class="wide-card-content"><h2>' . $link . '</h2><p>A guide to naturally leavened loaves and maintaining a starter.</p></div><div class="wide-card-details"><p>From the bakery journal</p><p>A recipe to try this weekend</p><figure><img src="https://example-bakery.test/loaf.jpg" width="640" height="400" alt="A whole loaf on a cooling rack"><figcaption>Fresh from the oven</figcaption></figure><blockquote><p>Mix the dough in the evening, let it rise slowly overnight, and bake it on a hot stone in the morning.</p></blockquote></div></article></div>';
$mobileImage = '<a href="/journal/sourdough/"><img src="https://example-bakery.test/slice.jpg" srcset="https://example-bakery.test/slice.jpg 1x, https://example-bakery.test/slice-large.jpg 2x" width="320" height="200" alt="A slice of bread"></a>';
$mobile = '<div id="feed--data-blocks-engine-capture-mobile" data-blocks-engine-capture-device-only="mobile"><article class="narrow-card"><div class="photo-box">' . $mobileImage . '</div><h2>' . $link . '</h2></article></div>';
$files = array(
    'index.html' => $document('Bakery', '<h1>Bakery</h1>' . $link),
    'journal/sourdough/index.html' => $document('Sourdough', '<article><h1>Sourdough</h1><p>Start by mixing flour and water.</p><a href="/tag/bread/" rel="tag">Bread</a></article>', '<meta property="og:type" content="article"><meta property="article:published_time" content="2026-04-01T10:00:00+00:00">'),
    'tag/bread/index.html' => $document('Bread archive', '<h1>Bread</h1>' . $desktop . $mobile . '<aside>' . $link . '</aside>', $visibility),
);
$plan = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files)));
$archive = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-bread'] ?? '';
preg_match_all('~<!-- wp:post-template -->.*?<!-- /wp:post-template -->~s', $archive, $loops);
if (2 !== count($loops[0])) throw new RuntimeException('Both device copies of the single-post archive must use a live loop, without converting the sidebar link.');
foreach (array('wide-card', 'narrow-card') as $class) {
    $matches = array_filter($loops[0], static fn(string $loop): bool => str_contains($loop, $class) && str_contains($loop, '<!-- wp:post-title '));
    if (1 !== count($matches)) throw new RuntimeException('The device copy must render its own card with the current post title: ' . $class);
}

$narrowLoop = current(array_filter($loops[0], static fn(string $loop): bool => str_contains($loop, 'narrow-card')));
if (!preg_match('~<!-- wp:image (\{.*?\}) -->.*?<figure[^>]*>.*?<!-- /wp:image -->\s*<!-- wp:post-featured-image (\{.*?\}) /-->~s', $narrowLoop, $images)) {
    throw new RuntimeException('The responsive card must retain the captured image in its original box and provide a featured image for other posts.');
}
$captured = json_decode($images[1], true, 512, JSON_THROW_ON_ERROR)['metadata'];
$fallback = json_decode($images[2], true, 512, JSON_THROW_ON_ERROR)['metadata'];
$key = $captured['blocksEngineCapturedListingImage']['key'] ?? null;
$post = array_column($plan['pages'], null, 'source_path')['journal/sourdough/index.html'];
if (empty($captured['blocksEngineImageSelection']['srcset']) || !is_string($key)
    || array('key' => $key, 'captured' => true) !== $captured['blocksEngineCapturedListingImage']
    || array('key' => $key, 'captured' => false) !== ($fallback['blocksEngineCapturedListingImage'] ?? null)
    || '1' !== ($post['metadata']['post_meta'][$key] ?? null)) {
    throw new RuntimeException('Only the captured post should render its authored image family; other posts use the native featured image.');
}

// Exercise the generated render filter with a post template's current item,
// both with and without the capture marker on that post.
class WP_Block
{
    public array $context = array();
}
function add_filter(string $hook, callable $filter): void
{
    $GLOBALS['listingFilters'][$hook] = $filter;
}
function get_the_ID(): int
{
    return $GLOBALS['listingPost'];
}
function get_post_meta(int $id, string $key, bool $single): string
{
    return $GLOBALS['listingPostMeta'][$id][$key] ?? '';
}
$bootstrap = array_column($plan['writes'], 'payload', 'target_path')['functions.php']['data'];
$pattern = <<<'REGEX'
~^add_filter\( 'render_block', static function \( string \$html, array \$block, WP_Block \$instance \): string \{\n    \$metadata = [^\n]+\n    \$capture = [^\n]*blocksEngineCapturedListingImage[^\n]*\n.*?^\}, 10, 3 \);~ms
REGEX;
if (!preg_match($pattern, $bootstrap, $filter)) {
    throw new RuntimeException('The theme must install the listing image render filter.');
}
eval($filter[0]);
$listingPostMeta = array(1 => $post['metadata']['post_meta']);
$render = $listingFilters['render_block'];
foreach (array(1, 2) as $listingPost) {
    $image = $render('captured', array('attrs' => array('metadata' => $captured)), new WP_Block());
    $featured = $render('featured', array('attrs' => array('metadata' => $fallback)), new WP_Block());
    if (($image . $featured) !== (1 === $listingPost ? 'captured' : 'featured')) {
        throw new RuntimeException('Each post renders exactly one image, using the capture only for its owner.');
    }
}

// A single card can also contain both device renditions, rather than two
// separate lists. Its linked mobile crop must not use the featured attachment.
$widePhoto = '<div data-blocks-engine-capture-device-hide="mobile"><img src="https://example-bakery.test/loaf.jpg" loading="eager" width="640" height="400" alt="A whole loaf"></div>';
$narrowPhoto = '<div data-blocks-engine-capture-device-only="mobile">' . $mobileImage . '</div>';
$files['tag/bread/index.html'] = $document('Bread archive', '<h1>Bread</h1><article class="paired-card">' . $widePhoto . $narrowPhoto . '<h2>' . $link . '</h2></article>', $visibility);
$paired = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files)));
$archive = array_column($paired['templates'], 'canonical_block_markup', 'slug')['tag-bread'] ?? '';
$pairedPost = array_column($paired['pages'], null, 'source_path')['journal/sourdough/index.html'];
if (!preg_match('~<!-- wp:post-featured-image (\{[^\n]*?\}) /-->~s', $archive, $image)
    || 1 !== substr_count($archive, '<!-- wp:post-featured-image ')
    || 1 !== substr_count($archive, '<!-- wp:image ')
    || !str_contains($archive, 'example-bakery.test/loaf.jpg')) {
    throw new RuntimeException('An inline device crop must keep a single native featured-image box and leave the other rendition alone.');
}
$attrs = json_decode($image[1], true, 512, JSON_THROW_ON_ERROR);
$selection = $attrs['metadata']['blocksEngineListingImageSelection'] ?? array();
$key = $selection['key'] ?? null;
if (!is_string($key) || '1' !== ($pairedPost['metadata']['post_meta'][$key] ?? null)
    || 'https://example-bakery.test/slice.jpg' !== ($selection['src'] ?? null)
    || !str_contains($selection['srcset'] ?? '', 'slice-large.jpg 2x')) {
    throw new RuntimeException('The native thumbnail must carry the captured post’s responsive candidates.');
}

class WP_HTML_Tag_Processor
{
    private ?DOMElement $image;
    private DOMDocument $document;
    public function __construct(string $html)
    {
        $this->document = new DOMDocument();
        @$this->document->loadHTML($html);
        $this->image = $this->document->getElementsByTagName('img')->item(0);
    }
    public function next_tag(string $tag): bool { return 'IMG' === $tag && null !== $this->image; }
    public function set_attribute(string $name, string $value): void { $this->image->setAttribute($name, $value); }
    public function remove_attribute(string $name): void { $this->image->removeAttribute($name); }
    public function get_updated_html(): string { return $this->document->saveHTML($this->document->getElementsByTagName('figure')->item(0)); }
}
$bootstrap = array_column($paired['writes'], 'payload', 'target_path')['functions.php']['data'];
if (!preg_match("~^add_filter\\( 'render_block_core/post-featured-image', .*?^\\}, 10, 3 \\);~ms", $bootstrap, $filter)) {
    throw new RuntimeException('The theme must install the native thumbnail render filter.');
}
eval($filter[0]);
$render = $listingFilters['render_block_core/post-featured-image'];
$listingPostMeta = array(1 => $pairedPost['metadata']['post_meta']);
$listingPost = 2;
$html = '<figure class="wp-block-post-featured-image"><a href="/journal/sourdough/"><img src="attachment.jpg" srcset="thumb.jpg 320w" sizes="100vw" style="object-fit:cover"></a></figure>';
$instance = new WP_Block();
$instance->context['postId'] = 1;
$expected = str_replace(array('attachment.jpg', 'thumb.jpg 320w', ' sizes="100vw"'), array($selection['src'], $selection['srcset'], ''), $html);
if ($expected !== $render($html, array('attrs' => $attrs), $instance)
    || $html !== $render($html, array('attrs' => $attrs), new WP_Block())) {
    throw new RuntimeException('Only the matching post may swap the image sources, without changing the native box or link.');
}

// Two tags can have the same card and candidate set but capture a different
// thumbnail rendition in the native featured-image block.
$files['journal/sourdough/index.html'] = str_replace('</article>', '<a href="/tag/recipes/" rel="tag">Recipes</a></article>', $files['journal/sourdough/index.html']);
$otherPhoto = str_replace('src="https://example-bakery.test/slice.jpg"', 'src="https://example-bakery.test/slice-large.jpg"', $narrowPhoto);
$files['tag/recipes/index.html'] = $document('Recipes archive', '<h1>Recipes</h1><article class="paired-card">' . $widePhoto . $otherPhoto . '<h2>' . $link . '</h2></article>', $visibility);
$shared = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files)));
$templates = array_column($shared['templates'], null, 'slug');
$donor = $templates['tag']['shared_tag_archives'][0]['slug'] ?? null;
if (!in_array($donor, array('bread', 'recipes'), true) || count($templates['tag']['shared_tag_archives']) !== 1) {
    throw new RuntimeException('Two responsive archives that differ only in their sampled native thumbnail must provide a tag fallback without merging their overrides.');
}
foreach (array('bread' => 'slice.jpg', 'recipes' => 'slice-large.jpg') as $slug => $src) {
    $markup = $templates[$donor === $slug ? 'tag' : 'tag-' . $slug]['canonical_block_markup'] ?? '';
    if (!preg_match('~<!-- wp:post-featured-image (\{[^\n]*?\}) /-->~', $markup, $image)
        || 'https://example-bakery.test/' . $src !== (json_decode($image[1], true, 512, JSON_THROW_ON_ERROR)['metadata']['blocksEngineListingImageSelection']['src'] ?? null)) {
        throw new RuntimeException('Selecting a representative must preserve each captured thumbnail rendition.');
    }
}
WordPressSitePlan::assertValid($shared);

echo "single-post-archive-responsive-listing: passed\n";
