<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\RuntimeDomTargetsFixture;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListStructure;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementConverter;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\StyleResolverFixture;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\SourceBlockCreatorFixture;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\RichTextMaterializationFixture;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\PatternTreeFixture;

$assertions = 0;
$failures = array();
$assert = static function (bool $condition, string $label) use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']';
    }
};

$elementFrom = static function (string $html): DOMElement {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $element = $document->getElementsByTagName('body')->item(0)?->firstElementChild;
    if ( $element instanceof DOMElement ) {
        return $element;
    }
    throw new RuntimeException('No element parsed');
};

$state = (object) array( 'mode' => 'plain' );
$context = new InlineContentElementContext(
    new PatternTreeFixture(static fn (DOMElement $element, array &$fallbacks, array $patterns): ?array => 'social' === $state->mode ? array( 'blockName' => 'core/social-links' ) : null),
    new RuntimeDomTargetsFixture(static fn (DOMElement $element): bool => 'runtime' === $state->mode),
    static fn (DOMElement $element): ?array => 'svg-text' === $state->mode ? array( 'blockName' => 'core/image' ) : null,
    static fn (DOMElement $element): bool => 'positioned' === $state->mode,
    static fn (DOMElement $element, array &$fallbacks): ?array => array( 'blockName' => 'core/group', 'attrs' => array( 'positioned' => true ) ),
    static fn (DOMElement $element): bool => false,
    static fn (DOMElement $element): string => '',
    new ListStructure(new SourceElementClassifier()),
    static fn (DOMElement $element): bool => false,
    static fn (DOMElement $element): array => array( 'blockName' => 'core/spacer' )
);
$styleResolver = (new StyleResolverFixture($elementFrom('<div></div>')))->styleResolver;
$sourceAttributes = (new ReflectionClass(SourceBlockAttributeProjector::class))->newInstanceWithoutConstructor();
$converter = new InlineContentElementConverter(new SourceElementClassifier(), new SourceBlockCreatorFixture(static fn (string $name, array $attributes, array $innerBlocks, ?DOMElement $sourceElement): array => array(
        'blockName' => $name,
        'attrs' => $attributes,
        'innerBlocks' => $innerBlocks,
        'sourceTag' => $sourceElement?->tagName,
    )), new RichTextMaterializationFixture(), $context, $styleResolver, new Runtime(), $sourceAttributes);
$fallbacks = array();
$span = $elementFrom('<span>Hello</span>');

$assert($converter->handles('span') && $converter->handles('strong') && ! $converter->handles('div'), 'handles-inline-tags-only');
$unhandled = $converter->convert($elementFrom('<div></div>'), 'div', $fallbacks);
$assert(! $unhandled->handled, 'unhandled-outcome');

$state->mode = 'social';
$assert('core/social-links' === ($converter->convert($span, 'span', $fallbacks)->block['blockName'] ?? ''), 'social-links-first');
$state->mode = 'runtime';
$assert('core/html' === ($converter->convert($span, 'span', $fallbacks)->block['blockName'] ?? ''), 'runtime-target-preserved');
$state->mode = 'svg-text';
$assert('core/image' === ($converter->convert($span, 'span', $fallbacks)->block['blockName'] ?? ''), 'inline-svg-text-group');
$state->mode = 'positioned';
$positioned = $converter->convert($span, 'span', $fallbacks)->block;
$assert('core/group' === ($positioned['blockName'] ?? '') && true === ($positioned['attrs']['positioned'] ?? false), 'positioned-carrier');

$state->mode = 'plain';
$paragraph = $converter->convert($span, 'span', $fallbacks)->block;
$assert('core/paragraph' === ($paragraph['blockName'] ?? '') && str_contains((string) ($paragraph['attrs']['content'] ?? ''), '<span>Hello</span>'), 'visible-inline-paragraph');
// An inline element with no content is handled and yields no block. The
// fixture is genuinely empty rather than relying on a stubbed inner-HTML
// reader, so this exercises SourceDom::innerHtml directly.
$empty = $converter->convert($elementFrom('<span></span>'), 'span', $fallbacks);
$assert($empty->handled && null === $empty->block, 'empty-inline-handled-without-block');

$gridList = (new HtmlTransformer())->transform('<style>ol{list-style:none}.record{display:grid}.record time{font:800 2rem/1 Georgia;color:#123456}</style>'
    . '<ol><li class="record"><time datetime="2026-01-01">Monday</time><div><h3>Label</h3><p>Notice</p></div></li></ol>')->toArray();
$assert((bool) preg_match('/<p class="[^"]*blocks-engine-synthetic-blockified-item[^"]*"[^>]*><time\b/', (string) ($gridList['serialized_blocks'] ?? '')), 'retained-phrasing-in-a-structural-grid-item-keeps-its-own-line-box');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Inline content element converter tests: ' . $assertions . " passed\n";
