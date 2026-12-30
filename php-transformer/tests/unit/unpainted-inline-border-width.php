<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) $failures[] = $message;
};
$transform = static function (string $css, string $attributes): string {
    $html = '<!doctype html><html><head><style>.card{border-color:#fff;padding:8px}' . $css . '</style></head><body><main><article class="card" '
        . $attributes . '><p>First</p><p>Second</p></article></main></body></html>';
    return (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
};

// Core turns an inline border-width into a solid border; the source draws none.
$assert(! str_contains($transform('', 'style="border-width:1px"'), 'border-width'), 'A width no rule gives a style is not carried.');
$assert(! str_contains($transform('article{border:0}', 'style="border-width:1px"'), 'border-width'), 'A borderless reset does not give the width a style.');
$assert(! str_contains($transform('', 'style="border-top-width:1px"'), 'border-top-width'), 'A side width with no style is not carried.');

// Any declared style keeps the authored width.
$assert(str_contains($transform('', 'style="border-width:1px;border-style:solid"'), 'border-width:1px'), 'An inline style keeps the width.');
$assert(str_contains($transform('article{border-style:dashed}', 'style="border-width:1px"'), 'border-width:1px'), 'A stylesheet style keeps the width.');
$assert(str_contains($transform('@media (min-width:600px){article{border:2px solid}}', 'style="border-width:1px"'), 'border-width:1px'), 'A conditional shorthand style keeps the width.');
$assert(str_contains($transform('article{border-style:var(--edge)}', 'style="border-width:1px"'), 'border-width:1px'), 'An unresolved style keeps the width.');

foreach ( $failures as $failure ) fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
if ( $failures ) exit(1);
echo "Unpainted inline border width passed.\n";
