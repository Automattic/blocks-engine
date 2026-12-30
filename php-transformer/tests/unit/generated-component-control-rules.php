<?php
declare(strict_types=1);

/**
 * Repeated content that cannot be converted natively is stored as its source
 * markup. A button in it was still marked for conversion by the abandoned
 * native attempt, and its author rules must not move to a block it never became.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/deep-repeated-card-grid.html');
$html = str_replace('<h4>', '<iframe src="https://example.org/widget"></iframe><button class="cta" type="button"><span>Follow</span></button><h4>', $html);
$html = str_replace('</style>', '.cta{height:32px;font:700 20px/1 Georgia}</style>', $html, $styles);
$assert(0 < $styles, 'The fixture must carry a stylesheet.');
$result = (new HtmlTransformer())->transform($html)->toArray();
$assert(1 === preg_match('/collection-[0-9a-f]{8,}/', $result['serialized_blocks']), 'The grid must be stored as source markup.');
$assert(!str_contains($result['serialized_blocks'], '<!-- wp:button '), 'Its button must not become a native block.');
$css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $result['assets']));
$assert(1 === preg_match('/(?:^|[},])\s*\.cta(?::not\(:where\(\.blocks-engine-role-control\)\))?(?:,[^{}]*)?\{[^}]*font:700 20px/m', $css), 'The stored button must keep its author rule: ' . $css);
echo "generated component control rules: passed\n";
