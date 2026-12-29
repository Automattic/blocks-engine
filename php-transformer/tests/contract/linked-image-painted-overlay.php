<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A link holding an image and an empty painted element (a play button) became
// a linked image alone, so the painted element disappeared.
$assert = static function (bool $ok, string $message, string $detail = ''): void {
    if (!$ok) throw new RuntimeException($message . ('' === $detail ? '' : "\n" . $detail));
    echo "PASS: $message\n";
};
$transform = static function (string $body, string $css): array {
    $result = (new HtmlTransformer())->transform(
        '<!doctype html><html><head><style>.play{position:relative;display:block}.play img{display:block;width:100%;height:auto}' . $css . '</style></head><body><main><section><h2>Films</h2>'
        . $body . '<p>Text after.</p></section></main></body></html>'
    )->toArray();
    $sheets = array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''));
    return array((string) $result['serialized_blocks'], implode("\n", array_column($sheets, 'content')));
};
$link = static fn (string $extra): string => '<a class="play" aria-label="Play video" href="https://example.com/watch"><img src="/media/harbour.jpg" width="480" height="360" alt="Harbour walk">' . $extra . '</a>';
$button = '.play span{position:absolute;top:50%;left:50%;width:68px;height:48px;margin:-24px 0 0 -34px;background:#f00}.play span:after{content:"";position:absolute;top:14px;left:26px;border:10px solid transparent;border-left-color:#fff}';
$linkedImage = '/<!-- wp:image \{[^\n]*?"linkDestination":"custom"[^\n]*?<a href="https:\/\/example\.com\/watch"[^>]*><img src="\/media\/harbour\.jpg" alt="Harbour walk"/';

foreach (array(
    'a framed link' => array('<div class="frame">' . $link('<span aria-hidden="true"></span>') . '</div>', $button),
    'a link in a figure' => array('<figure>' . $link('<span></span>') . '<figcaption>A walk</figcaption></figure>', $button),
    'an overlay shown on wide screens only' => array('<div>' . $link('<span></span>') . '</div>', $button . '@media(max-width:767px){.play span{display:none}}'),
) as $case => [$body, $css]) {
    [$markup, $sheet] = $transform($body, $css);
    $assert(1 === preg_match($linkedImage, $markup), "$case: the image stays a linked core/image", $markup);
    $assert(1 === preg_match('/<!-- \/wp:image --><!-- wp:spacer \{[^\n]*?"height":"48px"[^\n]*?"width":"68px"|<!-- \/wp:image --><!-- wp:spacer \{[^\n]*?"width":"68px"[^\n]*?"height":"48px"/', $markup), "$case: the overlay follows the image at its own size", $markup);
    $assert(!str_contains($markup, '<!-- wp:html'), "$case: no raw HTML", $markup);
    $assert(str_contains($sheet, '.blocks-engine-overlaid-link{pointer-events:none}'), "$case: a click on the overlay reaches the link");
}

[$plain] = $transform('<div>' . $link('') . '</div>', '');
foreach (array(
    'an unstyled element' => '',
    'a positioned element without paint' => '.play span{position:absolute;inset:0}',
    'a tint shown on hover only' => '.play span{display:flex;position:absolute;width:100%;height:100%;background:#f00;opacity:0}.play:hover span{opacity:1}',
    'a hidden element' => '.play span{display:none;width:68px;height:48px;background:#f00}',
) as $case => $css) {
    [$markup] = $transform('<div>' . $link('<span></span>') . '</div>', $css);
    $assert($plain === $markup, "$case: converts like the link without it", $markup);
}
echo "Linked image painted overlay passed.\n";
