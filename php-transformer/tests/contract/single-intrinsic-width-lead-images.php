<?php
declare(strict_types=1);

// Lead images of one post design that differ only in their own pixel width
// share `single` and its one featured image slot, and each renders at the
// width it has in its source (#9302).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\IntrinsicFeaturedImage;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, string $context = ''): void {
    if (!$condition) throw new RuntimeException($message . ('' === $context ? '' : "\n" . $context));
};
$png = static function (int $width, int $height): string {
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\x60", $width), $height))) . $chunk('IEND', '');
};
/** @param array<string,int> $widths Post slug => stated image width. */
$site = static function (array $widths, string $css, int $density = 1) use ($png): array {
    $files = array('index.html' => '<html><head><title>Journal</title></head><body><p>Journal home</p></body></html>');
    $day = 0;
    foreach ($widths as $slug => $width) {
        $date = '2024-03-0' . ++$day;
        $files[$slug . '.html'] = '<html><head><style>.lead-media{width:100%;text-align:center}' . $css . '</style><title>' . $slug . ' story</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . '"></head><body><main><article><h1>' . $slug . ' story</h1><div class="entry-meta"><time datetime="' . $date . '">March ' . $day . ', 2024</time></div>'
            . '<div class="lead-media"><img class="hero" src="/media/' . $slug . '.png" width="' . $width . '" height="392" alt="' . $slug . '"></div>'
            . '<div class="entry-content"><p>Opening for ' . $slug . '.</p><h2>About ' . $slug . '</h2><p>Closing for ' . $slug . '.</p></div><aside><h2>Contact us</h2><p>Write to the editors.</p></aside></article></main></body></html>';
        $files['media/' . $slug . '.png'] = $png($width * $density, 392 * $density);
    }
    return $files;
};
$plan = static fn(array $files): array => (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$single = static fn(array $plan): string => array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
$markup = static fn(array $plan): string => implode("\n", array_column(array_merge($plan['templates'], $plan['pages']), 'canonical_block_markup'));

$widths = array('first' => 894, 'second' => 800, 'third' => 818);
$assertShared = static function (array $plan, string $case) use ($assert, $single, $widths): void {
    $assert(1 === substr_count($single($plan), '<!-- wp:post-featured-image '), $case . ': single has one featured image', $single($plan));
    $assert(1 === preg_match('/<!-- wp:post-featured-image (\{.*?\}) \/-->/', $single($plan), $slot) && !isset(json_decode($slot[1], true)['width']), $case . ': the shared slot pins no post\'s width', $single($plan));
    $posts = array_column($plan['pages'], null, 'source_path');
    foreach (array_keys($widths) as $slug) {
        $post = $posts[$slug . '.html'];
        $assert('single' === $post['route_template'], $case . ': ' . $slug . ' uses single');
        $assert(1 !== preg_match('/<img|wp:image|post-featured-image|lead-media/', $post['canonical_block_markup']), $case . ': the content of ' . $slug . ' holds no lead image', $post['canonical_block_markup']);
        $assert($slug === ($post['metadata']['featured_image']['alt'] ?? null), $case . ': ' . $slug . ' keeps its featured image');
    }
};

// Author rules on the image: inline in a centered container, a centered block
// (selected through its container or its own class), and a max-width below the image's own width.
$designs = array(
    'inline' => '.lead-media img{max-width:100%;border-radius:8px}',
    'block' => '.lead-media img{max-width:100%;height:auto;display:block;margin:0 auto;border-radius:8px}',
    'class' => '.lead-media img{max-width:100%}.hero{display:block;margin:0 auto;height:auto;border-radius:8px}',
    'capped' => '.lead-media img{max-width:600px;height:auto}',
);
$plans = array();
foreach ($designs as $name => $css) $assertShared($plans[$name] = $plan($site($widths, $css)), $name);

// Staged compilation reads the image size through the payload reader.
$payloads = array();
$staged = array('entrypoint' => 'index.html', 'files' => array());
foreach ($site($widths, $designs['inline']) as $path => $content) {
    $payloads[hash('sha256', $content)] = $content;
    $staged['files'][] = array('path' => $path) + (str_ends_with($path, '.png')
        ? array('mime_type' => 'image/png', 'payload_reference' => array('schema' => 'blocks-engine/payload-reference/v1', 'id' => $path, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)))
        : array('content' => $content));
}
$reader = new class($payloads) implements PayloadReader {
    /** @param array<string,string> $payloads */
    public function __construct(private readonly array $payloads) {}
    public function read(array $reference): string { return $this->payloads[$reference['sha256']]; }
};
$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($staged, $reader);
$receipts = array();
foreach ($compiler->preparePages($staged, $shared, $reader) as $prepared) $receipts[] = $compiler->compilePreparedPage($shared, $prepared, $reader);
$assertShared((new WordPressSitePlan())->fromCompilerResult($compiler->compose($shared, $receipts, $reader)->toArray()), 'staged');

