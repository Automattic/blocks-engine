<?php
declare(strict_types=1);

// A custom iframe element holds one frame per device when the devices' frames
// differ, beside a note on a device whose frame could not be captured.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$map = 'https://maps.google.com/maps?q=34.05%2C-118.38&amp;z=14&amp;output=embed';
$note = '<div class="note" role="note" style="min-height:450px">This map could not be copied.</div>';
$phone = '<iframe class="phone" title="Map" width="100%" height="240" src="' . $map . '"></iframe>';
$tablet = '<iframe class="tablet" title="Map" width="100%" height="450" src="' . $map . '"></iframe>';
$transform = static function (string $content): array {
    $result = (new HtmlTransformer())->transform(
        '<!doctype html><html><head><title>Visit</title><style>.phone,.tablet{display:none}@media(max-width:600px){.note{display:none}.phone{display:block}}@media(min-width:601px) and (max-width:1000px){.note{display:none}.tablet{display:block}}</style></head><body><main><h1>Visit</h1>'
        . '<map-iframe data-src=""><div class="box">' . $content . '</div></map-iframe></main></body></html>'
    )->toArray();

    return array( (string) ($result['serialized_blocks'] ?? ''), $result['fallbacks'] ?? array() );
};

foreach ( array(
    'two frames beside a note' => array( $note . $phone . $tablet, 2 ),
    'two frames' => array( $phone . $tablet, 2 ),
    'one frame beside a note' => array( $note . $phone, 1 ),
    'frames of different documents' => array( $phone . str_replace('34.05', '35.10', $tablet), 2 ),
) as $label => list($content, $frames) ) {
    list($markup, $fallbacks) = $transform($content);
    $assert($frames === substr_count($markup, '<!-- wp:embed '), $label . ': every frame is kept; got ' . $markup);
    $assert(str_contains($content, 'role="note"') === str_contains($markup, 'This map could not be copied.'), $label . ': the note is kept where the source has one');
    $assert(str_contains($markup, 'phone') && (1 === $frames || str_contains($markup, 'tablet')), $label . ': each frame keeps the class its device rules select');
    $assert(! str_contains($markup, 'wp:html') && ! str_contains($markup, 'wp:custom/'), $label . ': only core blocks; got ' . $markup);
    $assert(array() === $fallbacks, $label . ': nothing is reported as lost');
}

// A frame that may not be published still refuses the whole element.
foreach ( array(
    'script destination' => '<iframe src="javascript:alert(1)"></iframe>',
    'inline document' => '<iframe srcdoc="<p>x</p>"></iframe>',
    'credentials' => '<iframe src="https://user:secret@maps.example.com/embed"></iframe>',
) as $label => $frame ) {
    list($markup, $fallbacks) = $transform($phone . $frame);
    $assert(! str_contains($markup, 'wp:embed'), $label . ': the element is refused');
    $assert(array() !== $fallbacks, $label . ': the refusal is reported');
}

echo "Custom iframe device frame tests passed ({$assertions} assertions)\n";
