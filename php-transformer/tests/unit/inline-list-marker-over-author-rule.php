<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message, string $actual = ''): void {
    if ( ! $condition ) {
        throw new RuntimeException($message . ' ' . $actual);
    }
};

// An inline list marker outranks every normal author rule, also one that sets it
// through the shorthand. The restated carrier has to be more specific than that
// rule, whichever way round the two are spelled.
$carrier = static function (string $css, string $inline): string {
    $result = (new HtmlTransformer())->transform('<style>' . $css . '</style><ul class="list"><li class="item" style="' . $inline . '"><p>One</p></li><li class="item" style="' . $inline . '"><p>Two</p></li></ul>')->toArray();
    preg_match_all('/([^{}]+)\{' . preg_quote($inline, '/') . '\}/', implode("\n", array_column($result['assets'] ?? array(), 'content')), $matches);
    return trim($matches[1][0] ?? '');
};
$weight = static fn (string $selector): int => substr_count($selector, '.be-inline-geometry-') + substr_count($selector, ':root');

foreach (array(
    'list marker under a list-style shorthand' => array('.list > .item{list-style:inherit}', 'list-style-type:disc'),
    'list-style shorthand over a marker longhand' => array('.list > .item{list-style-type:none}', 'list-style:square'),
) as $case => [$css, $inline]) {
    $selector = $carrier($css, $inline);
    $assert(2 < $weight($selector), 'The inline declaration outranks the author rule: ' . $case, $selector);
}
$assert(2 === $weight($carrier('.list > .item{color:red}', 'list-style-type:disc')), 'An unrelated author rule adds no weight.');
