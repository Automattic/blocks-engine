<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;

// At the settled listing stage, both the listing and its posts still own
// this panel. A teaser that repeats the first body paragraph must not cause
// the loop to replay the whole post (including the panel).
$panel = '<!-- wp:group {"className":"issue-notice"} --><div class="wp-block-group issue-notice"><!-- wp:paragraph --><p>Printed edition available.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$cards = '';
$posts = array();
foreach (array('ridge', 'valley') as $slug) {
    $title = ucfirst($slug);
    $route = '/notes/' . $slug;
    $text = 'The first survey found several nesting sites near the ' . $slug . '.';
    $teaser = '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
    $cards .= '<!-- wp:group {"tagName":"article"} --><article class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading"><a href="' . $route . '">' . $title . '</a></h2><!-- /wp:heading --><!-- wp:group {"className":"teaser"} --><div class="wp-block-group teaser">' . $teaser . '</div><!-- /wp:group --></article><!-- /wp:group -->';
    $posts[] = array('source_path' => 'notes/' . $slug . '/index.html', 'post_type' => 'post', 'route' => array('path' => $route), 'title' => $title, 'metadata' => array('excerpt' => $text), 'canonical_block_markup' => $teaser . '<!-- wp:paragraph --><p>Full survey methods and observations.</p><!-- /wp:paragraph -->' . $panel);
}
$listing = array('source_path' => 'notes/index.html', 'post_type' => 'page', 'route' => array('path' => '/notes'), 'canonical_block_markup' => $cards . $panel);
$findings = array();
$loops = new ListingQueryLoops('https://example.test', static fn(string $markup): string => $markup, static function (array $row) use (&$findings): void { $findings[] = $row; });
$markup = $loops->materialize(array_merge(array($listing), $posts), postChromeSettled: true)[0]['canonical_block_markup'];
if (!str_contains($markup, '<!-- wp:query ') || !str_contains($markup, '<!-- wp:post-excerpt ') || str_contains($markup, '<!-- wp:post-content') || 1 !== substr_count($markup, 'Printed edition available.')) {
    throw new RuntimeException('Only the proven excerpt belongs in the card; retain the edition notice once outside it. ' . json_encode(array_column($findings, 'reason_code')));
}
// Without a declared excerpt, an otherwise identical body fragment is not
// proof of a teaser slot. Keep the existing repeated-chrome safety check.
foreach ($posts as &$post) unset($post['metadata']['excerpt']);
unset($post);
$findings = array();
$loops = new ListingQueryLoops('https://example.test', static fn(string $markup): string => $markup, static function (array $row) use (&$findings): void { $findings[] = $row; });
$markup = $loops->materialize(array_merge(array($listing), $posts), postChromeSettled: true)[0]['canonical_block_markup'];
if ($markup !== $listing['canonical_block_markup'] || !in_array('repeated_post_chrome', array_column($findings, 'reason_code'), true)) {
    throw new RuntimeException('Do not replay shared post chrome when there is no proven excerpt slot.');
}
echo "listing-card-excerpt-with-post-chrome: passed\n";
