<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Two distinct cards exercise repeated recognition and per-card identities.
$n = 2;
$html = require __DIR__ . '/repeated-listing-fixture.php';
$output = (new HtmlTransformer())->transform($html, array())->toArray();
// Baseline hashes from trunk for this two-card input.
if ( '09643569be79a7a3f9f9c558ec498c23fb5688e544ebaf42f595637578afb163' !== hash('sha256', $output['serialized_blocks'])
    || '1fb91d95d54f5e5b7ab9337deb47af1550236a69df566746415494ccb07f64b7' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
