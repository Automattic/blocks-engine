<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

// A plain <img src> decodes that one file at every width. Once materialized as
// an attachment, core's content filter would offer the attachment's generated
// renditions as srcset, and a narrow viewport would decode resized bytes the
// source never served (#6263). The theme runtime keeps the single src for an
// image the importer lowered, leaves its block markup untouched, and leaves
// core srcset in place for images it did not lower.
$fail = static function (string $message): void {
    fwrite(STDERR, "FAIL: $message\n");
    exit(1);
};

$result = (new HtmlTransformer())->transform('<img src="portrait.jpg" alt="Portrait">')->toArray();
$markup = (string) $result['serialized_blocks'];
if (str_contains($markup, 'blocksEngineImageSelection')) {
    $fail('a plain image carries no selection metadata: ' . $markup);
}
$bootstrap = static function (string $html): string {
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'portrait.jpg' => 'jpeg')))->toArray();
    foreach ($compiled['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write) if ('functions.php' === $write['target_path']) return (string) $write['payload']['data'];
    return '';
};
if (!str_contains($bootstrap('<main><img src="portrait.jpg" alt="Portrait"></main>'), ThemeBootstrap::SINGLE_SOURCE_IMAGE_RUNTIME)) {
    $fail('the theme bootstrap must ship the single-source image runtime for a lowered image');
}
if (str_contains($bootstrap('<main><p>Text</p></main>'), ThemeBootstrap::SINGLE_SOURCE_IMAGE_RUNTIME)) {
    $fail('a site without lowered images ships no single-source image runtime');
}

// Run the shipped runtime with minimal WordPress stand-ins.
class WP_HTML_Tag_Processor
{
    private ?DOMElement $tag = null;
    private DOMDocument $dom;
    private int $cursor = -1;
    public function __construct(string $html) { $this->dom = new DOMDocument(); @$this->dom->loadHTML('<body>' . $html . '</body>'); }
    public function next_tag(string $name): bool
    {
        $all = iterator_to_array($this->dom->getElementsByTagName('*'));
        for ($i = $this->cursor + 1; $i < count($all); ++$i) {
            if (strtolower($name) === strtolower($all[$i]->nodeName)) { $this->cursor = $i; $this->tag = $all[$i]; return true; }
        }
        return false;
    }
    public function has_class(string $class): bool { return in_array($class, preg_split('/\s+/', (string) $this->tag?->getAttribute('class')) ?: array(), true); }
    public function get_attribute(string $name): ?string { return $this->tag?->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
}
function add_filter(string $name, callable $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['singleSourceFilters'][$name] = $callback; }
eval(ThemeBootstrap::SINGLE_SOURCE_IMAGE_RUNTIME);
$render = $GLOBALS['singleSourceFilters']['render_block_core/image'] ?? null;
$srcset = $GLOBALS['singleSourceFilters']['wp_img_tag_add_srcset_and_sizes_attr'] ?? null;
if (!is_callable($render) || !is_callable($srcset)) {
    $fail('the runtime must filter both the image render and core srcset addition');
}

// The importer binds the block to the attachment it materialized.
$url = 'https://example.test/wp-content/uploads/portrait.jpg';
$block = $result['blocks'][0];
$rendered = str_replace('src="portrait.jpg"', 'src="' . $url . '" class="wp-image-7"', (string) $block['innerHTML']);
if ($rendered !== $render($rendered, $block)) {
    $fail('the runtime leaves the rendered image markup unchanged');
}
if (false !== $srcset(true, '<img src="' . $url . '" alt="Portrait" class="wp-image-7" width="1100" height="1100"/>', 'the_content', 7)) {
    $fail('core must not add attachment renditions as srcset to a lowered single-source image');
}

// An image the importer did not lower (a block added in the editor) keeps core srcset.
$other = 'https://example.test/wp-content/uploads/other.jpg';
$render('<figure class="wp-block-image"><img src="' . $other . '" class="wp-image-8"/></figure>', array('blockName' => 'core/image', 'attrs' => array()));
if (true !== $srcset(true, '<img src="' . $other . '" class="wp-image-8"/>', 'the_content', 8)) {
    $fail('an image the importer did not lower keeps core srcset');
}
// An authored srcset family is selected by its own renderer, not declined here.
$family = 'https://example.test/wp-content/uploads/family.jpg';
$render('<figure class="wp-block-image blocks-engine-image"><img src="' . $family . '" class="wp-image-9"/></figure>', array('blockName' => 'core/image', 'attrs' => array('metadata' => array('blocksEngineImageSelection' => array('src' => $family, 'srcset' => $family . ' 1x')))));
if (true !== $srcset(true, '<img src="' . $family . '" class="wp-image-9"/>', 'the_content', 9)) {
    $fail('an authored srcset family is left to its selection renderer');
}
// Authored loading hints ride in the same metadata, but the image still has one file.
foreach (array('fetchpriority="high"', 'loading="lazy"') as $index => $hint) {
    $hinted = (new HtmlTransformer())->transform('<img src="hinted.jpg" alt="Hinted" ' . $hint . '>')->toArray()['blocks'][0];
    $hintedUrl = 'https://example.test/wp-content/uploads/hinted-' . $index . '.jpg';
    $hinted['attrs']['metadata']['blocksEngineImageSelection']['src'] = $hintedUrl;
    $render(str_replace('src="hinted.jpg"', 'src="' . $hintedUrl . '"', (string) $hinted['innerHTML']), $hinted);
    if (false !== $srcset(true, '<img src="' . $hintedUrl . '"/>', 'the_content', 10)) {
        $fail('a single-source image with ' . $hint . ' must not gain attachment renditions');
    }
    // The owner replaced the image: the new attachment's own renditions apply.
    $replaced = 'https://example.test/wp-content/uploads/replaced-' . $index . '.jpg';
    $render(str_replace('src="hinted.jpg"', 'src="' . $replaced . '"', (string) $hinted['innerHTML']), $hinted);
    if (true !== $srcset(true, '<img src="' . $replaced . '"/>', 'the_content', 11)) {
        $fail('a replaced image keeps core srcset');
    }
}
// A family sized from its observed widths replays no candidates of its own, so core's stay.
$observed = 'https://example.test/wp-content/uploads/observed.jpg';
$render('<figure class="wp-block-image blocks-engine-image"><img src="' . $observed . '"/></figure>', array('blockName' => 'core/image', 'attrs' => array('metadata' => array('blocksEngineImageSelection' => array('src' => $observed, 'loading' => 'lazy', 'generatedCandidates' => true)))));
if (true !== $srcset(true, '<img src="' . $observed . '"/>', 'the_content', 12)) {
    $fail('an observed family keeps core srcset');
}
// A picture names a file per device and its image names one of its own: each
// device has exactly the file the source states, also where no source matches.
foreach (array(
    'captured device files' => '<picture data-blocks-engine-capture-device-sources="" style="display:contents"><source media="(max-width:320px)" srcset="small.jpg"><img src="wide.jpg" alt="Wide" fetchpriority="high"></picture>',
    'captured device files without a hint' => '<picture data-blocks-engine-capture-device-sources="" style="display:contents"><source media="(max-width:320px)" srcset="small.jpg"><img src="wide.jpg" alt="Wide"></picture>',
    'an authored picture' => '<picture><source media="(max-width:320px)" srcset="small.jpg"><img src="wide.jpg" alt="Wide"></picture>',
) as $name => $html) {
    $wide = (new HtmlTransformer())->transform($html)->toArray()['blocks'][0];
    $selection = $wide['attrs']['metadata']['blocksEngineImageSelection'] ?? array();
    if ('core/image' !== $wide['blockName'] || 'small.jpg' !== ($selection['sources'][0]['srcset'] ?? null) || isset($selection['srcset'])) {
        $fail($name . ' must lower to an Image block that records its sources: ' . json_encode($wide));
    }
    $key = md5($name);
    $wideUrl = 'https://example.test/wp-content/uploads/wide-' . $key . '.jpg';
    $wide['attrs']['metadata']['blocksEngineImageSelection']['src'] = $wideUrl;
    $render(str_replace('src="wide.jpg"', 'src="' . $wideUrl . '"', (string) $wide['innerHTML']), $wide);
    if (false !== $srcset(true, '<img src="' . $wideUrl . '"/>', 'the_content', 13)) {
        $fail($name . ': the image must not gain attachment renditions');
    }
    $replaced = 'https://example.test/wp-content/uploads/new-' . $key . '.jpg';
    $render(str_replace('src="wide.jpg"', 'src="' . $replaced . '"', (string) $wide['innerHTML']), $wide);
    if (true !== $srcset(true, '<img src="' . $replaced . '"/>', 'the_content', 14)) {
        $fail($name . ': a replaced image keeps core srcset');
    }
}
// A CSS background became a cover: it was one file at every width as well.
$hero = '<main><section class="hero" style="background:url(wall.jpg) center bottom/cover;min-height:600px"><h1>Hello</h1><p>Text</p></section></main>';
$cover = (new HtmlTransformer())->transform($hero)->toArray()['blocks'][0];
while ('core/cover' !== $cover['blockName'] && array() !== ($cover['innerBlocks'] ?? array())) $cover = $cover['innerBlocks'][0];
$renderCover = $GLOBALS['singleSourceFilters']['render_block_core/cover'] ?? null;
if ('core/cover' !== $cover['blockName'] || !is_callable($renderCover)) $fail('the hero must become a cover with a runtime of its own: ' . json_encode($cover));
if (!str_contains($bootstrap($hero), "'render_block_core/cover'")) $fail('a site with a cover but no image must ship the runtime');
$wall = 'https://example.test/wp-content/uploads/wall.jpg';
$cover['attrs']['metadata']['blocksEngineCoverFile']['src'] = $cover['attrs']['url'] = $wall;
$renderCover('<div></div>', $cover);
if (false !== $srcset(true, '<img src="' . $wall . '"/>', 'the_content', 15)) $fail('a cover must not show a smaller rendition of its background');
$cover['attrs']['url'] = 'https://example.test/wp-content/uploads/new-wall.jpg';
$renderCover('<div></div>', $cover);
if (true !== $srcset(true, '<img src="' . $cover['attrs']['url'] . '"/>', 'the_content', 16)) $fail('a cover with a new picture keeps core srcset');
echo "Single-source image srcset passed\n";
