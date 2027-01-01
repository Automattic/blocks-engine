<?php
declare(strict_types=1);

/**
 * A `span` its own rules make a box (an inline block, a block, out of flow) is
 * the paragraph of its text, without a group around it: the amount and the
 * currency of a price each are one box in the source. A `span` in a line, at
 * any width, and one around other elements keep their group.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $css, string $amount = '30'): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
        . '<ul class="cards"><li class="card"><h2>Notebook</h2><div class="price"><span class="sign">€</span><span class="amount">' . $amount . '</span><span class="spoken">30 euros</span></div><p>Three months</p></li></ul>'
        . '<p>Outro</p></main></body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.cards{list-style:none;padding:0}.card{display:grid}.price{color:#333;white-space:nowrap}.sign{font-size:18px;vertical-align:top}span.amount{font-size:70px}' . $css),
    )))->toArray()['serialized_blocks'];
};
$paragraph = static fn (string $class, string $markup): bool => 1 === preg_match('/<p [^>]*class="[^"]*\b' . $class . '\b/', $markup);
$group = static fn (string $class, string $markup): bool => 1 === preg_match('/<div [^>]*class="wp-block-group [^"]*\b' . $class . '\b/', $markup);

$failures = array();
$boxes = '.sign,.amount{display:inline-block}.spoken{position:absolute;width:1px;height:1px;overflow:hidden}';
$markup = $compile($boxes);
foreach (array('sign', 'amount', 'spoken') as $class) {
    if (! $paragraph($class, $markup) || $group($class, $markup)) $failures[] = "the box `{$class}` is a group around its text";
}
if (! $group('price', $markup)) $failures[] = 'the row of the price lost its box';
if ($paragraph('amount', $compile($boxes . '@media(max-width:600px){.amount{display:inline}}'))) $failures[] = 'a span that is part of a line on phones lost its group';
if ($paragraph('amount', $compile($boxes . '@media(max-width:600px){.amount{display:flex}}'))) $failures[] = 'a span that lays out its text on phones lost its group';

if (array() !== $failures) {
    fwrite(STDERR, "inline-text-box-paragraph:\n- " . implode("\n- ", $failures) . "\n" . $markup . "\n");
    exit(1);
}
echo "inline-text-box-paragraph: ok\n";
