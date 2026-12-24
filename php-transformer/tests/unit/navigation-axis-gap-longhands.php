<?php
declare(strict_types=1);

/**
 * `row-gap` and `column-gap` longhands state one gap per axis. Core renders a
 * navigation's blockGap as `gap` on its container, so one longhand standing
 * for both axes would replace the other.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$gap = static function (string $declarations): ?string {
    $html = '<style>.links{display:grid;grid-template-columns:1fr 1fr;' . $declarations . '}</style><footer><nav class="links" aria-label="Footer navigation">'
        . '<a href="/a/">One</a><a href="/b/">Two</a><a href="/c/">Three</a></nav></footer>';
    $blocks = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    if (1 !== preg_match('/<!-- wp:navigation (\{.*?\}) -->/', $blocks, $match)) throw new RuntimeException('The links import as a navigation: ' . $blocks);
    return json_decode($match[1], true)['style']['spacing']['blockGap'] ?? null;
};
foreach (array(
    'column-gap:16px;row-gap:0' => '0 16px',
    'row-gap:8px;column-gap:24px' => '8px 24px',
    'row-gap:12px;column-gap:12px' => '12px',
    'gap:0 16px' => '0 16px',
    'gap:10px' => '10px',
) as $declarations => $expected) {
    $actual = $gap($declarations);
    if ($expected !== $actual) throw new RuntimeException($declarations . ': expected blockGap ' . $expected . ', got ' . var_export($actual, true));
}
echo "navigation-axis-gap-longhands: ok\n";
