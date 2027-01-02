<?php
declare(strict_types=1);

/**
 * Selectors of one page repeat a few compounds (a route gate, a block class)
 * and its elements inherit from the same few ancestors. Each is read once.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TypographyResolver;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'repeated-css-syntax-read-once: ' . $message . PHP_EOL);
        exit(1);
    }
};

// A gate that every selector carries, and the selectors nested in it, are parsed once.
$gate = ':where(:root.route-a:not(.route-b, [data-view="c"])) .list ';
CssSelectorMatcher::parse($gate . '.warm');
CssSelectorMatcher::$compoundParses = 0;
for ( $item = 0; $item < 100; ++$item ) {
    $parsed = CssSelectorMatcher::parse($gate . ".item-{$item}");
}
$assert(100 === CssSelectorMatcher::$compoundParses, '100 selectors with one new compound each parsed ' . CssSelectorMatcher::$compoundParses . ' compounds');
$assert($parsed['rightmost_compound_span'] === array( 'start' => strlen($gate), 'end' => strlen($gate) + 8 ), 'the span of a selector counts from its own start');
// The same compound at two places keeps the place of each.
$typed = CssSelectorMatcher::parse('a:hover')['type_spans'][0];
$later = CssSelectorMatcher::parse('.menu  a:hover');
$assert(array( 'start' => 0, 'end' => 1, 'name' => 'a', 'compound' => 0 ) === $typed, 'a type at the start of a selector');
$assert(array( 'start' => 7, 'end' => 8, 'name' => 'a', 'compound' => 1 ) === $later['type_spans'][0], 'a type after an ancestor');
$assert(array( 'start' => 8, 'end' => 14 ) === $later['pseudo_state_suffix_span'], 'a state suffix after an ancestor');

// A group read as a whole closes where reading it unit by unit does.
foreach ( array(
    array( '(a(b)[c])d', 0, 8 ),
    array( '[title="a)]"]', 0, 12 ),
    array( '"a\'(b"c', 0, 5 ),
    array( '(/* ) */)', 0, 8 ),
    array( '(a / b)', 0, 6 ),
    array( '(\\))', 0, 3 ),
    array( 'url(a"b(c)d', 3, 9 ),
    array( 'url("a)")', 3, 8 ),
    array( '([)]', 0, 3 ),
    array( '(a', 0, null ),
    array( '"a', 0, null ),
) as [$value, $open, $close] ) {
    $assert($close === CssSyntaxScanner::matchingClose($value, $open), "the group of {$value} closes at " . json_encode(CssSyntaxScanner::matchingClose($value, $open)));
}
$assert(array( 'a:b(;)', 'c:";"', 'd:[', ']' ) === CssValueSplitter::splitTopLevel('a:b(;);c:";";d:[;]', array( ';' )), 'square brackets do not shield a delimiter');
$assert(array( 'a:b( c)' ) === CssValueSplitter::splitTopLevel('a:b(/*;*/c);', array( ';' )), 'a comment in a function reads as one space');

// A block without nested blocks lists the same statements as one that has some.
$statements = static function (string $css): array {
    $tree = new CssRuleTree($css);
    $texts = array();
    foreach ( $tree->rules() as $rule ) {
        foreach ( $tree->rules($rule['boundary']) as $inner ) {
            $texts[] = trim(substr($css, $inner['start'], $inner['end'] - $inner['start'] + 1));
        }
    }
    return $texts;
};
$body = 'color:red;background:url(a;b);content:";}";width:calc(1px + (2px));';
$assert(array( 'color:red;', 'background:url(a;b);', 'content:";}";', 'width:calc(1px + (2px));' ) === $statements('.a{' . $body . '}'), 'statements of a flat block: ' . json_encode($statements('.a{' . $body . '}')));
$assert(array_merge($statements('.a{' . $body . '}'), array( '&:hover{x:y}' )) === $statements('.a{' . $body . '&:hover{x:y}}'), 'statements of a block with a nested rule');

// One walk up the ancestors answers for every inherited property.
$steps = array();
foreach ( array(
    1 => 'color:#111',
    5 => 'color:#111;font-size:20px;font-weight:700;line-height:30px;letter-spacing:1px',
) as $properties => $declarations ) {
    TypographyResolver::$inheritedTypographySteps = 0;
    ( new HtmlTransformer() )->transform(
        '<main>' . str_repeat('<div class="wrap">', 12) . '<p style="' . $declarations . '">Text</p>' . str_repeat('</div>', 12) . '</main>',
        array( 'static_css' => '.wrap{padding:1px}' )
    );
    $steps[$properties] = TypographyResolver::$inheritedTypographySteps;
}
$assert($steps[1] > 0 && $steps[5] === $steps[1], 'more inherited properties should not read the ancestors again: ' . json_encode($steps));

echo 'repeated-css-syntax-read-once: ok ' . json_encode($steps) . PHP_EOL;
