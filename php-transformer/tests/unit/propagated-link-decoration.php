<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;

$transform = static fn (string $decoration): array => (new HtmlTransformer())->transform('<a href="/contact" style="display:block;text-decoration:' . $decoration . '"><h5>Location</h5><p>Town</p></a>', array())->toArray();
$plain = $transform('none');
$css = implode("\n", array_column($plain['assets'], 'content'));
$marker = SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS;
// An explicitly undecorated card is a native stretched card: its one carrier
// link replays the source's `none`. A visible decoration keeps the wrapper.
$underlined = $transform('underline')['serialized_blocks'];
if (!str_contains($plain['serialized_blocks'], 'text-decoration:none')
    || str_contains($plain['serialized_blocks'], '/layout-shell')
    || 1 !== preg_match('/<h5 class="[^"]*\\b' . preg_quote($marker, '/') . '\\b[^"]*" style="text-decoration:none"><a href="\/contact">Location<\/a><\/h5>/', $plain['serialized_blocks'])
    || !str_contains($underlined, '/layout-shell')
    || str_contains($underlined, $marker)
    || !str_contains($underlined, 'text-decoration:underline')) {
    fwrite(STDERR, "Propagated links must replay only the source's explicit undecorated ownership\n");
    exit(1);
}
echo "Propagated link decoration passed\n";
