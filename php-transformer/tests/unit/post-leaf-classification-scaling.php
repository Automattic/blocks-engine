<?php
declare(strict_types=1);

/**
 * Classifying every block of a post scales with its blocks, not blocks squared.
 *
 * Each block is compared with all of the post's leaves. Reading every leaf's
 * text again for each block made 50 long posts cost minutes of template work.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
};

$run = 0;
$classify = static function (int $count) use ($assert, &$run): float {
    // Text differs per run, so no run is served from another's memory.
    ++$run;
    $paragraph = static fn (string $text): string => "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->";
    $markup = implode("\n\n", array_map(static fn (int $i): string => $paragraph('Leaf ' . $run . '-' . $i . ' <strong>of</strong> the post &amp; its text.'), range(1, $count)));
    $post = array( 'title' => 'A post', 'excerpt' => 'A summary.', 'canonical_block_markup' => $markup );
    $loops = new ListingQueryLoops('https://example.test', static fn (string $block): string => $block);
    $index = new BlockMarkupIndex($markup);
    $start = hrtime(true);
    foreach ( $index->ranges() as $range ) {
        $assert('body' === $loops->classifyCardBlock(substr($markup, $range['offset'], $range['length']), $post, '/a-post/', $index), 'A leaf of the post is its body.');
    }
    $elapsed = (hrtime(true) - $start) / 1e6;
    $other = new BlockMarkupIndex($paragraph('Another post.'));
    $assert('body' === $loops->classifyCardBlock($other->markup, $post, '/a-post/', $other), 'Each post is compared with its own leaves.');

    return $elapsed;
};

$classify(50);
$small = min($classify(400), $classify(400));
$large = min($classify(1600), $classify(1600));
$assert($large < 8 * $small, sprintf('Four times the blocks must not take sixteen times as long: %.1f ms, then %.1f ms.', $small, $large));

echo "post-leaf-classification-scaling: ok\n";
