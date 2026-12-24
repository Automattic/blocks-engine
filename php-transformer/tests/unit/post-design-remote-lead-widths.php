<?php
declare(strict_types=1);

/**
 * Remote lead images prove their own width by the size WordPress puts in the
 * file name. A post without that proof keeps its explicit slot and does not
 * hold the other posts back (#9302).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\IntrinsicFeaturedImage;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;

$assert = static function (bool $condition, string $message): void {
    if ($condition) return;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};
/** @param array<int,array{int,string}> $leads Shown width and image URL per post. */
$merge = static function (array $leads): array {
    $layouts = array();
    foreach ($leads as $index => [$width, $url]) {
        $template = '<!-- wp:post-title {"level":1} /--><!-- wp:post-featured-image {"isLink":false,"width":"' . $width . 'px"} /--><!-- wp:post-content /--><!-- wp:paragraph --><p>Call the office.</p><!-- /wp:paragraph -->';
        $member = array('route' => array('path' => '/post-' . $index . '/'), 'metadata' => array('featured_image' => array('source_url' => $url, 'alt' => '')));
        $layouts[$width]['members'][$index] = $member;
        $layouts[$width]['factored']['pages'][$index] = $member + array('canonical_block_markup' => '<!-- wp:paragraph --><p>Body ' . $index . '</p><!-- /wp:paragraph -->');
        $layouts[$width]['factored']['post_templates'][$index] = $layouts[$width]['factored']['single'] = $template;
        $layouts[$width]['factored']['leads'][$index] = array('isLink' => false, 'width' => $width . 'px');
        $layouts[$width] += array('scope' => '', 'identity' => (string) $width, 'merge_only' => false);
    }
    $merged = (new ReflectionMethod(PostChrome::class, 'mergeSectionDesigns'))->invoke(null, array_values($layouts), array());
    return array_map(static fn(array $layout): array => array(array_keys($layout['members']), str_contains($layout['factored']['single'], IntrinsicFeaturedImage::CLASS_NAME), substr_count($layout['factored']['single'], '<!-- wp:post-featured-image ')), $merged);
};
$url = static fn(string $file): string => 'https://example.com/uploads/' . $file;

$own = array(1 => array(894, $url('a-894x392.jpg')), 2 => array(894, $url('b-894x392.webp')), 3 => array(800, $url('c-800x392.jpg?v=2')));
$assert(array(array(array(1, 2, 3), true, 1)) === $merge($own), 'remote images named by their size share one slot: ' . json_encode($merge($own)));

$small = $merge($own + array(4 => array(894, $url('d-300x131.jpg'))));
$assert(array(array(array(1, 2, 3), true, 1), array(array(4), false, 1)) === $small, 'a smaller file keeps its explicit width in its own template: ' . json_encode($small));

$unnamed = $merge(array(1 => array(894, $url('a.jpg')), 2 => array(894, $url('b.jpg')), 3 => array(894, $url('c-894x392.jpg')), 4 => array(800, $url('d-800x392.jpg'))));
foreach ($unnamed as [, $intrinsic]) $assert(!$intrinsic, 'without proof for most posts every slot states its width');

echo "post-design-remote-lead-widths: ok\n";
