<?php
declare(strict_types=1);

/**
 * A card stored once for all devices states the classes and inline style each
 * device gives its title and its summary. The post title and post excerpt that
 * take their place keep them, and the front end prints them on their element.
 */
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$devices = static fn (string $name, int $size): array => array('blocksEngineRuntimeAttributes' => array(
    'data-blocks-engine-capture-device-class' => json_encode(array('desktop' => 'wide-' . $name, 'mobile' => 'narrow-' . $name)),
    'data-blocks-engine-capture-device-inline' => json_encode(array('mobile' => 'font-size: ' . $size . 'px')),
));
$card = static fn (string $slug, string $title): string => '<!-- wp:group {"className":"card"} --><div class="wp-block-group card">'
    . '<!-- wp:heading ' . json_encode(array('className' => 'wide-title', 'metadata' => $devices('title', 22) + array('name' => 'Title'))) . ' --><h2 class="wp-block-heading wide-title"><a href="/journal/' . $slug . '/">' . $title . '</a></h2><!-- /wp:heading -->'
    . '<!-- wp:paragraph ' . json_encode(array('className' => 'wide-text', 'metadata' => $devices('text', 14))) . ' --><p class="wide-text">Notes on ' . $title . ' in short.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$page = static fn (string $path, string $type, string $markup, string $title, array $metadata = array()): array => array('source_path' => $path . '/index.html', 'post_type' => $type, 'title' => $title, 'slug' => $path, 'route' => array('path' => '/' . $path), 'canonical_block_markup' => $markup, 'metadata' => $metadata);
$pages = array($page('journal', 'page', '<!-- wp:group --><div class="wp-block-group">' . $card('river', 'River') . $card('wood', 'Wood') . $card('hill', 'Hill') . '</div><!-- /wp:group -->', 'Journal'));
foreach (array('river' => 'River', 'wood' => 'Wood', 'hill' => 'Hill') as $slug => $title) {
    $pages[] = $page('journal/' . $slug, 'post', '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $title . '</h1><!-- /wp:heading --><!-- wp:paragraph --><p>A long text about ' . $title . '.</p><!-- /wp:paragraph -->', $title, array('excerpt' => 'Notes on ' . $title . ' in short.'));
}
$markup = (new ListingQueryLoops('https://example.org', static fn (string $markup): string => md5($markup), static function (): void {}))->materialize($pages)[0]['canonical_block_markup'];
foreach (array('post-title' => $devices('title', 22), 'post-excerpt' => $devices('text', 14)) as $block => $states) {
    if (1 !== preg_match('~<!-- wp:' . $block . ' \{.*?\} /-->~s', $markup, $match)) throw new RuntimeException("The list must hold a {$block}.\n" . $markup);
    $metadata = PostBlocks::sourceAttributes($match[0])['metadata'] ?? array();
    if ($states['blocksEngineRuntimeAttributes'] !== ($metadata['blocksEngineRuntimeAttributes'] ?? null)) throw new RuntimeException("The {$block} must keep what each device states.\n" . $match[0]);
    if (isset($metadata['name'])) throw new RuntimeException('The name of the captured title does not belong to every post.');
}
echo "listing-title-and-excerpt-per-device: passed\n";
