<?php
declare(strict_types=1);

/**
 * Descendant selectors do not walk the same ancestors again for every element.
 *
 * `.scope a` and `.scope p` ask the same question of every element: is there
 * a `.scope` above it? Siblings share all their ancestors, so one walk answers
 * it for all of them and for both rules. Walking to the root each time cost
 * elements x rules x depth. The number of ancestor class lists read is
 * deterministic, unlike a timing, so it holds on a loaded machine.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;

libxml_use_internal_errors(true);

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if ( ! $condition ) {
        throw new RuntimeException($message . ('' === $detail ? '' : "\n" . $detail));
    }
};

$document = static function (string $body): array {
    $dom = new DOMDocument();
    $dom->loadHTML('<!doctype html><html><body>' . $body . '</body></html>');
    return array( $dom, iterator_to_array($dom->getElementsByTagName('*'), false) );
};

// Twenty links at the bottom of a nest of boxes, checked against rules that
// differ only in their subject. Half of the rules match, half never do.
$read = static function (int $depth) use ($document): int {
    [ $dom ] = $document('<div class="scope">' . str_repeat('<div class="box">', $depth) . str_repeat('<a class="link" href="#">Link</a>', 20) . str_repeat('</div>', $depth) . '</div>');
    $cache = new CssSelectorMatchCache();
    foreach ( array( '.scope a', '.scope [href]', '.scope :not(p)', '.absent a', '.absent [href]', '.absent :not(p)' ) as $text ) {
        $selector = CssSelectorMatcher::parse($text);
        foreach ( $dom->getElementsByTagName('a') as $link ) {
            $cache->matches($link, $text, $selector);
        }
    }
    return $cache->classTokenBuilds + $cache->classTokenHits;
};
$shallow = $read(10);
$deep = $read(80);
// Two contexts, each walked once: 70 more boxes are read twice. Walking for
// every link and rule reads them 120 times.
$assert($deep - $shallow <= 2 * 70, 'Deeper nesting is walked once per selector context, not once per element and rule.', $shallow . ' -> ' . $deep);

// Selector projection visits the subjects in stylesheet order. Once a pass
// spans more than 128 distinct parents, a small whole-cache eviction used to
// make every subsequent pass rebuild every lineage.
final class AncestorReadCountingElement extends DOMElement
{
    public static int $idReads = 0;

    public function getAttribute(string $qualifiedName): string
    {
        if ( 'id' === $qualifiedName ) ++self::$idReads;
        return parent::getAttribute($qualifiedName);
    }
}

$wide = new DOMDocument();
$wide->registerNodeClass(DOMElement::class, AncestorReadCountingElement::class);
$wide->loadHTML('<!doctype html><html><body><main>' . str_repeat('<section><p class="item">Card</p></section>', 192) . '</main></body></html>');
$cache = new CssSelectorMatchCache();
for ( $i = 0; $i < 8; ++$i ) {
    $text = '.missing-' . $i . ' .item';
    $selector = CssSelectorMatcher::parse($text);
    foreach ( $wide->getElementsByTagName('p') as $item ) {
        $assert(! $cache->matches($item, $text, $selector)['matches'], 'An absent ancestor must reject the subject.');
    }
}
$assert(195 === AncestorReadCountingElement::$idReads, 'Successive selectors should read each shallow ancestor once (192 sections plus main, body, and html).', (string) AncestorReadCountingElement::$idReads);

// The remembered answers are the ones a fresh match gives, whatever the
// order of the questions and also when the bound keeps dropping them.
[ $dom, $elements ] = $document(
    '<section class="scope a"><div class="b"><p class="c">One</p><p class="c d">Two</p></div><div class="b x"><div class="a"><p class="c">Three</p></div></div></section>'
    . '<section class="a"><h2 class="lead">Title</h2><div class="b"><p class="c">Four</p></div><div class="scope"><div class="b"><p class="c">Five</p></div></div></section><p class="c">Six</p>'
);
$selectors = array(
    '.scope .c', '.scope p', '.scope *', '.a .b .c', '.a .b p', '.a > .b .c', '.a .b > .c', '.scope .a .c', '.scope .a > .c',
    '.lead + .b .c', '.lead ~ .scope .c', '.b:first-child .c', ':where(.scope) .c', ':is(.a, .x) .c', ':not(.scope) .c',
    'body :not(.b) > .c', '.missing .c', '.scope .missing .c', '.b .scope .c', 'html .c:last-child',
);
foreach ( array( 'forward' => $elements, 'reverse' => array_reverse($elements) ) as $order => $list ) {
    foreach ( array( CssSelectorMatchCache::MAX_ANCESTOR_WALKS, 3 ) as $bound ) {
        $cache = new CssSelectorMatchCache(null, CssSelectorMatchCache::MAX_CANDIDATE_RULES, $bound);
        foreach ( $list as $element ) {
            foreach ( $selectors as $text ) {
                $selector = CssSelectorMatcher::parse($text);
                $assert(CssSelectorMatcher::matches($element, $selector) === $cache->matches($element, $text, $selector), 'A remembered walk answers as a fresh one does (' . $order . ', bound ' . $bound . ').', $text . ' on ' . $element->getNodePath());
            }
        }
    }
}

// clear() follows a change to the document, so nothing is remembered past it.
$cache = new CssSelectorMatchCache();
$selector = CssSelectorMatcher::parse('.late .c');
$last = $elements[ count($elements) - 1 ];
$assert(! $cache->matches($last, '.late .c', $selector)['matches'], 'No .late ancestor exists yet.');
$last->parentNode->setAttribute('class', 'late');
$cache->clear();
$assert($cache->matches($last, '.late .c', $selector)['matches'], 'clear() drops the remembered walks.');

echo "selector-ancestor-walk-scaling: ok\n";
