<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\ElementPresentationResolverFixture;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerInterface;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognitionResult;

$registryDocument = new DOMDocument();
$registryDocument->loadHTML('<div></div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
$registryElement = $registryDocument->getElementsByTagName('div')->item(0);
$registry = new PatternRecognizerRegistry(array(
    new class implements PatternRecognizerInterface {
        public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
        {
            return 'div' === strtolower($element->tagName) ? new PatternRecognitionResult(array('blockName' => 'core/group')) : null;
        }
    },
));
$registryContext = new PatternContext(
    new ElementPresentationResolverFixture(static fn (DOMElement $element): array => array())
);
$assert($registryElement instanceof DOMElement, 'pattern registry fixture element parses');
$assert('core/group' === ($registry->firstMatch($registryElement, $registryContext)?->block()['blockName'] ?? null), 'pattern registry returns the first recognizer match');

fwrite(STDOUT, "pattern-registry contract passed.\n");
