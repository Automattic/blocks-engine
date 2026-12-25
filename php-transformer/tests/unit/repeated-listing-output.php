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
if ( 'a828463dac68e73205804711ac2442c5c293c4fc57297e1bb567e03f9b5482c0' !== hash('sha256', $output['serialized_blocks'])
    || 'a5e3db39189f7ea8f0479f21b49badbf2fc491513fbc006410ba87113e1c76ab' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
