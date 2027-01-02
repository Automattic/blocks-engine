<?php
/**
 * Scanners that pass inert CSS text in runs stop at every byte that can change
 * their answer: inside strings, comments, escapes, unquoted url() bodies and
 * unbalanced groups they read on as the browser does.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\AuthorCascadeLayerOrder;
use Automattic\BlocksEngine\PhpTransformer\Css\CssNestingFlattener;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssVariableExpander;

$failures = 0;
$same = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ( $expected !== $actual ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}: " . var_export($actual, true) . "\n");
    }
};

foreach ( array(
    '.a{color:red}' => '.a{color:red}',
    '.a{color:red' => '.a{color:red}',
    '.a{b:c}.d' => '.a{b:c}',
    '.a{b:"}' => '.a{b:"}"}',
    '.a{b:\\}' => '.a{b:\\}}',
    '.a{b:url(x{y)}.c{' => '.a{b:url(x{y)}.c{}',
    '@media x{.a{b:c}.d{e:f}' => '@media x{.a{b:c}.d{e:f}}',
    '@media x{.a{b:c}}}.d{e:f}' => '@media x{.a{b:c}}}.d{e:f}',
    '.a[x="}"]{b:c}/* {' => '.a[x="}"]{b:c}/* {*/',
    '.a:not(.b{c:d}' => '',
    '.a{b:c}.d:not(.e{f:g}' => '.a{b:c}',
) as $css => $closed ) {
    $same($closed, CssSyntaxScanner::closedAtEnd($css), 'a sheet is closed where it ends: ' . $css);
}

$values = array( '--a' => '1px', '--b' => 'var(--a) 2px' );
$resolve = static fn (string $name): ?string => $values[$name] ?? null;
foreach ( array(
    ' 3px ' => '3px',
    'var(--b)' => '1px 2px',
    'calc(var( --a ) + var(--none, max(4px, var(--a))))' => 'calc(1px + max(4px, 1px))',
    'var(--none,)' => '',
    'var(--a' => null,
    'var(--none)' => null,
    'var(--a/**/)' => null,
) as $value => $expanded ) {
    $same($expanded, CssVariableExpander::expand($value, $resolve), 'a value expands: ' . $value);
}
$same(null, CssVariableExpander::expand(str_repeat('x', 4097), $resolve), 'an oversized value stays invalid without a reference');

$order = static fn (string $css): string => ( new AuthorCascadeLayerOrder() )->statement($css);
$same('@layer a,b,c;', $order('.x{y:z}@layer a,b;@media print{.q{r:s}@layer no{.t{u:v}}}@layer c{.d{e:f}}'), 'layers register outside of other blocks');
$same('@layer z;', $order('.w-\\{{a:"}@layer no;"}@layer z{}'), 'an escaped or quoted brace opens nothing');

$flat = '.a{color:red;margin:0}.b{content:"{"}';
$same($flat, CssNestingFlattener::flatten($flat), 'a flat sheet has no nested rule');
$same('.a{color:red;}.a[x] .b{margin:0}', str_replace(' .a', '.a', CssNestingFlattener::flatten('.a{color:red;&[x] .b{margin:0}}')), 'a nested rule after a declaration is still found');

$spans = static fn (string $selector): array => array_column(CssSelectorMatcher::functionalTypeSpans($selector), 'name');
$same(array( 'p', 'ul', 'li' ), $spans('.a\\:b[x=":is(i)"]:is(p,.c > ul):not(li)'), 'types are read from functional pseudo-classes only');

if ( $failures > 0 ) {
    exit(1);
}
echo "inert css text passed in runs ok\n";
