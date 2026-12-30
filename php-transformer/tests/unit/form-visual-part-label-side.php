<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgSanitizer;

$icon = '<svg viewBox="0 0 10 10"><path d="M0 0L10 10"/></svg>';
$document = new DOMDocument();
$document->loadHTML('<form>
    <button> ' . $icon . '<span>Send</span></button>
    <button> <span>Send</span>' . $icon . '</button>
    <button><span>' . $icon . '</span> Send <span>' . $icon . '</span></button>
    <button> ' . $icon . ' </button>
</form>', LIBXML_NOERROR | LIBXML_NOWARNING);
$builder = new FormPresentationGraphBuilder(
    sanitizeInlineSvgMarkup: static fn (DOMElement $svg): string => $svg->ownerDocument->saveXML($svg)
);
$graph = $builder->build($document->getElementsByTagName('form')->item(0), array());
$expected = array('before', 'after', 'before', 'after', 'before');
$actual = array_map(static fn (array $part): mixed => $part['label_side'] ?? null, $graph['visual_parts']);
if ($expected !== $actual) {
    fwrite(STDERR, 'FAIL: visual parts record their side of the first label text: ' . json_encode($actual) . PHP_EOL);
    exit(1);
}
FormPresentationGraphBuilder::assertValid($graph);
foreach (array(null, 'leading', 1) as $invalid) {
    $bad = $graph;
    if (null === $invalid) {
        unset($bad['visual_parts'][0]['label_side']);
    } else {
        $bad['visual_parts'][0]['label_side'] = $invalid;
    }
    try {
        FormPresentationGraphBuilder::assertValid($bad);
    } catch (InvalidArgumentException) {
        continue;
    }
    fwrite(STDERR, 'FAIL: validator accepted a missing or invalid label_side' . PHP_EOL);
    exit(1);
}
$sanitizingBuilder = new FormPresentationGraphBuilder(sanitizeInlineSvgMarkup: SvgSanitizer::fromElement(...));
foreach (array('<!-- <path/> -->', '<![CDATA[<path/>]]>', '<title>Nested title</title>', '<?artwork note?>') as $annotation) {
    $bad = $graph;
    $bad['visual_parts'][0]['markup'] = '<svg><desc>' . $annotation . '</desc><path d="M0 0L10 10"/></svg>';
    $document->loadHTML('<form><button>' . $bad['visual_parts'][0]['markup'] . 'Send</button></form>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $sanitized = $sanitizingBuilder->build($document->getElementsByTagName('form')->item(0), array());
    $markup = $sanitized['visual_parts'][0]['markup'] ?? '';
    if (!str_contains($markup, 'd="M0 0L10 10"') || str_contains($markup, $annotation)) {
        throw new RuntimeException('DOM-derived form artwork must retain the path without the raw annotation.');
    }
    try {
        FormPresentationGraphBuilder::assertValid($bad);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('A raw visual part with non-text description content was accepted.');
}
// The saved button leaves the page's sprite behind, so its icon holds the symbol's shapes.
$document->loadHTML('<form><button>Send <svg><use href="#arrow"></use></svg></button></form><svg><symbol id="arrow" viewBox="0 0 24 24"><path d="M3 12h18"/></symbol></svg>', LIBXML_NOERROR | LIBXML_NOWARNING);
$sprite = $sanitizingBuilder->build($document->getElementsByTagName('form')->item(0), array());
$markup = $sprite['visual_parts'][0]['markup'] ?? '';
if (!str_contains($markup, 'd="M3 12h18"') || !str_contains($markup, 'viewBox="0 0 24 24"') || str_contains($markup, '<use')) {
    throw new RuntimeException('A sprite icon must arrive with its own shapes: ' . $markup);
}
FormPresentationGraphBuilder::assertValid($sprite);
echo "form visual part label side passed\n";
