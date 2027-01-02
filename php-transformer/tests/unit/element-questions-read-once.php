<?php
/** What is asked about one element again and again reads its rules, its document or its identity once. */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$document = new DOMDocument();
$document->loadHTML('<body class="theme"><div class="row"><p class="item" id="a">One</p></div></body>');
$item = $document->getElementById('a') ?? throw new RuntimeException('The fixture has no item.');

// A detached element's rules are matched for the first question only. A clone
// of it, and the same element after an invalidation, are matched anew.
$rules = array();
for ( $index = 0; $index < 20; ++$index ) {
    $selector = ($index % 2 ? '.absent' : '.card') . ' .item';
    $rules[] = array( 'selector' => $selector, 'declarations' => array( 'margin-top' => $index . 'px' ) );
}
$state = new SourceStyleResolutionState();
$state->installStylesheetAnalysis(array(), array(
    'static' => $rules, 'conditional' => array(), 'navigation_state' => array(), 'reveal_state' => array(),
    'image_shape' => array(), 'pseudo' => array(), 'custom_properties' => array(),
));
$card = $document->createElement('div');
$card->setAttribute('class', 'card');
$detached = $card->appendChild($item->cloneNode(true));
$assert($detached instanceof DOMElement && ! $detached->isConnected, 'The fixture element is detached.');
$cache = $state->selectorMatchCache;
$work = static fn (): int => $cache->matchHits + $cache->matchMisses + $cache->ancestorRejections;
$matched = $state->matchingRules($detached, 'static');
$first = $work();
$assert(10 === count($matched) && $first >= 20, 'The first question matches every candidate.');
for ( $ask = 0; $ask < 5; ++$ask ) {
    $assert($matched === $state->matchingRules($detached, 'static'), 'The answer stays the same.');
    $assert($matched === $state->matchingRules($detached, 'static-conditional'), 'So does the one made of it.');
}
$assert($first === $work(), 'Later questions match nothing again: ' . $work());
$clone = $detached->cloneNode(true);
$assert($clone instanceof DOMElement && array() === $state->matchingRules($clone, 'static'), 'A clone outside the card takes none of its rules.');
$card->setAttribute('class', 'plain');
$state->invalidateSelectorMatches();
$assert(array() === $state->matchingRules($detached, 'static'), 'An invalidation drops a detached element\'s rules too.');

// A list of selectors asked about one element identifies it for the first one
// only. The second pass finds every result, so nothing else is looked up.
$cache = new CssSelectorMatchCache();
$pass = static function () use ($cache, $item, $assert): int {
    $before = $cache->connectedElementKeyBuilds + $cache->connectedElementKeyHits;
    foreach ( range(1, 50) as $index ) {
        $selector = '.row > .item:not(.n' . $index . '):first-child';
        $assert($cache->matches($item, $selector, CssSelectorMatcher::parse($selector))['matches'], 'The item matches.');
    }
    return $cache->connectedElementKeyBuilds + $cache->connectedElementKeyHits - $before;
};
$pass();
$lookups = $pass();
$assert($lookups <= 1, 'The element was identified for every selector: ' . $lookups);

echo "element-questions-read-once: ok\n";
