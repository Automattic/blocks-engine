<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/fixtures/generated-gallery.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Per-item compile cost must stay flat as a gallery grows. Host load can
// stretch one sample, so re-measure before calling it growth: a real
// superlinear cost fails every attempt.
$galleries = array(50 => generatedGallery(50), 200 => generatedGallery(200));
for ($attempt = 1; ; $attempt++) {
    $times = array();
    foreach ($galleries as $n => $html) {
        $start = hrtime(true);
        (new HtmlTransformer())->transform($html);
        $times[$n] = (hrtime(true) - $start) / 1e9;
    }
    if ($times[200] / 200 <= 1.5 * $times[50] / 50) break;
    if ($attempt === 3) throw new RuntimeException('Gallery per-item compile cost grew superlinearly: ' . json_encode($times));
}
fwrite(STDOUT, "Gallery compile scaling regression passed.\n");
