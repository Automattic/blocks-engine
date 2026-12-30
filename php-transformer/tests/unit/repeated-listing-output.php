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
// Each card's image fills its link's container, so the link stays inline (#10365).
// Each card's compare box keeps the space before its caption (#10445).
if ( 'ff915bae14b15d9528811b2d3c036243c6e2ec7dac4494dfbec59f434eb27a20' !== hash('sha256', $output['serialized_blocks'])
    || 'd64fdfcc597e25131333183f4f3eb0da8b19caa493b20d70c8ac2eb2aa56e331' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
