<?php
declare(strict_types=1);

/**
 * RestatedArmSourceMatches answers whether a restated arm matches outside
 * one wrapper. It checks an element against an arm once however many
 * wrappers ask, reads the document once per cache revision, and answers as
 * a full scan of the token holders' subtrees would.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RestatedArmSourceMatches;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, "restated-arm-source-matches: {$message}\n");
        exit(1);
    }
};
$load = static function (string $body): DOMDocument {
    $document = new DOMDocument();
    $document->loadHTML('<html><body>' . $body . '</body></html>', LIBXML_NOERROR);
    return $document;
};
$ask = static fn (RestatedArmSourceMatches $matches, DOMElement $wrapper, string $arm, array $tokens, int $budget = 1000): bool => $matches->matchesOutside($wrapper, $arm, CssSelectorMatcher::parse($arm), $tokens, $budget);

// Every peer asks the same arm; each element is checked at most once.
$document = $load(str_repeat('<div class="col"><div class="inner"><p class="item">a</p><p class="item">b</p></div></div>', 20));
$wrappers = iterator_to_array((new DOMXPath($document))->query('//div[@class="col"]'), false);
$cache = new CssSelectorMatchCache();
$matches = new RestatedArmSourceMatches($cache);
foreach ($wrappers as $wrapper) $assert(! $ask($matches, $wrapper, '.col.inner .item', array('.col')), 'no element carries both classes');
$assert(40 >= $matches->checks && 1 === $matches->indexBuilds, "peers should share one scan ({$matches->checks} checks, {$matches->indexBuilds} indexes)");
foreach ($wrappers as $wrapper) $assert(! $ask($matches, $wrapper, '.col > :where(b)', array('.col')), 'no holder has such a child');
$assert(40 + 80 >= $matches->checks, "a subject without a class is checked once per element below a holder ({$matches->checks} checks)");

// An id only the wrapper carries leaves nothing outside it to check.
$wrappers[0]->setAttribute('id', 'one');
$cache->clear();
$before = $matches->checks;
$assert(! $ask($matches, $wrappers[0], '#one.inner .item', array('.col', '#one')), 'the id is the wrapper\'s alone');
$assert($before === $matches->checks && 2 === $matches->indexBuilds, 'a cleared cache re-reads the document, and a unique id needs no check');

// A match inside the asking wrapper does not count; for a peer it does.
$document = $load('<div class="col" id="a"><p class="col item">x</p></div><div class="col" id="b"><p class="item">y</p></div><p class="item late">z</p>');
$byId = static fn (string $id): DOMElement => (new DOMXPath($document))->query('//*[@id="' . $id . '"]')->item(0);
$matches = new RestatedArmSourceMatches(new CssSelectorMatchCache());
$assert(! $ask($matches, $byId('a'), '.col.item', array('.col')), 'the wrapper\'s own subtree is not outside it');
$assert($ask($matches, $byId('b'), '.col.item', array('.col')), 'a match in a peer is outside this wrapper');
$assert($ask($matches, $byId('b'), '.col.item', array('.col')), 'a known match still answers');
$assert(! $ask($matches, $byId('a'), '.col.item', array('.col')), 'and still not for the wrapper around it');

// Only elements at or below a token holder count.
$assert(! $ask($matches, $byId('a'), '.late', array('.col')), 'a match below no token holder does not count');
$assert($ask($matches, $byId('a'), '.item', array('.col')), 'one below a holder does');

// The budget counts elements outside the wrapper, once per holder above them.
$assert(! $ask($matches, $byId('a'), '.missing', array('.col'), 2) && $ask($matches, $byId('a'), '.missing', array('.col'), 1), 'two elements outside the first wrapper are at or below a holder');
$assert(! $ask($matches, $byId('b'), '.missing', array('.col'), 3) && $ask($matches, $byId('b'), '.missing', array('.col'), 2), 'a nested holder is counted under its own token too');

// An element added elsewhere is seen; elements a fold detached inside the wrapper are not a change.
$fragment = $document->createElement('p');
$fragment->setAttribute('class', 'col fresh');
$byId('b')->appendChild($fragment);
$assert($ask($matches, $byId('a'), '.col.fresh', array('.col')), 'an element added outside the wrapper is indexed');
$builds = $matches->indexBuilds;
$wrapper = $byId('a');
$wrapper->removeChild($wrapper->firstElementChild);
$assert(! $ask($matches, $wrapper, '.missing', array('.col')) && $builds === $matches->indexBuilds, 'a change inside the wrapper keeps the index');

echo "restated-arm-source-matches: ok\n";
