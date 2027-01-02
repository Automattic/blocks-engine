<?php
/**
 * The match cache keeps the element it keyed last, for a caller that asks about
 * one element for a whole list of selectors. What it keeps must not outlive the
 * document state, the bound keys or the element it belongs to.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};
$document = new DOMDocument();
$document->loadHTML('<html><body><div class="x"><p id="a" class="one">A</p></div><div class="y"><p id="b" class="two">B</p></div></body></html>');
$a = $document->getElementById('a');
$b = $document->getElementById('b');
$cache = new CssSelectorMatchCache();
$matches = static fn (DOMElement $element, string $selector): bool => $cache->matches($element, $selector, CssSelectorMatcher::parse($selector))['matches'];

foreach ( array( 1, 2 ) as $round ) {
    $assert($matches($a, '.one') && $matches($a, 'p:first-child') && $matches($a, '.x .one') && ! $matches($a, '.two'), 'one element is asked about for a list, round ' . $round);
    $assert($matches($b, '.two') && ! $matches($b, '.one') && ! $matches($b, '.x .two') && $matches($b, '.y > .two'), 'the next element gets its own answers, round ' . $round);
}
$key = $cache->elementKey($b);
$assert($key === $cache->elementKey($b) && $key !== $cache->elementKey($a) && $key === $cache->elementKey($b), 'each element keeps its key');

// Another class, and another parent, count once the cache is cleared.
$b->setAttribute('class', 'one');
$document->getElementsByTagName('div')->item(0)->appendChild($b);
$cache->clear();
$assert($matches($b, '.one') && ! $matches($b, '.two') && $matches($b, '.x .one') && ! $matches($b, 'p:first-child'), 'a cleared cache reads the element again');

// Keys a caller binds replace the one kept for the same element.
$cache->clear();
$cache->elementKey($a);
$cache->elementKey($a);
$cache->bindElementKeys(array( $b, $a ), 'page:');
$assert('page:1' === $cache->elementKey($a) && 'page:0' === $cache->elementKey($b), 'a bound list replaces the kept key');
$other = new CssSelectorMatchCache();
$other->elementKey($a);
$other->elementKey($a);
$other->bindElementKey($a, 'mine');
$assert('mine' === $other->elementKey($a), 'so does a single bound key');

// A detached element is known by its wrapper only, and connects under another key.
$detached = $document->createElement('p');
$loose = $other->elementKey($detached);
$assert($loose === $other->elementKey($detached), 'a detached element keeps its key');
$document->getElementsByTagName('body')->item(0)->appendChild($detached);
$assert($loose !== $other->elementKey($detached), 'and gets another one once it is connected');

// Answers about one ancestor add up, whichever selector asked first.
$assert($matches($a, '.x .one') && ! $matches($a, '.y .one') && ! $matches($a, '#none .one') && $matches($a, 'body .x p') && ! $matches($a, '.y .one'), 'ancestor answers stay apart');

if ( $failures > 0 ) {
    exit(1);
}
echo "selector match element kept ok\n";
