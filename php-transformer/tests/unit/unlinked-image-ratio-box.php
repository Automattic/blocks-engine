<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Gallery tiles size each picture with an `<a>` that has no href: a zero-height
// box whose percentage padding is the tile's height.
$markup = static fn (string $rule, string $attributes = ''): string => (string) (new HtmlTransformer())->transform(
    '<style>.tile a.box{' . $rule . '}.tile img{width:100%}</style><main><div class="tile"><a class="box"' . $attributes . '><img src="/logo.png" alt="Logo"></a></div></main>'
)->toArray()['serialized_blocks'];
$failures = array();
$check = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};
$box = '~<!-- wp:group \{"className":"box [^>]*--><div class="wp-block-group box [^>]*><!-- wp:image ~';

$ratio = $markup('display:block;height:0;padding-bottom:100%');
$check(1 === preg_match($box, $ratio), 'an unlinked anchor that sizes its image keeps its box as a native group: ' . $ratio);

$plain = $markup('display:block');
$check(! str_contains($plain, '"className":"box '), 'an unlinked anchor that sizes nothing adds no group: ' . $plain);

$linked = $markup('display:block;height:0;padding-bottom:100%', ' href="/partner"');
$check(str_contains($linked, 'href="/partner"') && 0 === preg_match($box, $linked), 'a real link keeps its destination on the image: ' . $linked);

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Unlinked image ratio box: ok\n";
