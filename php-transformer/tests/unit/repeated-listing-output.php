<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Two distinct cards exercise repeated recognition and per-card identities.
$n = 2;
$html = require __DIR__ . '/repeated-listing-fixture.php';
$output = (new HtmlTransformer())->transform($html, array())->toArray();
// Baseline hashes from trunk for this two-card input.
if ( '504806d95a8e50c2671350f90a975a72dcd0a07d245c861962874433591b97d9' !== hash('sha256', $output['serialized_blocks'])
    || 'b87b9814e40772c4c2e37de82d0b80a8091e83d136eb2cd3eeeec4d0e4909c19' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
