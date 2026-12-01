<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;

// Every singleton article layout proves its boundary against the same peer
// posts. Their shared chrome identities depend only on those posts' titles
// and markup, so the same evidence is normalized once, not once per layout.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$calls = 0;
$identity = static function (string $markup) use (&$calls): string {
    ++$calls;
    return hash('xxh128', $markup);
};
$chrome = new PostChrome(new ListingQueryLoops('https://example.test', $identity), $identity, static function (array $finding): void {});
$header = '<!-- wp:paragraph --><p>Site header</p><!-- /wp:paragraph -->';
$post = static fn(string $title): array => array(
    'title' => $title,
    'canonical_block_markup' => $header . '<!-- wp:heading --><h2>' . $title . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Body of ' . $title . '</p><!-- /wp:paragraph -->',
);
$peers = array(3 => $post('First'), 7 => $post('Second'), 9 => $post('Third'));
$shared = new ReflectionMethod(PostChrome::class, 'sharedIdentities');

$first = $shared->invoke($chrome, $peers);
$assert(isset($first[hash('xxh128', $header)]), 'Chrome every post repeats is shared.');
$assert(!isset($first[hash('xxh128', '<!-- wp:paragraph --><p>Body of First</p><!-- /wp:paragraph -->')]), 'A post\'s own body is not shared.');
$collected = $calls;
foreach (range(1, 20) as $layout) $assert($first === $shared->invoke($chrome, $peers), 'The same evidence yields the same shared identities.');
$assert($collected === $calls, 'Repeated layouts with the same peers must not normalize their chrome again.');

// Different evidence is collected on its own: a retitled peer can turn a
// heading from article title into shared section chrome.
$retitled = $peers;
$retitled[7]['title'] = 'Renamed';
$shared->invoke($chrome, $retitled);
$assert($calls > $collected, 'A changed title is different evidence.');
$collected = $calls;
$edited = $peers;
$edited[9]['canonical_block_markup'] .= '<!-- wp:paragraph --><p>Postscript</p><!-- /wp:paragraph -->';
$shared->invoke($chrome, $edited);
$assert($calls > $collected, 'Changed markup is different evidence.');

echo "post chrome shared identities once contract passed\n";
