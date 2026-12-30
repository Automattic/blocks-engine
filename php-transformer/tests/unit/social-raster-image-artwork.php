<?php
declare(strict_types=1);

// A one-colour raster icon keeps its own drawing: its sharpest `srcset` file
// masks core's glyph, and an ordinary screen gets the file the source shows
// there, in its own colours until the owner picks another. A photo-sized file does not travel in the stylesheet.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DesignSystem;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetBinding;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$compile = static function (string $single, string $double, bool $mixedCapture = false): array {
    $html = '<!doctype html><html><head><title>Icons</title></head><body><main>'
        . ($mixedCapture ? '<img src="in.avif" alt="Unannotated reference">' : '')
        . '<ul class="social">'
        . '<li><a href="https://www.linkedin.com/company/example"><img src="in.avif" srcset="in.avif 1x, in-2x.avif 2x" alt="LinkedIn" width="39" height="39" data-blocks-engine-capture-glyph-color="#0c2d5a"></a></li>'
        . '<li><a href="https://www.facebook.com/example"><img src="fb.avif" alt="Facebook" width="39" height="39" data-blocks-engine-capture-glyph-color="#0c2d5a"></a></li>'
        . '</ul></main></body></html>';
    $file = static fn (string $path, string $content): array => array('path' => $path, 'content_base64' => base64_encode($content), 'mime_type' => 'image/avif');

    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'content' => $html),
        $file('in.avif', $single),
        $file('in-2x.avif', $double),
        $file('fb.avif', 'facebook'),
    )))->toArray();

    return array(
        (string) $result['serialized_blocks'],
        implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content')),
    );
};
$uri = static fn (string $bytes): string => 'data:image/avif;base64,' . base64_encode($bytes);
$assert = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};

[ $blocks, $css ] = $compile('single', 'double');
$assert(2 === substr_count($blocks, '<!-- wp:social-link '), 'Both icons must be native social links: ' . $blocks);
$assert(! str_contains($blocks, 'data:image'), 'The drawing must stay out of the block markup: ' . $blocks);
$assert(str_contains($css, 'mask:url("' . $uri('double') . '") center/contain no-repeat'), 'The 2x file must mask the glyph: ' . $css);
$assert(str_contains($css, 'mask-image:image-set(url("' . $uri('single') . '") 1x,url("' . $uri('double') . '") 2x)'), 'An ordinary screen must draw the 1x file, as the source does: ' . $css);
$assert(2 === substr_count($css, 'image-set('), 'An icon with one file needs no image set: ' . $css);
$set = 'image-set(url("' . $uri('single') . '") 1x,url("' . $uri('double') . '") 2x)';
$assert(str_contains($css, '[style*="color:#0c2d5a" i]') && str_contains($css, 'background:' . $set . ' center/contain no-repeat;-webkit-mask:none;mask:none'), 'The file itself must show while the icon keeps the source colour: ' . $css);
$assert(str_contains($css, 'background:url("' . $uri('facebook') . '") center/contain no-repeat;-webkit-mask:none;mask:none'), 'An icon with one file must show that file: ' . $css);
$assert(str_contains($css, $uri('facebook')), 'An icon without srcset must use its own file: ' . $css);
// The rule that reads an icon's colour is about that icon: other blocks still take the site's colours.
$system = DesignSystem::fromUsage(array('index.html' => array(
    'schema' => DesignSystem::USAGE_SCHEMA,
    'text' => array(array('color' => '#224466', 'weight' => 100, 'count' => 1)),
)));
if (null === $system) {
    throw new RuntimeException('Expected a design system.');
}
$bound = (new PresetBinding($system, array(array('kind' => 'css', 'content' => $css))))->bind('<!-- wp:paragraph {"style":{"color":{"text":"#224466"}}} --><p class="has-text-color" style="color:#224466">Copy</p><!-- /wp:paragraph -->');
$assert(str_contains($bound, '"textColor":'), 'A colour beside the icon must still be bound to its preset: ' . $bound);

[ , $css ] = $compile('single', 'double', true);
$assert(str_contains($css, 'mask:url("' . $uri('double') . '") center/contain no-repeat'), 'An unannotated reference to the same image must not discard the captured icon artwork: ' . $css);

$large = str_repeat('x', 20000);
[ , $css ] = $compile('single', $large);
$assert(str_contains($css, $uri('single')), 'A 2x file over the limit must fall back to the 1x file: ' . $css);
$assert(! str_contains($css, 'image-set('), 'The 1x file alone needs no image set: ' . $css);
[ , $css ] = $compile($large, $large);
$assert(! str_contains($css, base64_encode($large)), 'A large file must not travel in the stylesheet');

echo "Social raster image artwork passed\n";
