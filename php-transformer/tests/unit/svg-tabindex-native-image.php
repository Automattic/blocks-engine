<?php
declare(strict_types=1);

/**
 * `tabindex` only makes an element a focus stop and `pointer-events` only
 * picks which shape receives hit-testing. Neither carries paint, geometry or
 * script, so an otherwise passive inline SVG that declares them is still
 * passive artwork and takes the native image path, exactly like an
 * `<img tabindex>`, instead of the core/html floor.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n" . ('' !== $context ? substr($context, 0, 1600) . "\n" : ''));
};

$cases = array(
    'tabindex="0"' => '<div class="status"><div class="disclosure"><svg class="badge" tabindex="0" width="22" height="22" viewBox="0 0 22 22" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M10 14H12V16H10V14Z" fill="currentColor"></path></svg></div></div>',
    'tabindex="-1"' => '<div class="status"><div class="disclosure"><svg class="badge" tabindex="-1" width="22" height="22" viewBox="0 0 22 22" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M10 14H12V16H10V14Z" fill="currentColor"></path></svg></div></div>',
    // A stroked divider line with a transparent hit-area path.
    'pointer-events' => '<div class="rule"><svg class="line" style="stroke: rgb(255, 255, 255);fill: rgb(255, 255, 255);width: 99.97%;height: 4px"><path d="M0,2L653.82,2" stroke-linecap="butt" stroke-width="4" fill="none" pointer-events="auto" opacity="0" class="hit" style="touch-action: pan-x pan-y pinch-zoom;"></path><g><path d="M0,2L653.82,2" stroke-linecap="butt" stroke-width="4" fill="none" pointer-events="none"></path></g></svg></div>',
);

foreach ( $cases as $label => $html ) {
    $markup = (string) ((new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'] ?? '');
    $assert(!str_contains($markup, '<!-- wp:html'), "{$label}: a passive SVG emits no core/html", $markup);
    $assert(str_contains($markup, '<!-- wp:image') && str_contains($markup, 'materialized-svg/'), "{$label}: the SVG materializes as a native image", $markup);
}

if (0 !== $failures) exit(1);
echo "svg-tabindex-native-image: ok\n";
