<?php
declare(strict_types=1);

/** Display projection should scale with keyed subjects, not rules times subjects. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetProjector;

// Measure just the projection pass: full compilation includes unrelated work
// such as block lowering and serialization that can mask a quadratic scan.
$type = new ReflectionClass(AuthorStylesheetProjector::class);
$projector = $type->newInstanceWithoutConstructor();
$subjects = $type->getMethod('implicitLayoutSubjects');
$project = $type->getMethod('layoutDisplayRules');

$measure = static function (int $count) use ($projector, $subjects, $project): float {
    $markup = '<div class="wp-block-columns"></div><div class="wp-block-buttons both"></div><div class="wp-block-columns both"></div>';
    $css = '.both{display:grid}';
    for ($i = 0; $i < $count; ++$i) {
        $markup .= '<div class="wp-block-buttons common item-' . $i . '"></div>';
        $css .= '.common.item-' . $i . ':hover{display:flex}.absent-' . $i . '{display:none}';
    }
    $layout = $subjects->invoke($projector, $markup);
    $output = $project->invoke($projector, $css, $layout);
    if ($count + 1 !== substr_count($output, ':root:root ')
        || !str_contains($output, ':root:root .both:where(.wp-block-columns,.wp-block-buttons){display:grid}')
        || !str_contains($output, ':root:root .common.item-0:hover:where(.wp-block-buttons){display:flex}')
    ) {
        fwrite(STDERR, "Display projections changed or lost their block class order.\n");
        exit(1);
    }
    $times = array();
    for ($repeat = 0; $repeat < 3; ++$repeat) {
        $start = getrusage();
        $project->invoke($projector, $css, $layout);
        $end = getrusage();
        $times[] = ($end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec']) * 1e6 + $end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec'];
    }
    sort($times);
    return $times[1];
};

$small = $measure(700);
$large = $measure(1400);
// Leave room for allocation and parser/cache effects, but not a 4x sweep.
if ($large > 3.1 * $small) {
    fwrite(STDERR, sprintf("Doubling rules and elements took %.2fx CPU time.\n", $large / max(1, $small)));
    exit(1);
}
printf("Layout display projection: %.2fx CPU time at double size.\n", $large / max(1, $small));
