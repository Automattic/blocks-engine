<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$transformer = new HtmlTransformer();
$directives = array('interactive', 'context', 'bind--title', 'on--click', 'init', 'watch', 'text', 'class--active', 'style--color', 'each', 'router-region');
foreach ($directives as $index => $directive) {
    $name = ($index % 2 ? 'DATA-WP-' : 'data-wp-') . $directive;
    $value = array('', '=sample', '="sample > text"', "='sample > text'")[$index % 4];
    $attributes = ' title="a > b" data-hook="keep" ' . $name . $value;
    $fallback = '<form method="post" action="/submit"' . $attributes . '><input name="q"></form>';
    $safe = SourceDom::safeFallbackHtmlString($fallback);
    $assert(false === stripos($safe, 'data-wp-') && str_contains($safe, 'data-hook="keep"'), 'the string fallback sanitizer drops ' . $directive);
    foreach (array('html' => $fallback, 'paragraph' => '<p>See <a href="/help"' . $attributes . '>Help</a></p>', 'details' => '<details><summary' . $attributes . '>More</summary><p>Copy</p></details>') as $block => $source) {
        $markup = $transformer->transform($source)->toArray()['serialized_blocks'];
        $assert(str_contains($markup, '<!-- wp:' . $block) && false === stripos($markup, 'data-wp-') && str_contains($markup, 'data-hook="keep"'), $block . ' keeps passive hooks but drops ' . $directive);
    }
}
echo "Source Interactivity attributes passed\n";
