<?php
/**
 * A slider that does not loop shows only "Next" at its first slide. It is still
 * a strip the visitor steps through, not a grid of all its images.
 */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<main><div class="placed"><div class="pro-gallery slider"><img src="cover.jpg" alt=""><div class="strip">'
    . '<div class="gallery-item-container"><img src="one.jpg" alt=""></div><div class="gallery-item-container"><img src="two.jpg" alt=""></div>'
    . '<div data-hook="group-view" aria-hidden="true"><img src="three.jpg" alt=""></div></div>'
    . '<button aria-label="Next Item"></button></div></div><p>After</p></main>';
$blocks = (new HtmlTransformer())->transform($html, array())->toArray()['serialized_blocks'];

$failures = array();
if ( str_contains($blocks, '<!-- wp:gallery') ) {
    $failures[] = 'the strip does not become a grid of thumbnails';
}
foreach ( array('one.jpg', 'three.jpg', 'pro-gallery', 'placed') as $kept ) {
    if ( ! str_contains($blocks, $kept) ) {
        $failures[] = 'the slider keeps ' . $kept;
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "slider single arrow: ok\n";
