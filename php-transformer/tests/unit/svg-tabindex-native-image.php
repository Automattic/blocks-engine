<?php
declare(strict_types=1);

/**
 * `tabindex` only makes an element a focus stop. It carries no paint,
 * geometry or script, so an otherwise passive inline SVG that declares it is
 * still passive artwork and takes the native image path, exactly like an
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

foreach ( array( '0', '-1' ) as $tabindex ) {
    $markup = (string) ((new HtmlTransformer())->transform(
        '<div class="status"><div class="disclosure"><svg class="badge" tabindex="' . $tabindex . '" width="22" height="22" viewBox="0 0 22 22" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M10 14H12V16H10V14Z" fill="currentColor"></path></svg></div></div>'
    )->toArray()['serialized_blocks'] ?? '');
    $assert(!str_contains($markup, '<!-- wp:html'), "tabindex=\"{$tabindex}\": a passive SVG emits no core/html", $markup);
    $assert(str_contains($markup, '<!-- wp:image') && str_contains($markup, 'materialized-svg/'), "tabindex=\"{$tabindex}\": the SVG materializes as a native image", $markup);
}

if (0 !== $failures) exit(1);
echo "svg-tabindex-native-image: ok\n";
