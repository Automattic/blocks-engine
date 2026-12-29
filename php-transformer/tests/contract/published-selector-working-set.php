<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

// Many small rules amplify the temporary array of lexer pieces, even for a
// sheet whose input and rewritten output both fit in a small working set.
$rule = '.be-fixture-card[data-label="a;b"]{color:navy}';
$published = '.bakery-card[data-label="a;b"]{color:navy}';
$count = 80000;
$css = str_repeat($rule, $count);
$before = memory_get_usage();
memory_reset_peak_usage();
$output = ClassPublisher::renamedSelectors($css, array('be-fixture-card' => 'bakery-card'));
$extra = memory_get_peak_usage() - $before;
if ($output !== str_repeat($published, $count)) {
    throw new RuntimeException('Class publication changed bytes outside the selector name.');
}
if ($extra > 8 * 1024 * 1024) {
    throw new RuntimeException(sprintf('Publishing the stylesheet used %d extra bytes (8 MiB budget).', $extra));
}
printf("Published selector working set: %d bytes.\n", $extra);
