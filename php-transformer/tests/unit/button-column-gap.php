<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A phone rule that changes only a button's column gap wins over the gap of an
// earlier rule, wherever the engine states that gap again with more weight.
$result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.services button{display:flex;gap:12px}'
    . '@media(max-width:820px){.services button{display:grid;grid-template-columns:60px 1fr;gap:10px 18px}}'
    . '@media(max-width:660px){.services button{grid-template-columns:42px 1fr;column-gap:13px}}</style></head><body><main><div class="services">'
    . '<button type="button"><svg viewBox="0 0 9 9"><path d="M0 0h9v9z"/></svg><span>Corte</span></button><button type="button"><svg viewBox="0 0 9 9"><path d="M0 0h9v9z"/></svg><span>Barba</span></button></div></main></body></html>')->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
preg_match_all('/([^{}]+)\{[^{}]*(gap:10px 18px|column-gap:13px)[^{}]*\}/', $css, $rules, PREG_SET_ORDER);
$selectors = array('gap:10px 18px' => array(), 'column-gap:13px' => array());
foreach ($rules as [, $selector, $declaration]) $selectors[$declaration][] = preg_replace('/^.*:root|\s+/', '', $selector);
if (2 > count($selectors['gap:10px 18px']) || $selectors['gap:10px 18px'] !== $selectors['column-gap:13px']) {
    throw new RuntimeException('Every rule that states the gap must be followed by one with the phone column gap: ' . json_encode($selectors));
}
echo "button column gap: passed\n";
