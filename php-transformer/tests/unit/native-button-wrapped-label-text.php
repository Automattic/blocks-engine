<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) $failures[] = $message;
};
$button = static function (string $css, string $label): string {
    $html = '<!doctype html><html><head><style>button{padding:12px;border:0}' . $css . '</style></head><body><main><button type="button" class="btn">'
        . $label . '</button></main></body></html>';
    $markup = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    preg_match('/<button[^>]*>/', $markup, $match);
    return $match[0] ?? '';
};
$css = '.box:not(.compact) .label{font-size:16px}.box.compact .label{font-size:14px}';

// core/button drops the outer label box, and with it the subject of its rules.
$assert(str_contains($button($css, '<div class="box compact"><div class="label">Write</div></div>'), 'font-size:14px'), 'A compact label keeps its size.');
$assert(str_contains($button($css, '<div class="box"><div class="label">Write</div></div>'), 'font-size:16px'), 'A regular label keeps its size.');
$assert(str_contains($button($css, '<div class="box compact"><div class="label"><span data-hook="a">Write</span></div></div>'), 'font-size:14px'), 'A label that keeps markup keeps its size.');

// A label the button still renders must not apply a relative size twice.
$assert(! str_contains($button('.label{font-size:.5em}', '<span class="label" data-hook="a">Write</span>'), 'font-size:.5em'), 'A retained label does not compound a relative size.');
$assert(! str_contains($button('.part{font-size:14px}', '<span class="part">Write</span> <span>now</span>'), 'font-size:14px'), 'A partial label does not size the whole button.');

foreach ( $failures as $failure ) fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
if ( $failures ) exit(1);
echo "Native button wrapped label text passed.\n";
