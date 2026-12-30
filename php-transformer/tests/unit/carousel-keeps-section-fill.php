<?php

declare(strict_types=1);

/** A gallery inset in a painted section leaves the section's fill layer in place. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$page = static fn (string $layer): string => (new HtmlTransformer())->transform(
    '<html><head><style>.box{position:relative;--bg:214,123,99}.fill{position:absolute;inset:0;background-color:' . $layer . '}#frame{margin:0 15%}</style></head><body><main>'
    . '<section class="gallery-section"><div class="box"><div aria-hidden="true" class="fill"></div><div id="frame"><div class="gallery-scroll">'
    . '<div class="slide"><img src="a.jpg" alt="A"></div><div class="slide"><img src="b.jpg" alt="B"></div><div class="slide"><img src="c.jpg" alt="C"></div>'
    . '</div><button aria-label="Next Item" class="next">Next</button></div></div></section></main></body></html>'
)->toArray()['serialized_blocks'];

$painted = $page('rgba(var(--bg),1)');
$carousel = strpos($painted, '/authored-carousel ');
$fill = strpos($painted, 'fill');
if ( false === $carousel || false === $fill || $fill > $carousel ) {
    fwrite(STDERR, "FAIL: The section's fill stays in front of the carousel block.\n{$painted}\n");
    exit(1);
}
$clear = $page('rgba(var(--bg),0)');
if ( ! str_contains(substr($clear, 0, (int) strpos($clear, '/authored-carousel ')), 'wp:') || str_contains(substr($clear, 0, (int) strpos($clear, '/authored-carousel ')), 'fill') ) {
    fwrite(STDERR, "FAIL: A layer that paints nothing does not move the carousel's root.\n{$clear}\n");
    exit(1);
}

echo "Carousel keeps section fill passed.\n";
