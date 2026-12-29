<?php
declare(strict_types=1);

/**
 * One card of a list can carry a style for one device only. The converter then
 * keeps a box in that card that it merges in the others; the cards still
 * correspond, and the list still shows posts added later.
 */
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$group = static fn (string $class, string $inner, array $attrs = array()): string => '<!-- wp:group ' . json_encode(array('className' => $class) + $attrs) . ' --><div class="wp-block-group ' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$content = static fn (string $slug, string $title): string => '<!-- wp:heading --><h2 class="wp-block-heading"><a href="/journal/' . $slug . '/">' . $title . '</a></h2><!-- /wp:heading --><!-- wp:paragraph --><p>Read more</p><!-- /wp:paragraph -->';
$tablet = array('metadata' => array('blocksEngineRuntimeAttributes' => array('data-blocks-engine-capture-device-inline' => '{"tablet":"border-width: 0px"}')));
$list = $group('list', $group('card info', $content('river', 'River')) . $group('card info', $content('wood', 'Wood')) . $group('card', $group('info', $content('hill', 'Hill'), $tablet)));

$page = static fn (string $path, string $type, string $markup, string $title): array => array('source_path' => $path . '/index.html', 'post_type' => $type, 'title' => $title, 'slug' => $path, 'route' => array('path' => '/' . $path), 'canonical_block_markup' => $markup, 'metadata' => array());
$pages = array($page('journal', 'page', $list, 'Journal'));
foreach (array('river' => 'River', 'wood' => 'Wood', 'hill' => 'Hill') as $slug => $title) {
    $pages[] = $page('journal/' . $slug, 'post', '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $title . '</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Notes on ' . $title . '.</p><!-- /wp:paragraph -->', $title);
}
$declined = array();
$loops = new ListingQueryLoops('https://example.org', static fn (string $markup): string => md5($markup), static function (array $finding) use (&$declined): void { $declined[] = $finding['reason_code']; });
$markup = $loops->materialize($pages)[0]['canonical_block_markup'];
if (1 !== substr_count($markup, '<!-- wp:post-template') || array() !== $declined) throw new RuntimeException('The list must show later posts: ' . json_encode($declined) . $markup);
echo "listing-card-with-its-own-device-style: passed\n";
