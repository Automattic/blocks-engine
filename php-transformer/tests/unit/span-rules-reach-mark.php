<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A styled `<span>` in rich text becomes a `<mark>` that states its text style.
// What the mark does not state must still come from the source's `span` rule.
$cases = array(
    'position' => array( 'h1 span{position:relative;white-space:nowrap}', 'position:relative', true ),
    'drawn line' => array( 'h1 span{color:red}h1 span:after{content:"";background:blue}', 'background:blue', true ),
    'opacity' => array( 'h1 span{color:red}@media(max-width:600px){h1 span{opacity:.5}}', 'opacity:.5', true ),
    'text style only' => array( 'h1 span{color:red}', '', false ),
);
foreach ( $cases as $name => [ $css, $declaration, $reaches ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>' . $css . '</style></head><body><main><h1>Big <span>news</span> today</h1></main></body></html>')->toArray();
    $document = new DOMDocument();
    $document->loadHTML('<body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
    $mark = $document->getElementsByTagName('mark')->item(0);
    if ( ! $mark instanceof DOMElement || $reaches !== $mark->hasAttribute('class') ) {
        throw new RuntimeException("$name: unexpected mark in " . $result['serialized_blocks']);
    }
    if ( ! $reaches ) {
        continue;
    }
    preg_match_all('/([^{}]*)\{[^{}]*' . $declaration . '/', implode('', array_column($result['assets'], 'content')), $rules);
    $matched = array_filter($rules[1], static fn (string $selector): bool => CssSelectorMatcher::matches($mark, CssSelectorMatcher::parse(preg_replace('/::?after\s*$/', '', trim($selector))))['matches']);
    if ( array() === $matched ) {
        throw new RuntimeException("$name: no `$declaration` rule reaches the mark.");
    }
}

echo "Span rules reach mark passed\n";
