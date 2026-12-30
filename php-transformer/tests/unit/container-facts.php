<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ContainerFacts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ConversionElement;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

function expectFact(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

foreach (array(8, 32, 96) as $depth) {
    $document = HtmlSerialization::parseFragment(str_repeat('<div>', $depth) . '<span></span>' . str_repeat('</div>', $depth), ConversionElement::class);
    $facts = ContainerFacts::install($document);
    try {
        foreach ($document->getElementsByTagName('div') as $node) {
            expectFact(!ContainerFacts::mayHave($node, ContainerFacts::CAROUSEL | ContainerFacts::DISCLOSURE), 'Empty subtree was not rejected');
        }
        expectFact($depth === $facts->visits(), 'Each descendant should be inspected once, independent of nesting depth');
    } finally {
        ContainerFacts::release($document);
    }
}

$document = HtmlSerialization::parseFragment('<main><div><span></span></div><section></section><aside><p><b></b></p></aside></main>', ConversionElement::class);
$root = $document->documentElement;
$source = $document->getElementsByTagName('div')->item(0);
$destination = $document->getElementsByTagName('section')->item(0);
$control = $document->getElementsByTagName('span')->item(0);
expectFact($root instanceof ConversionElement && $source instanceof ConversionElement && $destination instanceof ConversionElement && $control instanceof ConversionElement, 'Conversion nodes must observe edits');
$facts = ContainerFacts::install($document, static fn (DOMElement $element): bool => $element->hasAttribute('data-target'));
try {
    expectFact(!ContainerFacts::mayHave($source, ContainerFacts::DISCLOSURE | ContainerFacts::RUNTIME_TARGET), 'Initial facts should be negative');
    expectFact(!ContainerFacts::mayHave($destination, ContainerFacts::DISCLOSURE | ContainerFacts::RUNTIME_TARGET), 'Empty destination should be negative');
    expectFact(ContainerFacts::has($root, ContainerFacts::DISCLOSURE) === false, 'Prime the full ancestor and sibling summaries');
    $visits = $facts->visits();
    $control->setAttribute('aria-expanded', 'false');
    $control->setAttribute('data-target', 'yes');
    expectFact(ContainerFacts::has($root, ContainerFacts::DISCLOSURE) === true, 'A changed descendant must invalidate all ancestors');
    expectFact($visits + 4 === $facts->visits(), 'Unchanged siblings must not be rescanned internally');
    expectFact(ContainerFacts::has($source, ContainerFacts::DISCLOSURE) === true, 'A new disclosure attribute must be observed');
    expectFact(ContainerFacts::has($source, ContainerFacts::RUNTIME_TARGET) === true, 'A new runtime target must be observed');
    expectFact(ContainerFacts::has($control, ContainerFacts::DISCLOSURE) === false, 'A root is not its own descendant');
    $destination->appendChild($control);
    expectFact(ContainerFacts::has($source, ContainerFacts::DISCLOSURE) === false, 'A move must invalidate the old ancestry');
    expectFact(ContainerFacts::has($destination, ContainerFacts::DISCLOSURE) === true, 'A move must invalidate the new ancestry');
    $control->removeAttribute('data-target');
    expectFact(ContainerFacts::has($destination, ContainerFacts::RUNTIME_TARGET) === false, 'Removing a target must be observed');
    $destination->replaceChild($document->createElement('input'), $control);
    expectFact(ContainerFacts::has($destination, ContainerFacts::DISCLOSURE) === false, 'Replacing a node must remove its evidence');
    expectFact(ContainerFacts::has($destination, ContainerFacts::ENTRY) === true, 'Replacing a node must add its new evidence');
    $destination->replaceChild($control, $destination->firstElementChild);
    expectFact(ContainerFacts::has($destination, ContainerFacts::DISCLOSURE) === true, 'Restoring temporary edits must also invalidate facts');

    $classifier = new SourceElementClassifier();
    expectFact(!$classifier->hasResponsiveMediaAlternatives($destination), 'An ordinary subtree has no media alternatives');
    $picture = $destination->appendChild($document->createElement('picture'));
    $picture->appendChild($document->createElement('source'))->setAttribute('srcset', 'wide.png');
    expectFact($classifier->hasResponsiveMediaAlternatives($destination), 'The recognizer should see a newly added media source');
    $destination->removeChild($picture);
    expectFact(!$classifier->hasResponsiveMediaAlternatives($destination), 'The recognizer should see that the source was removed');
} finally {
    ContainerFacts::release($document);
}
expectFact(ContainerFacts::has($destination, ContainerFacts::DISCLOSURE) === null, 'Standalone questions should use the live fallback');
