<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// A checklist outside a form keeps its boxes; their submit values are not text.
$markup = (new HtmlTransformer())->transform('<main><h1>Pack</h1><ul>'
    . '<li><label><input type="checkbox" value="0"> <span>Towel</span></label></li>'
    . '<li><label><input type="checkbox" checked> <span>Water bottle</span></label></li>'
    . '</ul></main>')->toArray()['serialized_blocks'];
$assert(2 === substr_count($markup, '<input type="checkbox"'), 'Both checkboxes are kept.');
$assert(1 === substr_count($markup, ' checked>'), 'The ticked one stays ticked.');
$assert(str_contains($markup, 'value="0"> <span>Towel</span>'), 'The space between a box and its caption stays.');
$assert(!str_contains($markup, 'Towel: 0'), 'A submit value does not become text.');

echo "ok\n";
