<?php
declare(strict_types=1);

/**
 * Work every wrapper around a large subtree would repeat is done once: reading
 * a stylesheet to its end, summarizing an element's source, and looking for
 * the containing block below it.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\BoxTreeWrapperEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StylesheetAnalysisComposer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, 'page-compile-shared-answers: ' . $message . PHP_EOL);
        exit(1);
    }
};

// A sheet known to be closed is not read again; one left open still is closed.
$sheet = '.a{color:red}/* note */.b{content:"}"}';
CssSyntaxScanner::$sheetsReadToEnd = 0;
$assert($sheet === CssSyntaxScanner::closedAtEnd($sheet) && $sheet === CssSyntaxScanner::closedAtEnd($sheet), 'a closed sheet stays as it is');
$assert(1 === CssSyntaxScanner::$sheetsReadToEnd, 'a closed sheet is read ' . CssSyntaxScanner::$sheetsReadToEnd . ' times');
$assert('.a{color:red}' === CssSyntaxScanner::closedAtEnd('.a{color:red') && '.a{color:red}' === CssSyntaxScanner::closedAtEnd('.a{color:red'), 'an open sheet is closed every time');

$safe = new ReflectionMethod(StylesheetAnalysisComposer::class, 'hasSafeBoundaries');
foreach ( array( '' => true, '.a{}' => true, '.a{' => false, '}{' => false, '/*}*/.a{}' => true, '/*' => false, '/*/' => false, '.a{content:"}"}' => true, '.a{content:"\\"}"}' => true, "'" => false, "'\\'" => false, '"\\' => false, 'a/b{}' => true, '"/*"{}' => true ) as $css => $expected ) {
    $assert($expected === $safe->invoke(null, (string) $css), 'boundaries of ' . $css);
}

// An element's source summary is built once until its markup changes.
$document = new DOMDocument();
$document->loadHTML('<div id="outer" onclick="go()"><section><p>One</p></section></div>', LIBXML_NOERROR);
$outer = $document->getElementById('outer');
$markers = array( 'section' => 'marked' );
SourceDom::$fallbackSummariesBuilt = 0;
$summary = SourceDom::fallbackSummary($outer, $markers);
$assert($summary === SourceDom::fallbackSummary($outer, $markers) && 1 === SourceDom::$fallbackSummariesBuilt, 'an unchanged element is summarized once');
$assert(hash('sha256', SourceDom::safeFallbackHtml($outer, $markers)) === $summary['digest'] && str_contains($summary['excerpt'], 'class="marked"') && ! str_contains($summary['excerpt'], 'onclick'), 'the summary describes the safe markup');
$outer->firstElementChild->setAttribute('title', 'new');
$assert($summary['digest'] !== SourceDom::fallbackSummary($outer, $markers)['digest'] && $summary['digest'] !== SourceDom::fallbackSummary($outer, array())['digest'], 'a change inside the element or other markers give a new summary');

// A wrapper that folds away is told apart from the block's source by its start
// tag: its own markup, which holds everything below it, is never summarized.
$summarized = static function (int $wrappers): int {
    $html = '<div class="inner" style="padding:2px"><p>One</p><p>Two</p></div>';
    for ( $wrapper = 0; $wrapper < $wrappers; ++$wrapper ) {
        $html = '<div class="w' . $wrapper . '">' . $html . '</div>';
    }
    SourceDom::$fallbackSummariesBuilt = 0;
    (new HtmlTransformer())->transform('<html><body><style>.w0{color:red}</style><main><p>Intro</p>' . $html . '</main></body></html>');
    return SourceDom::$fallbackSummariesBuilt;
};
$assert($summarized(1) === $summarized(8), 'folded wrappers are summarized: ' . $summarized(1) . ' summaries with one, ' . $summarized(8) . ' with eight');

// Only a start tag that parsing and sanitizing keep as it is can tell two elements apart.
$document = new DOMDocument();
$document->loadHTML('<body><div id="a" class="x"><b>1</b></div><div id="a" class="x"><b>1</b></div><div id="b" class="x"><b>1</b></div><div id="a" class="x"><b>2</b></div><div id="&lt;" class="x"><b>1</b></div></body>', LIBXML_NOERROR);
$divs = iterator_to_array($document->getElementsByTagName('div'), false);
$digest = SourceDom::fallbackSummary($divs[0], array())['digest'];
SourceDom::$fallbackSummariesBuilt = 0;
$matches = array_map(static fn (DOMElement $div): bool => SourceDom::hasFallbackDigest($div, array(), $digest, $divs[0]), $divs);
$assert(array( true, true, false, false, false ) === $matches && 3 === SourceDom::$fallbackSummariesBuilt, 'the other id alone is refused unread: ' . json_encode($matches) . ', ' . SourceDom::$fallbackSummariesBuilt . ' built');
$divs[0]->setAttribute('id', 'b');
$assert(! SourceDom::hasFallbackDigest($divs[0], array(), $digest, $divs[0]) && SourceDom::hasFallbackDigest($divs[1], array(), $digest, $divs[0]), 'a source changed since is compared by what was summarized');

// A positioned wrapper gives its place to its child when nothing below loses
// its containing block. An item positioned itself answers for all it holds.
$transfers = static function (int $depth, string $position): array {
    $items = '';
    $nodes = array( 'w' => array( 'styles' => array( 'position' => 'relative' ) ), 'c' => array() );
    for ( $item = 0; $item < 30; ++$item ) {
        $items .= '<div data-blocks-engine-node-id="i' . $item . '">' . str_repeat('<div>', $depth) . '<b>x</b>' . str_repeat('</div>', $depth) . '</div>';
        $nodes[ 'i' . $item ] = array( 'styles' => array( 'position' => $position ) );
    }
    $html = '<!doctype html><html><head></head><body><div id="w" data-blocks-engine-node-id="w"><div id="c" data-blocks-engine-node-id="c">' . $items . '</div></div></body></html>';
    $source = new DOMDocument();
    $source->loadHTML($html, LIBXML_NOERROR);
    $evidence = new BoxTreeWrapperEvidence(json_decode(box_tree_fixture_sidecar('index.html', $html, $nodes)['content'], true));
    $evidence->bindSourceDocument($source, $html);
    BoxTreeWrapperEvidence::$containingBlockReads = 0;
    return array( $evidence->positionTransfersTo($source->getElementById('w'), $source->getElementById('c')), BoxTreeWrapperEvidence::$containingBlockReads );
};
$assert(array( true, 30 ) === $transfers(1, 'relative') && array( true, 30 ) === $transfers(12, 'relative'), 'each item is read once, however much it holds: ' . json_encode($transfers(12, 'relative')));
$assert(false === $transfers(1, 'static')[0], 'an unobserved box that may use the wrapper keeps it');

echo 'page-compile-shared-answers: ok' . PHP_EOL;
