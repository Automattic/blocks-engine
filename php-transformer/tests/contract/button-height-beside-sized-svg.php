<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * One utility class (`.h-8`) can size both a button and an inline SVG. The SVG
 * becomes an image, which must not change where the button's height goes: it
 * belongs on the buttons wrapper, because the engine makes the link inside
 * fill that wrapper. Left on the link alone, the button shrinks to its text.
 */
$rules = static function (string $svg): string {
    $html = '<!doctype html><html><head><title>t</title><style>'
        . '.bar{display:flex;justify-content:space-between}.hide{display:none}.h-8{height:2rem}.w-8{width:2rem}'
        . '.inline-flex{display:inline-flex}.items-center{align-items:center}.bg{background:#1f362c;color:#fff}.px-5{padding-left:1.25rem;padding-right:1.25rem}'
        . '@media(min-width:640px){.hide{display:inline-flex}}'
        . '</style></head><body><header class="bar"><a href="/">Acme</a><div class="inline-flex items-center">'
        . '<a class="hide inline-flex items-center h-8 px-5 bg" href="/booking">Book Now</a><button class="px-5">Menu</button>'
        . '</div></header><main><p>Photos</p>' . $svg . '</main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => $html ),
    ))->toArray()['source_reports']['wordpress_site_plan'];
    return implode("\n", array_column($plan['assets'], 'content'));
};
$wrapperHeight = '/\.blocks-engine-control-[a-f0-9]+-0:where\(\.wp-block-buttons\)\{height:2rem\}/';

foreach (array(
    'alone' => '',
    'beside a sized svg' => '<svg class="h-8 w-8" viewBox="0 0 24 24" width="24" height="24"><path d="M3 3h18v18H3z"/></svg>',
) as $case => $svg) {
    if (1 !== preg_match($wrapperHeight, $rules($svg))) {
        throw new RuntimeException("A button $case should keep its height on the buttons wrapper.");
    }
}

echo "button-height-beside-sized-svg: ok\n";
