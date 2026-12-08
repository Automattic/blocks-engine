<?php
/**
 * A product price's painted text skips descendants the source hides (#8219).
 * Price candidates nest, and the detail-page scan revisits every candidate at
 * each enclosing scope up to <body>. Resolving visibility by scanning every
 * author rule for every visited element, on a captured builder stylesheet,
 * took most of a 26-page import's compose phase.
 *
 * The contract: each element's visibility is resolved once per document, and
 * only selectors whose subject the element could match are parsed and
 * matched. The painted text is unchanged.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ProductDetailPageEvidence;

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$depth = 40;
$unrelated = 1000;
$css = '';
for ($i = 0; $i < $unrelated; ++$i) $css .= '.builder-' . $i . '{width:' . $i . 'px;overflow:hidden}';
$css .= '.a11y{clip:rect(0,0,0,0);height:1px;overflow:hidden;position:absolute;width:1px}';

$markup = '<span class="amount">£40.00</span><span class="a11y">Price</span>';
for ($level = 0; $level < $depth; ++$level) $markup = '<div class="wrap-' . $level . '">' . $markup . '</div>';
$document = new DOMDocument();
$document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $markup . '</body></html>', LIBXML_NOERROR);
$wrappers = array();
foreach ($document->getElementsByTagName('div') as $div) $wrappers[] = $div;

$hiddenBoxTest = new ReflectionMethod(ProductDetailPageEvidence::class, 'hiddenBoxTest');
$paintedText = new ReflectionMethod(ProductDetailPageEvidence::class, 'paintedText');
$hidden = $hiddenBoxTest->invoke(null, array(array('kind' => 'css', 'path' => 'shop.css', 'content' => $css)));

// Every wrapper is a price candidate at every enclosing scope.
for ($scope = 0; $scope < $depth; ++$scope) {
    foreach (array_slice($wrappers, $scope) as $wrapper) {
        $assert('£40.00' === trim($paintedText->invoke(null, $wrapper, $hidden)), 'A visually hidden label is not painted text.');
    }
}

$state = (new ReflectionFunction($hidden))->getStaticVariables();
$verdicts = $state['verdicts'] ?? null;
$assert($verdicts instanceof SplObjectStorage, 'Visibility verdicts are kept per element.');
$visited = $depth + 1; // Wrappers below the outermost, plus both spans.
$assert(count($verdicts) <= $visited, sprintf('Each element is resolved once (%d elements, %d verdicts).', $visited, count($verdicts)));

$parsed = (new ReflectionFunction($state['resolve']))->getStaticVariables()['parsed'] ?? null;
$assert($parsed instanceof ArrayObject, 'The resolver parses selectors once.');
$assert(array('.a11y') === array_keys($parsed->getArrayCopy()), 'Only selectors whose subject an element carries are matched: ' . json_encode(array_slice(array_keys($parsed->getArrayCopy()), 0, 5)));

echo "product-price-hidden-label-work-bound: {$assertions} assertions passed\n";
