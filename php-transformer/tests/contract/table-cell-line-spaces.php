<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A price list's cell has a name, a place and a note, each on its own line.
// The editor shows a space between two such lines as a line of its own, so it
// belongs to the end of the first. Between words of one line it stays.
$cell = static function (string $css): string {
    $blocks = (new HtmlTransformer())->transform('<style>.name,.from{' . $css . '}</style><table><thead><tr><th>Wine</th><th>Glass</th></tr></thead><tbody>'
        . '<tr><th scope="row"><span class="name">Prosecco</span> <span class="from">Glera, Veneto</span></th><td>12</td></tr><tr><th scope="row"><span class="name">Cava</span> <span class="from">Penedes</span></th><td>13</td></tr></tbody></table>')->toArray()['serialized_blocks'];
    if (!str_contains($blocks, '<!-- wp:table ')) throw new RuntimeException('The list must stay a table: ' . $blocks);

    return $blocks;
};
$lines = $cell('display:block');
if (1 !== preg_match('/Prosecco <\/span><span/', $lines)) throw new RuntimeException('The space must stand inside the first line: ' . $lines);
$words = $cell('color:#333');
if (1 === preg_match('/Prosecco <\//', $words) || 1 !== preg_match('/Prosecco(?:<\/[a-z]+>)+ </', $words)) throw new RuntimeException('Words on one line keep their space between them: ' . $words);
echo "table cell line spaces: passed\n";
