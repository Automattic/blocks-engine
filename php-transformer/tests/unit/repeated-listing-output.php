<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Two distinct cards exercise repeated recognition and per-card identities.
$n = 2;
$html = require __DIR__ . '/repeated-listing-fixture.php';
$output = (new HtmlTransformer())->transform($html, array())->toArray();
// Baseline hashes from trunk for this two-card input.
// The two header menu links have no link rule, so each carries the marker that
// restores the browser's underline and colour; fallback offsets move with it (#9810).
// Each card's price label and price are inline spans on one line, so they are
// plain paragraphs without a group of their own (#9931).
// The search button's marker is a hash of its generated rules, which leave the
// text alignment to the owner's own choice (#10121).
// Each card's figure is a group marked to keep the browser's figure margins
// (#10250).
if ( '5decfa6b505b2b059e561074dacf1fe2c08f25813cfd2836b1ea97635d38e063' !== hash('sha256', $output['serialized_blocks'])
    || '28ef831116b34029050e34bc2dbea880fd87cba1ba0c1e8c870cfb3f3c1ef878' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
