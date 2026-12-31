<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$check = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        throw new RuntimeException($message);
    }
};

$fixture = dirname(__DIR__, 3) . '/fixtures/generated-sites/claude-28/';
$html = (string) file_get_contents($fixture . 'index.html');
$css = (string) file_get_contents($fixture . 'styles.css');
$check(1 === preg_match('/<table class="price-table">.*?<\/table>/s', $html, $match), 'Price table fixture not found.');
$transformer = new HtmlTransformer();
$result = $transformer->transform('<style>' . $css . '</style>' . $match[0])->toArray();
$block = $result['blocks'][0] ?? array();
$check('core/table' === ($block['blockName'] ?? null), 'The price table should be editable, not Custom HTML.');
$check('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? null), 'The price table must pass the core block save-shape checks.');
$check(array() === $result['fallbacks'], 'The price table should not report a fallback.');
$markup = $result['serialized_blocks'];
$source = new DOMXPath(HtmlSerialization::parseFragment($match[0]));
$saved = new DOMXPath(HtmlSerialization::parseFragment($markup));
$check(1.0 === $saved->evaluate('count(//figure[contains(concat(" ", @class, " "), " price-table ")]/table)'), 'The table selector must have a class carrier.');
foreach (array('//thead//th/@scope', '//tbody//th/@scope', '//thead//img/@src', '//thead//img/@width', '//thead//img/@height', '//thead//img/@alt', '//thead//img/@style', '//tbody//td') as $query) {
    $values = static fn (DOMXPath $xpath): array => array_map(static fn (DOMNode $node): string => (string) $node->nodeValue, iterator_to_array($xpath->query($query)));
    $check(array() !== $values($source) && $values($source) === $values($saved), 'Table save changed ' . $query);
}
foreach (array('dog' => 5.0, 'size' => 4.0, 'weight' => 5.0) as $class => $count) {
    $check($count === $saved->evaluate('count(//thead//th/span[contains(concat(" ", @class, " "), " ' . $class . ' ")])'), 'Header lost the inline ' . $class . ' markup.');
}

$plain = $transformer->transform('<table><thead><tr><th>Size</th><th>Small</th></tr></thead><tbody><tr><th>Bath</th><td>$65</td></tr></tbody></table>')->toArray();
$check('core/table' === ($plain['blocks'][0]['blockName'] ?? null) && str_contains($plain['serialized_blocks'], '<thead><tr><th>Size</th><th>Small</th></tr></thead><tbody><tr><th>Bath</th><td>$65</td></tr></tbody>'), 'The plain-text control must remain an unchanged native table.');

$unsupported = '<table><thead><tr><th>Size</th><th>Small</th></tr></thead><tbody><tr><td colspan="2">Bath<hr>$65</td></tr></tbody></table>';
$fallback = $transformer->transform($unsupported)->toArray();
$check('core/html' === ($fallback['blocks'][0]['blockName'] ?? null) && str_contains($fallback['serialized_blocks'], $unsupported), 'A table with lossy cell markup must stay Custom HTML.');
$check('table_cell_rich_text_loss' === ($fallback['fallbacks'][0]['reason'] ?? null), 'The report must explain why the table stayed Custom HTML.');

$responsive = $transformer->transform(
    '<style>.placeholder{display:none;border-bottom:5px solid green}@media(min-width:900px){.placeholder{display:block}}</style>'
    . '<table><thead><tr><th><span class="placeholder"></span>Size</th><th>Small</th></tr></thead><tbody><tr><th>Bath</th><td>$65</td></tr></tbody></table>'
)->toArray();
$check('core/html' === ($responsive['blocks'][0]['blockName'] ?? null), 'A placeholder that paints at another width is not permanently hidden.');

echo "Table cell pictures passed\n";
