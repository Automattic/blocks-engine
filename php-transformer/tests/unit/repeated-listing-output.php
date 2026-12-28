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
if ( 'b44e7dd3182a75a33db1b3aae2350ca4fd00953224d415424c8dcefef85d23f1' !== hash('sha256', $output['serialized_blocks'])
    || '7ebff8b21ba8ac7b19b2f0f605353584efa49f41638b936f0e67923c71a94344' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
