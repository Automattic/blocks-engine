<?php
declare(strict_types=1);

/**
 * `mask-type` only selects whether a `<mask>` reads alpha or luminance. It
 * carries no script or external reference, so a passive inline SVG whose
 * mask declares it is still passive artwork: it takes the native image path
 * like any other masked icon, and the materialized file keeps `mask-type` so
 * the mask renders the same.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n" . ('' !== $context ? substr($context, 0, 1600) . "\n" : ''));
};

$svg = '<svg width="25" height="24" viewBox="0 0 25 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><mask id="arrowMask" mask-type="alpha" maskUnits="userSpaceOnUse" x="8" y="6" width="9" height="12"><path d="M16.2 16.6L11.6 12L16.2 7.4L14.8 6L8.8 12L14.8 18Z" fill="white"></path></mask><g mask="url(#arrowMask)"><rect x="0.5" width="23.9" height="24" fill="#FFFFFF"></rect></g></svg>';

$result = (new HtmlTransformer())->transform('<div class="slider"><div class="prev">' . $svg . '</div></div>')->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$assets = array_values(array_filter($result['assets'] ?? array(), static fn ($asset) => 'svg' === ($asset['kind'] ?? '')));
$file = (string) ($assets[0]['content'] ?? '');

$assert(!str_contains($markup, '<!-- wp:html'), 'a passive masked SVG emits no core/html', $markup);
$assert(str_contains($markup, '<!-- wp:image') && str_contains($markup, 'materialized-svg/'), 'the masked SVG materializes as a native image', $markup);
$assert(str_contains($file, 'mask-type="alpha"') && str_contains($file, 'mask="url(#arrowMask)"'), 'the materialized file keeps the mask and its mask-type', $file);

if (0 !== $failures) exit(1);
echo "svg-mask-type-native-image: ok\n";
