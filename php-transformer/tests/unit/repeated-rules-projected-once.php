<?php
/**
 * A page can load one rule in several stylesheets. Its projection is worked
 * out once, and each stylesheet still gets the rule and its selector bindings.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ProjectedSelectorBindings;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};
$html = '<main><div class="hero"><span>One <a href="/x">Two</a></span><p class="lead">Three</p></div></main>';
$sheets = static function (array $styles) use ($html): array {
    $assets = array();
    foreach ( $styles as $path => $css ) {
        $assets[] = array( 'path' => $path, 'content' => $css );
    }
    $result = (new HtmlTransformer())->transform($html, array( 'author_stylesheet_assets' => $assets ))->toArray();

    return array_map(trim(...), array_intersect_key(array_column($result['assets'], 'content', 'path'), $styles));
};

$rules = '.hero > span{color:teal;padding:3px}.hero a{color:salmon}';
$repeated = $sheets(array( 'a.css' => $rules, 'b.css' => $rules, 'c.css' => '@media (min-width:700px){' . $rules . '}' ));
$assert(str_contains($repeated['a.css'], 'color:teal') && str_contains($repeated['a.css'], 'blocks-engine-richtext-'), 'the rule is projected: ' . $repeated['a.css']);
$assert($repeated['a.css'] === $repeated['b.css'], 'a second stylesheet gets the same projection: ' . $repeated['b.css']);
$assert(str_starts_with($repeated['c.css'], '@media (min-width:700px){') && str_contains($repeated['c.css'], 'color:teal'), 'a conditioned copy keeps its condition: ' . $repeated['c.css']);

$other = $sheets(array( 'a.css' => $rules, 'b.css' => str_replace('teal', 'navy', $rules) ));
$assert(str_contains($other['b.css'], 'color:navy') && ! str_contains($other['b.css'], 'color:teal'), 'another declaration is not taken for a repeat: ' . $other['b.css']);

$first = new ProjectedSelectorBindings();
$first->record('.a', '.b');
$first->recordNativeSelector('.n');
$second = new ProjectedSelectorBindings();
$second->record('.c', '.d');
$second->add($first);
$assert(array( array( 'authored' => '.c', 'projected' => '.d' ), array( 'authored' => '.a', 'projected' => '.b' ) ) === $second->all(), 'bindings follow those already recorded');
$assert(array( '.n' ) === $second->nativeSelectors(), 'native selectors come along');

if ( $failures > 0 ) {
    exit(1);
}
echo "repeated rules projected once ok\n";