// Images not shown at their own width, or all of one width, keep it stated.
foreach (array(
    'one width' => array($site(array('first' => 894, 'second' => 894, 'third' => 894), $designs['inline']), '894px'),
    'scaled by CSS' => array($site($widths, '.lead-media img{width:500px}'), '500px'),
    'files wider than shown' => array($site($widths, $designs['inline'], 2), '800px'),
) as $case => [$files, $width]) {
    $kept = $plan($files);
    $assert(!str_contains($markup($kept), IntrinsicFeaturedImage::CLASS_NAME) && !str_contains((string) json_encode($kept['writes']), 'add_filter( \'render_block_core/post-featured-image\''), $case . ': no slot leaves its width to the image');
    $assert(str_contains($markup($kept), '"width":"' . $width . '"'), $case . ': the slot states the shown width', $markup($kept));
}

// The generated theme renders every lead image where its source shows it.
class WP_HTML_Tag_Processor
{
    private DOMDocument $document;
    private ?DOMElement $tag = null;
    public function __construct(string $html) { $this->document = new DOMDocument(); $this->document->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR); }
    public function next_tag(string $name): bool { $this->tag = $this->document->getElementsByTagName(strtolower($name))->item(0); return null !== $this->tag; }
    public function get_attribute(string $name): ?string { return $this->tag->hasAttribute($name) ? $this->tag->getAttribute($name) : null; }
    public function set_attribute(string $name, string $value): void { $this->tag->setAttribute($name, $value); }
    public function get_updated_html(): string { return $this->document->saveHTML($this->document->documentElement); }
}
function add_filter(string $name, Closure $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['filters'][$name] = $callback; }

$chrome = HeadlessChrome::find();
if ('' === $chrome) return;
// Core's stylesheet for the block, and the rule it prints for `sizes="auto"`.
$coreCss = 'img:is([sizes="auto" i],[sizes^="auto," i]){contain-intrinsic-size:3000px 1500px}.wp-block-post-featured-image{margin-left:0;margin-right:0}.wp-block-post-featured-image a{display:block;height:100%}.wp-block-post-featured-image :where(img){box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom;width:100%}';
$measure = '<script>onload=()=>{const image=document.querySelector("img"),box=image.getBoundingClientRect();document.body.dataset.box=[box.left,box.width,box.height].map(Math.round).join()+","+getComputedStyle(image).borderRadius}</script>';
$directory = sys_get_temp_dir() . '/intrinsic-lead-' . bin2hex(random_bytes(6));
mkdir($directory);
$box = static function (string $html) use ($chrome, $directory): string {
    file_put_contents($directory . '/page.html', '<!doctype html>' . $html);
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $directory . '/page.html', 'body[data-box]', array('--window-size=1300,900'));
    return 1 === preg_match('/data-box="([^"]*)"/', $dom, $match) ? $match[1] : '';
};
try {
    foreach ($plans as $name => $built) {
        $functions = array_column($built['writes'], 'payload', 'target_path')['functions.php']['data'];
        $assert(1 === preg_match("~^add_filter\\( 'render_block_core/post-featured-image',.*?^\\}, 10, 2 \\);~ms", $functions, $filter), 'the theme emits the featured image filter');
        eval($filter[0]);
        $assert(str_contains($functions, IntrinsicFeaturedImage::CSS), 'the theme loads the featured image rule');
        $assert(1 === preg_match('/<!-- wp:post-featured-image (\{.*?\}) \/-->/', $single($built), $slot), 'the slot parses');
        $attrs = json_decode($slot[1], true);
        foreach ($widths as $slug => $width) {
            $assets = array_column($built['assets'], null, 'target_path');
            $css = '';
            foreach (ThemeBootstrap::documentStylesheets($built, $slug . '.html') as $sheet) if ('editor' !== $sheet['stylesheet_target']) $css .= $assets[$sheet['target_path']]['content'] . "\n";
            $source = 'data:image/png;base64,' . base64_encode($png($width, 392));
            $expected = $box(str_replace('/media/' . $slug . '.png', $source, $site($widths, $designs[$name])[$slug . '.html']) . $measure);
            $assert(str_contains($expected, ',' . min($width, 'capped' === $name ? 600 : $width) . ','), $name . ': the source shows ' . $slug . ' at its own width', $expected);
            // Core prints the attachment's size; a lazy image also gets `sizes="auto"`.
            foreach (array('eager' => '', 'lazy' => ' loading="lazy" srcset="' . $source . ' ' . $width . 'w" sizes="auto, (max-width: ' . $width . 'px) 100vw, ' . $width . 'px"') as $loading => $extra) {
                $figure = '<figure class="' . $attrs['className'] . ' wp-block-post-featured-image"><a href="/' . $slug . '/"><img width="' . $width . '" height="392" src="' . $source . '" alt=""' . $extra . '></a></figure>';
                $figure = $GLOBALS['filters']['render_block_core/post-featured-image']($figure, array('attrs' => $attrs));
                $actual = $box('<head><style>' . $coreCss . '</style><style>' . $css . '</style><style>' . IntrinsicFeaturedImage::CSS . '</style></head><body>' . str_replace($slot[0], $figure, $single($built)) . $measure . '</body>');
                $assert($expected === $actual, $name . ' ' . $loading . ': ' . $slug . ' renders as in its source (left, width, height, radius)', $expected . ' != ' . $actual . "\n" . $figure . "\n" . $css);
            }
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($directory));
}

echo "single-intrinsic-width-lead-images: ok\n";
