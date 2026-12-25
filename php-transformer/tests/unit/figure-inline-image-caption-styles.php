<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// core/image saves its own <img> and <figcaption>, so a source style attribute
// on either one survives only as a stylesheet rule bound to the figure.
$html = '<html><head><style>figcaption{color:red}</style></head><body><main><p>Before</p><figure>'
    . '<img src="/a.jpg" alt="Phone" style="border-radius:9px"><figcaption style="font-size:13px;color:#677485;margin-top:6px">Sample</figcaption></figure></main></body></html>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array()));

$assert(1 === preg_match('/<!-- wp:image [^>]*"className":"([^"]+)"/', $markup, $match), 'The figure lowers to a native image: ' . $markup);
$rules = static function (string $part) use ($css, $match): string {
    $bodies = array();
    foreach (explode(' ', $match[1]) as $class) {
        if (preg_match_all('/\.' . preg_quote($class, '/') . ' ' . $part . '\{([^}]*)\}/', $css, $found)) array_push($bodies, ...$found[1]);
    }
    return implode(';', $bodies);
};
$caption = $rules('figcaption');
$assert(str_contains($caption, 'font-size:') && str_contains($caption, '13px') && str_contains($caption, '#677485'), 'The caption keeps its own size and colour: ' . $caption);
$assert(str_contains($rules('img'), 'border-radius:9px'), 'The image keeps its rounded corners: ' . $rules('img'));

echo "figure inline image and caption styles passed\n";
