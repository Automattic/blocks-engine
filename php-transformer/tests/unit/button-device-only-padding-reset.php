<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A link button keeps its zero padding when only one device's sheet resets it.
 *
 * A link has no padding of its own, so `a{padding:0}` in the desktop sheet and
 * nothing in the phone sheet is the same padding on both. Read as a device
 * difference, the padding left the block and the theme's button padding
 * showed instead.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$button = '.box{position:relative;width:204px;height:40px}.btn{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;width:max-content;min-width:100%;border:1px solid #0047ff;border-radius:100px;background-color:#0047ff;color:#fff}';
$page = static function (string $desktop, string $mobile) use ($button): string {
    $sheet = static fn (string $device, string $css): string => '<style data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
    $document = static fn (string $device): string => '<div class="data-blocks-engine-capture-' . $device . '-document" data-blocks-engine-capture-device-document="' . $device . '" data-blocks-engine-capture-document-scope="">'
        . '<section class="hero"><div class="box"><a href="/' . $device . '/" class="btn button"><span>Read more</span></a></div></section></div>';

    return '<!doctype html><html lang="en"><head><title>Hero</title>'
        . '<style data-blocks-engine-capture-device-visibility="">[data-blocks-engine-capture-device-document]{display:none!important}'
        . 'html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}</style>'
        . $sheet('desktop', $desktop . $button) . $sheet('mobile', $mobile . $button)
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
        . '</head><body>' . $document('desktop') . $document('mobile') . '</body></html>';
};
$paddings = static function (string $html) use ($assert): array {
    $blocks = (string) ((new ArtifactCompiler())->compile(
        array('entrypoint' => 'index.html', 'files' => array('index.html' => $html))
    )->toArray()['serialized_blocks'] ?? '');
    preg_match_all('/<!-- wp:button (\{.*?\}) -->/', $blocks, $found);
    $assert(2 === count($found[1]), 'Each device document keeps its button. Got: ' . $blocks);

    return array_map(static fn (string $attrs): ?array => json_decode($attrs, true)['style']['spacing']['padding'] ?? null, $found[1]);
};

foreach ($paddings($page('a{margin:0;padding:0}', '')) as $padding) {
    $assert(
        is_array($padding) && 4 === count($padding) && array() === array_filter($padding, static fn (string $side): bool => 0.0 !== (float) $side),
        'A reset only the desktop sheet carries leaves the button at zero padding. Got: ' . json_encode($padding)
    );
}

// Negative: padding the devices really disagree on stays with the author's CSS.
foreach ($paddings($page('a{padding:12px}', '')) as $padding) {
    $assert(null === $padding, 'A real device difference is not frozen into the block. Got: ' . json_encode($padding));
}

echo "button-device-only-padding-reset: ok\n";
