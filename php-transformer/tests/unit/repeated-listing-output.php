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
if ( 'c79a4e54b99057d7dd3741515110f187b4f442a9dd4ebde3a42adb421b3325a7' !== hash('sha256', $output['serialized_blocks'])
    || 'edee7d6244fb13a9718d26bd51a92e8b9da70aad5fdb8cbcdf54499bafa04219' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
