<?php
declare(strict_types=1);

// A slider that repeats its own slides loops, so its carousel loops too, even
// when it shows only a "next" arrow at rest. The same slider without the
// copies ends at its last slide.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
foreach (array('with loop copies' => array(16, 'true'), 'without copies' => array(4, 'false')) as $name => [$count, $wrap]) {
    $slides = implode('', array_map(static fn(int $i): string => '<div class="slide" style="left:' . $i * 600 . 'px"><img src="/photo-' . $i % 4 . '.jpg" alt="Photo ' . $i % 4 . '"></div>', range(0, $count - 1)));
    $blocks = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.gallery{position:relative;width:600px;height:400px}.scroll{position:relative;height:100%;overflow-x:scroll;white-space:nowrap}.slide{position:absolute;top:0;width:600px;height:400px}.arrow{position:absolute;right:0}</style></head><body><main><div class="gallery carousel"><div class="scroll">' . $slides . '</div><button class="arrow" aria-label="Next Item">Next</button></div></main></body></html>')->toArray()['serialized_blocks'];
    if (!str_contains($blocks, '"slideCount":4') || !str_contains($blocks, '"wrap":' . $wrap)) { ++$failures; fwrite(STDERR, "FAIL: $name: " . substr($blocks, 0, 1500) . "\n"); }
}
if ($failures) exit(1);
echo "Carousel loop copies wrap passed\n";
