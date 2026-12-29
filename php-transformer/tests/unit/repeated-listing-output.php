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
if ( '034364ae2d535a5f5ce3ff6eaa07f9d5a4662cc4cac5e321d5c040c27c5786e1' !== hash('sha256', $output['serialized_blocks'])
    || '997eada683d676845ea37655bcb33136316158e7b5e0760de69e1b8ac618f8bc' !== hash('sha256', serialize($output['fallbacks'])) ) {
    throw new RuntimeException('Repeated listing markup and fallbacks must remain byte-identical.');
}
echo "Repeated listing output passed.\n";
