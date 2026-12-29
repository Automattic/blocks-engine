<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\MediaTextPattern;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$failures = 0;
$assertTrue = static function (bool $actual, string $message) use (&$failures): void {
    if ( $actual ) {
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
};
$assertNull = static function (mixed $actual, string $message) use (&$failures): void {
    if ( null === $actual ) {
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' actual=' . var_export($actual, true) . PHP_EOL);
};
$assertSame = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ( $expected === $actual ) {
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . PHP_EOL);
};
$assertContains = static function (string $needle, string $actual, string $message) use (&$failures): void {
    if ( str_contains($actual, $needle) ) {
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' missing=' . var_export($needle, true) . ' actual=' . var_export($actual, true) . PHP_EOL);
};

$elementFromHtml = static function (string $html, string $tagName = 'section'): DOMElement {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $element = $document->getElementsByTagName($tagName)->item(0);
    if ( ! $element instanceof DOMElement ) {
        throw new RuntimeException('Fixture did not produce expected DOMElement.');
    }

    return $element;
};
$htmlAttributes = static function (DOMElement $element): array {
    $attributes = array();
    foreach ( $element->attributes ?? array() as $attribute ) {
        $attributes[ $attribute->nodeName ] = $attribute->nodeValue ?? '';
    }

    return $attributes;
};
$transformHtml = static function (string $html): array {
    return ( new HtmlTransformer() )->transform($html)->toArray();
};

$pattern = new MediaTextPattern(new \Automattic\BlocksEngine\PhpTransformer\Tests\Support\SourceBlockCreatorFixture(static fn (string $name, array $attrs = array(), array $children = array()): array => array('blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children)));

// Frozen public callback contract.
$matchMethod = new ReflectionMethod(MediaTextPattern::class, 'match');
$matchParameters = $matchMethod->getParameters();
$assertSame(
    array( 'element', 'fallbacks', 'convertChildren', 'convertElement', 'presentationAttributes', 'mergedPresentationStyle', 'htmlAttributes', 'resolveAssetUrl', 'createBlock', 'fullPresentationStyle', 'documentRootFontSize', 'imageFixedPixelSize' ),
    array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $matchParameters),
    'match callback parameter names remain frozen.'
);
$assertSame(
    array( 'DOMElement', 'array', 'callable', 'callable', 'callable', 'callable', 'callable', 'callable', 'callable', 'callable', 'callable', '?callable' ),
    array_map(static fn (ReflectionParameter $parameter): string => (string) $parameter->getType(), $matchParameters),
    'match callback parameter types remain frozen.'
);
$assertTrue($matchParameters[1]->isPassedByReference(), 'match fallbacks parameter remains passed by reference.');
$assertSame('?array', (string) $matchMethod->getReturnType(), 'match nullable-array return type remains frozen.');

$heading = array(
    'blockName'   => 'core/heading',
    'attrs'       => array( 'content' => 'Build' ),
    'innerBlocks' => array(),
);
$paragraph = array(
    'blockName'   => 'core/paragraph',
    'attrs'       => array( 'content' => 'Ship' ),
    'innerBlocks' => array(),
);

/**
 * @param array<int, array<string, mixed>> $convertedText
 * @param array<int, array<string, mixed>> $fallbacks
 * @param array<string, mixed> $record
 * @param array<string, mixed> $presentation
 * @return array<string, mixed>|null
 */
$match = static function (
    DOMElement $element,
    array $convertedText,
    array &$fallbacks,
    array &$record,
    array $presentation = array(),
    bool $emitFallback = false,
    bool $throwMediaStyle = false,
    ?callable $resolveMediaUrl = null,
    bool $throwCreate = false,
    ?callable $resolvePresentationStyle = null,
    ?callable $resolveFullPresentationStyle = null,
    ?callable $resolveRootFontSize = null
) use ($pattern, $htmlAttributes): ?array {
    $record = array(
        'convertCalls'         => 0,
        'convertChildrenCalls' => 0,
        'convertedTag'         => null,
        'excluded'             => null,
    );

    $resolveMediaUrl ??= static fn (string $url): string => '/resolved/' . ltrim($url, '/');
    $resolvePresentationStyle ??= static fn (DOMElement $sourceElement): string => $sourceElement->getAttribute('style');
    // Defaults to the same inline-style read as the gate style: none of the
    // existing fixtures below author `position` at all, so this only
    // changes behavior where a test explicitly overrides it.
    $resolveFullPresentationStyle ??= $resolvePresentationStyle;
    $resolveRootFontSize ??= static fn (DOMElement $sourceElement): ?float => 16.0;

    return $pattern->match(
        $element,
        $fallbacks,
        static function (DOMElement $sourceElement, array &$sourceFallbacks, bool $captureUnsupported) use (&$record): array {
            ++$record['convertChildrenCalls'];
            return array();
        },
        static function (DOMElement $sourceElement, array &$sourceFallbacks, bool $captureUnsupported) use (&$record, $convertedText, $emitFallback): ?array {
            ++$record['convertCalls'];
            $record['convertedTag'] = strtolower($sourceElement->tagName);
            if ( $emitFallback ) {
                $sourceFallbacks[] = array( 'type' => 'html', 'reason' => 'unsupported_element' );
            }
            if ( 1 === count($convertedText) ) {
                return array_values($convertedText)[0];
            }

            return array(
                'blockName'   => 'core/group',
                'attrs'       => array(),
                'innerBlocks' => $convertedText,
            );
        },
        static function (DOMElement $sourceElement, array $excludedGeometryProperties) use (&$record, $presentation): array {
            $record['excluded'] = $excludedGeometryProperties;
            return $presentation;
        },
        static function (DOMElement $sourceElement) use ($element, $throwMediaStyle, $resolvePresentationStyle): string {
            if ( $throwMediaStyle && ! $sourceElement->isSameNode($element) ) {
                throw new RuntimeException('media style unavailable');
            }

            return $resolvePresentationStyle($sourceElement);
        },
        $htmlAttributes,
        $resolveMediaUrl,
        static function (string $name, array $attrs, array $innerBlocks, ?DOMElement $sourceElement) use ($throwCreate): array {
            if ( $throwCreate ) {
                throw new RuntimeException('block creation unavailable');
            }

            return array(
                'blockName'   => $name,
                'attrs'       => $attrs,
                'innerBlocks' => $innerBlocks,
            );
        },
        $resolveFullPresentationStyle,
        $resolveRootFontSize
    );
};

// Media-left defaults omit position, width, and stacking attrs.
$fallbacks = array();
$record = array();
$mediaLeftElement = $elementFromHtml(
    '<section class="feature" style="display:flex"><!-- media --><figure><img src="left.jpg" alt="Left"></figure><div><h2>Build</h2></div></section>'
);
$mediaLeft = $match(
    $mediaLeftElement,
    array( $heading ),
    $fallbacks,
    $record,
    array( 'className' => 'feature', 'layout' => array( 'type' => 'flex' ) )
);
$assertSame('core/media-text', $mediaLeft['blockName'] ?? null, 'Media-left strict pair matches core/media-text.');
$assertSame('image', $mediaLeft['attrs']['mediaType'] ?? null, 'Image media emits mediaType image.');
$assertSame('/resolved/left.jpg', $mediaLeft['attrs']['mediaUrl'] ?? null, 'Image src passes through asset resolver.');
$assertSame('Left', $mediaLeft['attrs']['mediaAlt'] ?? null, 'Image alt passes through.');
$assertTrue(! array_key_exists('mediaPosition', $mediaLeft['attrs'] ?? array()), 'Default left position is omitted.');
$assertTrue(! array_key_exists('mediaWidth', $mediaLeft['attrs'] ?? array()), 'Default width is omitted.');
$assertTrue(! array_key_exists('isStackedOnMobile', $mediaLeft['attrs'] ?? array()), 'Default mobile stacking is omitted.');
$assertTrue(! array_key_exists('layout', $mediaLeft['attrs'] ?? array()), 'Consumed layout attr is removed.');
$assertSame(array( $heading ), $mediaLeft['innerBlocks'] ?? null, 'Converted text side becomes innerBlocks.');
$assertSame(1, $record['convertCalls'], 'Text side converts exactly once.');
$assertSame(0, $record['convertChildrenCalls'], 'Text side never converts through convertChildren coupling.');
$assertSame('div', $record['convertedTag'], 'Only text child is converted.');
$assertSame(array( 'display', 'grid-template-columns', 'align-items', 'gap' ), $record['excluded'], 'Presentation extraction excludes consumed geometry.');

// Host conversion preserves text-child identity while plain groups may hoist.
$headingResult = $transformHtml('<section style="display:flex"><img src="x.jpg" alt=""><h2>Only head</h2></section>');
$headingMediaText = $headingResult['blocks'][0] ?? array();
$assertSame('core/media-text', $headingMediaText['blockName'] ?? null, 'Heading text side matches media-text.');
$assertSame('core/heading', $headingMediaText['innerBlocks'][0]['blockName'] ?? null, 'Heading text side keeps core/heading identity.');
$assertTrue(! array_key_exists('mediaAlt', $headingMediaText['attrs'] ?? array()), 'Empty image alt is omitted from media-text attrs.');

// Compact, explicitly sized icons beside direct headings are row lockups, not
// split media/text sections. Their normal lowering remains entirely editable.
$iconHeadingResult = $transformHtml('<section style="display:flex;align-items:center;gap:12px"><figure><img src="icon.png" width="88" height="87" style="width:41px;height:auto" alt=""></figure><h2>Plush 2</h2></section>');
$iconHeadingBlock = $iconHeadingResult['blocks'][0] ?? array();
$iconHeadingAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $iconHeadingResult['assets'] ?? array()));
$assertSame('core/group', $iconHeadingBlock['blockName'] ?? null, 'Compact icon plus heading falls through to native group lowering.');
$assertContains('display:flex !important', $iconHeadingAssets, 'Compact icon lockup retains the authored row layout in its CSS carrier.');
$assertSame('core/image', $iconHeadingBlock['innerBlocks'][0]['blockName'] ?? null, 'Compact icon lockup keeps an editable image block.');
$assertSame('core/heading', $iconHeadingBlock['innerBlocks'][1]['blockName'] ?? null, 'Compact icon lockup keeps an editable heading block.');
$assertSame(array(), $iconHeadingResult['fallbacks'] ?? array(), 'Compact icon lockup emits no HTML fallback.');

$iconLabelResult = $transformHtml('<div class="brand-row" style="display:flex;align-items:center;gap:10px"><img src="icon.png" style="width:40px;height:36px" alt=""><span>Brand</span></div>');
$assertSame('core/group', $iconLabelResult['blocks'][0]['blockName'] ?? null, 'Compact icon plus inline label falls through to native group lowering.');
$assertSame('core/image', $iconLabelResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null, 'Compact icon label lockup keeps an editable image block.');
$assertSame('core/paragraph', $iconLabelResult['blocks'][0]['innerBlocks'][1]['blockName'] ?? null, 'Compact icon label lockup keeps an editable text block.');

$largeHeadingResult = $transformHtml('<section style="display:flex"><img src="feature.jpg" width="640" height="360" alt=""><h2>Feature</h2></section>');
$assertSame('core/media-text', $largeHeadingResult['blocks'][0]['blockName'] ?? null, 'Legitimate large image plus heading remains media-text.');

// Small authored portrait media is a flex item, not a media-text pane. Keep
// it as an editable image in the source row so its geometry and crop survive.
$portraitResult = $transformHtml('<div class="author-row" style="display:flex;align-items:center;gap:12px"><img class="portrait" src="portrait.jpg" style="width:48px;height:48px;flex-shrink:0;object-fit:cover;border-radius:9999px" alt="Author"><div><p>Neutral author attribution</p></div></div>');
$portraitBlock = $portraitResult['blocks'][0] ?? array();
$assertSame('core/group', $portraitBlock['blockName'] ?? null, 'Compact portrait row lowers to a group rather than media-text.');
$assertSame('core/image', $portraitBlock['innerBlocks'][0]['blockName'] ?? null, 'Compact portrait remains a native image child.');
$portraitMarkup = (string) ($portraitBlock['innerBlocks'][0]['innerHTML'] ?? '');
$assertContains('width:48px', $portraitMarkup, 'Portrait keeps authored width.');
$assertContains('height:48px', $portraitMarkup, 'Portrait keeps authored height.');
$assertContains('object-fit:cover', $portraitMarkup, 'Portrait keeps authored crop.');
$portraitStyles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $portraitResult['assets'] ?? array()));
$assertContains('border-radius:9999px', $portraitStyles, 'Portrait keeps authored shape.');
$assertContains('flex-shrink:0', $portraitStyles, 'Portrait keeps authored flex participation.');
$assertSame('pass', $portraitResult['source_reports']['wp_block_validity']['status'] ?? null, 'Group and image portrait lowering has a canonical Gutenberg-valid save shape.');

// Captured testimonial author row shape: Tailwind's w-12/h-12 utilities
// resolve through the stylesheet in rem units (3rem at the default 16px root).
// The emitted output previously promoted this compact author row to the
// media-text pane, whose native image defaults replace the circular crop.
$authorRow = '<div class="flex items-center gap-4"><img class="w-12 h-12 rounded-full object-cover" src="portrait.jpg" alt="Alex Rivera"><div><p>Alex Rivera</p><p>Independent consultant with experience advising growing teams.</p></div></div>';
$authorCss = '.flex{display:flex}.items-center{align-items:center}.gap-4{gap:1rem}.w-12{width:3rem}.h-12{height:3rem}.rounded-full{border-radius:9999px}.object-cover{object-fit:cover}';
$capturedAuthorResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html class="root"><body>' . $authorRow . '</body></html>',
    array('static_css' => $authorCss)
)->toArray();
$capturedAuthorBlock = $capturedAuthorResult['blocks'][0] ?? array();
$assertSame('core/group', $capturedAuthorBlock['blockName'] ?? null, 'Captured rem-sized testimonial portrait row stays an editable group.');
$assertSame('core/image', $capturedAuthorBlock['innerBlocks'][0]['blockName'] ?? null, 'Captured testimonial portrait remains a native image.');
$capturedPortraitMarkup = (string) ($capturedAuthorBlock['innerBlocks'][0]['innerHTML'] ?? '');
$assertContains('w-12 h-12 rounded-full object-cover', $capturedPortraitMarkup, 'Captured utility classes remain attached to the native portrait image.');
$assertContains('width:3rem;height:3rem', $capturedPortraitMarkup, 'Captured rem-based portrait dimensions remain intact.');
$capturedPortraitStyles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $capturedAuthorResult['assets'] ?? array()));
$assertContains('border-radius:9999px', $capturedPortraitStyles, 'Captured rounded-full utility retains portrait rounding.');
$assertContains('object-fit:cover', $capturedPortraitStyles, 'Captured object-cover utility retains its portrait crop.');

// A core/image figure adds a new flex item around a replaced source image.
// With a landscape intrinsic ratio, that wrapper's min-content width is smaller
// than the source image's authored 48px flex base, causing asymmetric shrink.
// The generated wrapper stays semantically present but its layout box must not
// participate, restoring the original image's natural flex sizing.
$constrainedLandscapeRow = '<div class="author-row"><img width="150" height="100" class="portrait" src="portrait.jpg" alt="Jordan Lee"><div><p>Jordan Lee</p><p>Product designer</p></div></div>';
$constrainedCss = '.author-row{display:flex;align-items:center;gap:1rem;width:158px}.portrait{width:3rem;height:3rem;object-fit:cover;border-radius:9999px}';
$landscapeRowResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html class="root"><body>' . $constrainedLandscapeRow . '</body></html>',
    array('static_css' => $constrainedCss)
)->toArray();
$landscapeRowBlock = $landscapeRowResult['blocks'][0] ?? array();
$assertSame('core/group', $landscapeRowBlock['blockName'] ?? null, 'Constrained landscape portrait row remains a native group.');
$landscapeImageMarkup = (string) ($landscapeRowBlock['innerBlocks'][0]['innerHTML'] ?? '');
$assertContains('blocks-engine-synthetic-flex-image-figure', $landscapeRowBlock['innerBlocks'][0]['attrs']['className'] ?? '', 'Flex-item image figure is tagged for transparent layout participation.');
$landscapeRowStyles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $landscapeRowResult['assets'] ?? array()));
$assertContains('figure.blocks-engine-synthetic-flex-image-figure:not([hidden])){display:contents}', $landscapeRowStyles, 'Synthetic figure does not replace the source image flex item geometry.');
$assertContains('width:3rem;height:3rem', $landscapeImageMarkup, 'Transparent figure keeps the authored image dimensions unchanged.');

// A non-default root changes what 3rem means. At 24px, the same decorated
// portrait is 72px and must remain a genuine two-pane media/text composition.
$largeRemPortrait = ( new HtmlTransformer() )->transform(
    '<!doctype html><html class="root"><head></head><body>' . $authorRow . '</body></html>',
    array('static_css' => 'html{font-size:24px}' . $authorCss)
)->toArray();
$assertSame('core/media-text', $largeRemPortrait['blocks'][0]['blockName'] ?? null, 'A 3rem portrait at a 24px root is not misclassified as compact.');

// A flex row whose text pane alone grows (`flex: 1 0 0; width: 1px`) beside a
// fixed-size icon box is not a media/text split. Promoting it nested the text
// item inside the media-text content pane, where its 1px width no longer grows
// and the copy wraps one character per line. Keep the authored row instead.
$growRowCss = '.question-row{display:flex;flex-flow:row;align-items:center;width:100%}'
    . '.question-text{flex:1 0 0px;width:1px;height:auto}'
    . '.question-icon{flex:0 0 auto;width:28px;height:28px;position:relative}';
$growRowHtml = '<div class="question-row"><div class="question-text"><p>Is parking available?</p></div>'
    . '<div class="question-icon"><div style="position:absolute;border-radius:inherit;inset:0"><img width="112" height="132" src="icon.png" alt="" style="display:block;width:100%;height:100%;object-fit:fill"></div></div></div>';
$growRowResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body>' . $growRowHtml . '</body></html>',
    array( 'static_css' => $growRowCss )
)->toArray();
$growRowBlock = $growRowResult['blocks'][0] ?? array();
$growRowAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $growRowResult['assets'] ?? array()));
$assertSame('core/group', $growRowBlock['blockName'] ?? null, 'A row whose text pane alone grows beside a fixed icon box stays a native group.');
$assertContains('question-text', (string) ($growRowBlock['innerBlocks'][0]['attrs']['className'] ?? ''), 'The growing text pane stays a direct flex item of the row.');
$assertContains('question-icon', (string) ($growRowBlock['innerBlocks'][1]['attrs']['className'] ?? ''), 'The fixed icon box stays a direct flex item of the row.');
$assertContains('.question-text{flex:1 0 0px;width:1px', $growRowAssets, 'The text pane keeps its authored flex-grow sizing.');
$assertSame(array(), $growRowResult['fallbacks'] ?? array(), 'The kept row emits no HTML fallback.');

// Splits core/media-text can represent still promote: a percentage media pane
// beside a growing text pane, panes that grow together, and a later
// `flex-grow: 0` overriding a growing `flex` shorthand.
foreach ( array(
    'percentage media pane' => '<section style="display:flex"><figure style="width:40%"><img src="x.jpg" alt=""></figure><div style="flex:1 0 0px"><p>Copy</p></div></section>',
    'panes grow together'   => '<section style="display:flex"><figure style="flex:1"><img src="x.jpg" alt=""></figure><div style="flex:1"><p>Copy</p></div></section>',
    'grow overridden'       => '<style>.copy{flex:1}</style><section style="display:flex"><figure><img src="x.jpg" alt=""></figure><div class="copy" style="flex-grow:0"><p>Copy</p></div></section>',
) as $label => $splitHtml ) {
    $assertSame('core/media-text', $transformHtml($splitHtml)['blocks'][0]['blockName'] ?? null, 'Representable flex split still promotes to media-text: ' . $label . '.');
}
$assertSame(
    'core/group',
    $transformHtml('<style>.copy{flex-grow:0;flex:1}</style><section style="display:flex"><figure><img src="x.jpg" alt=""></figure><div class="copy"><p>Copy</p></div></section>')['blocks'][0]['blockName'] ?? null,
    'A later growing flex shorthand wins over an earlier flex-grow: 0.'
);

$quoteResult = $transformHtml('<section style="display:flex"><img src="x.jpg"><blockquote><p>Quoted</p></blockquote></section>');
$assertSame('core/quote', $quoteResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null, 'Blockquote text side keeps core/quote identity.');

$styledTextResult = $transformHtml('<section style="display:flex"><img src="x.jpg"><div class="copy-panel" style="padding:1rem"><p>Styled copy</p></div></section>');
$styledTextBlock = $styledTextResult['blocks'][0]['innerBlocks'][0] ?? array();
$assertSame('core/group', $styledTextBlock['blockName'] ?? null, 'Styled text wrapper keeps core/group identity.');
$assertSame('copy-panel blocks-engine-css-owned-layout', $styledTextBlock['attrs']['className'] ?? null, 'Styled text group keeps className plus layout-item marker.');
$assertSame('1rem', $styledTextBlock['attrs']['style']['spacing']['padding']['top'] ?? null, 'Styled text group keeps style attrs.');

$plainTextResult = $transformHtml('<section style="display:flex"><img src="x.jpg"><div><h2>Head</h2><p>Copy</p></div></section>');
$plainTextBlocks = $plainTextResult['blocks'][0]['innerBlocks'] ?? array();
$assertSame(2, count($plainTextBlocks), 'Attr-less text group hoists both children.');
$assertSame('core/heading', $plainTextBlocks[0]['blockName'] ?? null, 'Hoisted first child keeps heading identity.');
$assertSame('core/paragraph', $plainTextBlocks[1]['blockName'] ?? null, 'Hoisted second child keeps paragraph identity.');

$inlineParagraphResult = $transformHtml('<section style="display:flex"><img src="x.jpg"><p>Read <strong>now</strong>.</p></section>');
$inlineParagraphBlocks = $inlineParagraphResult['blocks'][0]['innerBlocks'] ?? array();
$assertSame(1, count($inlineParagraphBlocks), 'Single paragraph remains one inner block.');
$assertSame('core/paragraph', $inlineParagraphBlocks[0]['blockName'] ?? null, 'Single paragraph keeps core/paragraph identity.');
$assertSame('Read <strong>now</strong>.', $inlineParagraphBlocks[0]['attrs']['content'] ?? null, 'Single paragraph keeps inline markup intact.');

// Media-right emits position and uses media track, not left track.
$fallbacks = array();
$record = array();
$mediaRightElement = $elementFromHtml(
    '<section style="display:grid;grid-template-columns:auto 35%;align-items:center"><div><p>Ship</p></div><figure><img src="right.jpg"></figure></section>'
);
$mediaRight = $match($mediaRightElement, array( $paragraph ), $fallbacks, $record);
$assertSame('right', $mediaRight['attrs']['mediaPosition'] ?? null, 'Second media child emits right position.');
$assertSame(35, $mediaRight['attrs']['mediaWidth'] ?? null, 'Right media width derives from second grid track.');
$assertSame('center', $mediaRight['attrs']['verticalAlignment'] ?? null, 'align-items center maps to center.');

// Video media consumes video without alt.
$fallbacks = array();
$record = array();
$videoElement = $elementFromHtml('<section style="display:flex"><div><video src="clip.mp4" controls></video></div><div><p>Watch</p></div></section>');
$video = $match($videoElement, array( $paragraph ), $fallbacks, $record);
$assertNull($video, 'Video panes stay in native source layout with core/video.');

// Native video attributes cannot round-trip through media-text save().
$fallbacks = array();
$record = array();
$sizedVideoElement = $elementFromHtml(
    '<section style="display:flex"><div><video src="clip.mp4" poster="clip.jpg" playsinline preload="none" width="1280" height="720" autoplay loop muted></video></div><div><p>Watch</p></div></section>'
);
$sizedVideo = $match($sizedVideoElement, array( $paragraph ), $fallbacks, $record);
$assertNull($sizedVideo, 'Configured video panes decline media-text promotion.');

// Even a plain video keeps source layout rather than media-text defaults.
$fallbacks = array();
$record = array();
$plainVideoElement = $elementFromHtml('<section style="display:flex"><div><video src="plain.mp4"></video></div><div><p>Watch</p></div></section>');
$plainVideo = $match($plainVideoElement, array( $paragraph ), $fallbacks, $record);
$assertNull($plainVideo, 'Plain video panes decline media-text promotion.');

// Link wrapper attributes survive.
$fallbacks = array();
$record = array();
$linkedElement = $elementFromHtml(
    '<section style="display:flex"><figure><a class="zoom" href="/full" target="_blank" rel="noopener"><picture><source srcset="large.webp 2x"><img src="fallback.jpg" alt="Fallback"></picture></a></figure><div><p>Open</p></div></section>'
);
$linked = $match($linkedElement, array( $paragraph ), $fallbacks, $record);
$assertSame('/resolved/fallback.jpg', $linked['attrs']['mediaUrl'] ?? null, 'Picture uses img fallback src, not source srcset.');
$assertSame('/full', $linked['attrs']['href'] ?? null, 'Link href passes through.');
$assertSame('_blank', $linked['attrs']['linkTarget'] ?? null, 'Link target maps to linkTarget.');
$assertSame('noopener', $linked['attrs']['rel'] ?? null, 'Link rel passes through.');
$assertSame('zoom', $linked['attrs']['linkClass'] ?? null, 'Link class maps to linkClass.');

// Link destinations use an anchored scheme allowlist.
foreach ( array(
    'http://example.com/full',
    'https://example.com/full',
    'mailto:editor@example.com',
    'tel:+15551234567',
    '//cdn.example.com/full',
    '/relative/full',
    '../relative/full',
    'relative/full',
) as $safeHref ) {
    $fallbacks = array();
    $record = array();
    $safeLinkedElement = $elementFromHtml('<section style="display:flex"><a href="/placeholder"><img src="safe.jpg"></a><div><p>Safe copy</p></div></section>');
    $safeAnchor = $safeLinkedElement->getElementsByTagName('a')->item(0);
    if ( ! $safeAnchor instanceof DOMElement ) {
        throw new RuntimeException('Safe-link fixture did not produce anchor.');
    }
    $safeAnchor->setAttribute('href', $safeHref);
    $safeLinked = $match($safeLinkedElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($safeHref, $safeLinked['attrs']['href'] ?? null, 'Allowed link href survives: ' . $safeHref);
}

// Unsafe link destinations never reach media-text attrs.
foreach ( array( 'javascript:alert(1)', 'javascript :alert(1)', 'data:text/html,unsafe', 'ftp://example.com/file', 'vbscript:unsafe', "/ok\x01bad" ) as $unsafeHref ) {
    $fallbacks = array();
    $record = array();
    $unsafeLinkedElement = $elementFromHtml(
        '<section style="display:flex"><figure><a class="unsafe-link" href="/placeholder" target="_blank" rel="noopener"><img src="safe.jpg" alt="Safe"></a></figure><div><p>Safe copy</p></div></section>'
    );
    $unsafeAnchor = $unsafeLinkedElement->getElementsByTagName('a')->item(0);
    if ( ! $unsafeAnchor instanceof DOMElement ) {
        throw new RuntimeException('Unsafe-link fixture did not produce anchor.');
    }
    $unsafeAnchor->setAttribute('href', $unsafeHref);
    $unsafeLinked = $match($unsafeLinkedElement, array( $paragraph ), $fallbacks, $record);
    $assertTrue(! array_key_exists('href', $unsafeLinked['attrs'] ?? array()), 'Unsafe link href is omitted: ' . json_encode($unsafeHref));
    $assertSame(null, $unsafeLinked['attrs']['linkTarget'] ?? null, 'Rejected href drops anchor target metadata.');
    $assertSame(null, $unsafeLinked['attrs']['rel'] ?? null, 'Rejected href drops anchor rel metadata.');
    $assertSame(null, $unsafeLinked['attrs']['linkClass'] ?? null, 'Rejected href drops anchor class metadata.');
}

$unsafeLinkResult = $transformHtml(
    '<section style="display:flex"><figure><a class="unsafe-link" href="javascript:alert(1)" target="_blank" rel="noopener"><img src="safe.jpg" alt="Safe"></a></figure><div><p>Safe copy</p></div></section>'
);
$unsafeLinkBlock = $unsafeLinkResult['blocks'][0] ?? array();
$assertSame('core/media-text', $unsafeLinkBlock['blockName'] ?? null, 'Unsafe linked media still converts with safe media URL.');
$assertTrue(! array_key_exists('href', $unsafeLinkBlock['attrs'] ?? array()), 'Unsafe href is absent from emitted block attrs.');
$assertTrue(! str_contains((string) ($unsafeLinkBlock['innerHTML'] ?? ''), 'javascript'), 'Unsafe href is absent from emitted markup.');

$substringLinkResult = $transformHtml(
    '<section style="display:flex"><figure><a href="https://e.com/blog/what-is-javascript:-a-primer"><img src="x.jpg"></a></figure><div><p>Copy</p></div></section>'
);
$assertSame(
    'https://e.com/blog/what-is-javascript:-a-primer',
    $substringLinkResult['blocks'][0]['attrs']['href'] ?? null,
    'javascript: substring outside leading scheme survives link allowlist.'
);

// Resolved media URLs use image-safe schemes; unsafe media declines pre-conversion.
foreach ( array(
    'http://example.com/media.jpg',
    'https://example.com/media.jpg',
    '//cdn.example.com/media.jpg',
    '/images/media.jpg',
    '../images/media.jpg',
    'images/media.jpg',
    'data:image/png;base64,AAAA',
) as $safeMediaUrl ) {
    $fallbacks = array();
    $record = array();
    $safeMediaElement = $elementFromHtml('<section style="display:flex"><img src="placeholder.jpg"><div><p>Safe media</p></div></section>');
    $safeImage = $safeMediaElement->getElementsByTagName('img')->item(0);
    if ( ! $safeImage instanceof DOMElement ) {
        throw new RuntimeException('Safe-media fixture did not produce image.');
    }
    $safeImage->setAttribute('src', $safeMediaUrl);
    $safeMedia = $match(
        $safeMediaElement,
        array( $paragraph ),
        $fallbacks,
        $record,
        array(),
        false,
        false,
        static fn (string $url): string => $url
    );
    $assertSame($safeMediaUrl, $safeMedia['attrs']['mediaUrl'] ?? null, 'Allowed media URL survives: ' . $safeMediaUrl);
}

foreach ( array( 'javascript:alert(1)', 'data:text/html,unsafe', 'data:image/svg+xml;base64,AAAA', 'data:image/SVG;base64,AAAA', 'ftp://example.com/media.jpg', 'file:///tmp/media.jpg', "bad\x01media.jpg" ) as $unsafeMediaUrl ) {
    $fallbacks = array();
    $record = array();
    $unsafeMediaElement = $elementFromHtml('<section><img src="placeholder.jpg"><div><p>Unsafe media</p></div></section>');
    $unsafeImage = $unsafeMediaElement->getElementsByTagName('img')->item(0);
    if ( ! $unsafeImage instanceof DOMElement ) {
        throw new RuntimeException('Unsafe-media fixture did not produce image.');
    }
    $unsafeImage->setAttribute('src', $unsafeMediaUrl);
    $unsafeMedia = $match(
        $unsafeMediaElement,
        array( $paragraph ),
        $fallbacks,
        $record,
        array(),
        false,
        false,
        static fn (string $url): string => $url
    );
    $assertNull($unsafeMedia, 'Unsafe media URL declines: ' . json_encode($unsafeMediaUrl));
    $assertSame(0, $record['convertCalls'], 'Unsafe media URL declines before text conversion.');
}

$fallbacks = array();
$record = array();
$unsafeResolvedMedia = $match(
    $mediaLeftElement,
    array( $heading ),
    $fallbacks,
    $record,
    array(),
    false,
    false,
    static fn (string $url): string => 'javascript:resolved'
);
$assertNull($unsafeResolvedMedia, 'Unsafe resolved media URL declines match.');
$assertSame(0, $record['convertCalls'], 'Unsafe resolved media URL declines before text conversion.');

// Width derives from media-child flex-basis, then width, and from two fr tracks.
$fallbacks = array();
$record = array();
$flexBasisElement = $elementFromHtml('<section style="display:flex"><figure style="flex-basis:42%"><img src="basis.jpg"></figure><div><p>Basis</p></div></section>');
$flexBasis = $match($flexBasisElement, array( $paragraph ), $fallbacks, $record);
$assertSame(42, $flexBasis['attrs']['mediaWidth'] ?? null, 'Media flex-basis percentage derives width.');

$fallbacks = array();
$record = array();
$widthElement = $elementFromHtml('<section style="display:flex"><figure style="width:37.6%"><img src="width.jpg"></figure><div><p>Width</p></div></section>');
$width = $match($widthElement, array( $paragraph ), $fallbacks, $record);
$assertSame(38, $width['attrs']['mediaWidth'] ?? null, 'Media width percentage rounds to nearest integer.');

// Media-child style resolution failures decline and discard local fallbacks.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$styleFailure = $match($mediaLeftElement, array( $heading ), $fallbacks, $record, array(), true, true);
$assertNull($styleFailure, 'Media-child style failure declines match.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Media-child style failure leaves host fallbacks unchanged.');

$fallbacks = array();
$record = array();
$frElement = $elementFromHtml('<section style="display:grid;grid-template-columns:2fr 3fr"><figure><img src="fr.jpg"></figure><div><p>Fr</p></div></section>');
$fr = $match($frElement, array( $paragraph ), $fallbacks, $record);
$assertSame(40, $fr['attrs']['mediaWidth'] ?? null, 'Two fr tracks derive media share.');

foreach ( array( '30% 24rem' => 30, '35% minmax(10rem,1fr)' => 35 ) as $gridTemplate => $expectedWidth ) {
    $fallbacks = array();
    $record = array();
    $mixedTrackElement = $elementFromHtml('<section style="display:grid;grid-template-columns:' . $gridTemplate . '"><img src="mixed.jpg"><div><p>Mixed</p></div></section>');
    $mixedTrack = $match($mixedTrackElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedWidth, $mixedTrack['attrs']['mediaWidth'] ?? null, 'Bare percentage media track ignores other track unit: ' . $gridTemplate);
}

foreach ( array(
    'grid-template-columns:30% auto' => 30,
    'display:block;grid-template-columns:30% auto' => 30,
    'display:flex;grid-template-columns:30% auto' => null,
    'display:inline-grid;grid-template-columns:30% auto' => 30,
) as $gridIntentStyle => $expectedWidth ) {
    $fallbacks = array();
    $record = array();
    $gridIntentElement = $elementFromHtml('<section style="' . $gridIntentStyle . '"><img src="grid-intent.jpg"><div><p>Grid intent</p></div></section>');
    $gridIntent = $match($gridIntentElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedWidth, $gridIntent['attrs']['mediaWidth'] ?? null, 'Grid tracks imply grid intent unless display resolves flex: ' . $gridIntentStyle);
}

foreach ( array( 10 => 15, 14 => 15, 15 => 15, 85 => 85, 86 => 85, 90 => 85 ) as $sourceWidth => $expectedWidth ) {
    $fallbacks = array();
    $record = array();
    $boundedWidthElement = $elementFromHtml('<section style="display:grid;grid-template-columns:' . $sourceWidth . '% auto"><img src="bounded.jpg"><div><p>Bounded</p></div></section>');
    $boundedWidth = $match($boundedWidthElement, array( $paragraph ), $fallbacks, $record);
    $actualWidth = $boundedWidth['attrs']['mediaWidth'] ?? null;
    $assertSame($expectedWidth, $actualWidth, 'mediaWidth clamps to inclusive 15..85 range: ' . $sourceWidth);
}

$fallbacks = array();
$record = array();
$flexContradictionElement = $elementFromHtml('<section style="display:flex;grid-template-columns:30% auto"><img style="width:41%" src="flex-width.jpg"><div><p>Flex width</p></div></section>');
$flexContradiction = $match($flexContradictionElement, array( $paragraph ), $fallbacks, $record);
$assertSame(41, $flexContradiction['attrs']['mediaWidth'] ?? null, 'Resolved flex ignores grid tracks and keeps media flex-basis/width fallback order.');

// Vertical alignment mapping covers all core values.
foreach ( array( 'flex-start' => 'top', 'start' => 'top', 'center' => 'center', 'flex-end' => 'bottom', 'end' => 'bottom' ) as $alignItems => $expectedAlignment ) {
    $fallbacks = array();
    $record = array();
    $alignmentElement = $elementFromHtml('<section style="display:flex;align-items:' . $alignItems . '"><figure><img src="align.jpg"></figure><div><p>Align</p></div></section>');
    $alignment = $match($alignmentElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedAlignment, $alignment['attrs']['verticalAlignment'] ?? null, 'align-items ' . $alignItems . ' maps to core value.');
}

foreach ( array(
    'align-items:center' => null,
    'display:block;align-items:center' => null,
    'display:inline-flex;align-items:center' => 'center',
    'display:inline-grid;align-items:center' => 'center',
) as $alignmentStyle => $expectedAlignment ) {
    $fallbacks = array();
    $record = array();
    $alignmentElement = $elementFromHtml('<section style="' . $alignmentStyle . '"><img src="alignment.jpg"><div><p>Align</p></div></section>');
    $alignment = $match($alignmentElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedAlignment, $alignment['attrs']['verticalAlignment'] ?? null, 'Inline display forms share flex/grid alignment semantics: ' . $alignmentStyle);
}

$fallbacks = array();
$record = array();
$gridEndElement = $elementFromHtml('<section style="display:grid;align-items:end"><img src="grid-end.jpg"><div><p>Grid end</p></div></section>');
$gridEnd = $match($gridEndElement, array( $paragraph ), $fallbacks, $record);
$assertSame('bottom', $gridEnd['attrs']['verticalAlignment'] ?? null, 'Grid align-items end maps to bottom.');

// Media-side impurity declines before text conversion.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$captionElement = $elementFromHtml('<section class="media-text"><figure><img src="caption.jpg"><figcaption>Caption</figcaption></figure><div><p>Copy</p></div></section>');
$assertNull($match($captionElement, array( $paragraph ), $fallbacks, $record, array(), true), 'Figcaption makes media side impure.');
$assertSame(0, $record['convertCalls'], 'Impure media declines before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Impure decline leaves host fallbacks unchanged.');

// A second media-bearing pane is gallery-shaped, not text-bearing.
$fallbacks = array();
$record = array();
$ambiguousGalleryElement = $elementFromHtml(
    '<div class="media-grid" data-layout="grid"><figure><img src="c.jpg" alt="C"></figure><figure class="tile"><img src="d.jpg" alt="D"><figcaption>D caption</figcaption></figure></div>',
    'div'
);
$assertNull($match($ambiguousGalleryElement, array( $paragraph ), $fallbacks, $record), 'Second pane with media descendant declines as ambiguous gallery.');
$assertSame(0, $record['convertCalls'], 'Second media-bearing pane declines before text conversion.');

// Exactly three element children decline before conversion.
$fallbacks = array();
$record = array();
$threeChildrenElement = $elementFromHtml('<section><figure><img src="three.jpg"></figure><div><p>Copy</p></div><aside>Extra</aside></section>');
$assertNull($match($threeChildrenElement, array( $paragraph ), $fallbacks, $record), 'Three element children decline.');
$assertSame(0, $record['convertCalls'], 'Three-child decline avoids conversion.');

// Strict layout-direction gates decline before text conversion.
foreach ( array(
    'row reverse' => '<section style="display:flex;flex-direction:row-reverse"><img src="reverse.jpg"><div><p>Reverse</p></div></section>',
    'inline flex column' => '<section style="display:inline-flex;flex-direction:column"><img src="vertical.jpg"><div><p>Vertical</p></div></section>',
    'flex flow reverse' => '<section style="display:flex;flex-flow:row-reverse wrap"><img src="flow-reverse.jpg"><div><p>Reverse</p></div></section>',
    'media order' => '<section style="display:flex"><img style="order:1" src="ordered.jpg"><div><p>Ordered</p></div></section>',
    'text order'  => '<section style="display:grid"><img src="ordered.jpg"><div style="order:2"><p>Ordered</p></div></section>',
    'rtl'         => '<section style="display:grid;direction:rtl"><img src="rtl.jpg"><div><p>RTL</p></div></section>',
    'dir rtl'     => '<section dir="rtl" style="display:grid"><img src="rtl.jpg"><div><p>RTL</p></div></section>',
) as $gateName => $gateHtml ) {
    $fallbacks = array( array( 'reason' => 'existing' ) );
    $record = array();
    $gatedElement = $elementFromHtml($gateHtml);
    $assertNull($match($gatedElement, array( $paragraph ), $fallbacks, $record, array(), true), 'Strict layout gate declines: ' . $gateName);
    $assertSame(0, $record['convertCalls'], 'Strict layout gate runs before text conversion: ' . $gateName);
    $assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Strict layout decline leaves host fallbacks unchanged: ' . $gateName);
}

$fallbacks = array();
$record = array();
$rowElement = $elementFromHtml('<section style="display:flex;flex-direction:row"><img src="row.jpg"><div><p>Row</p></div></section>');
$row = $match($rowElement, array( $paragraph ), $fallbacks, $record);
$assertSame('core/media-text', $row['blockName'] ?? null, 'Normal flex row remains eligible.');

foreach ( array( '0', '+0', '-0', '0.0', 'initial', 'unset' ) as $initialOrder ) {
    $fallbacks = array();
    $record = array();
    $initialOrderElement = $elementFromHtml('<section style="display:flex"><img src="initial-order.jpg"><div style="order:' . $initialOrder . '"><p>Initial order</p></div></section>');
    $initialOrderBlock = $match($initialOrderElement, array( $paragraph ), $fallbacks, $record);
    $assertSame('core/media-text', $initialOrderBlock['blockName'] ?? null, 'Initial-equivalent child order remains eligible: ' . $initialOrder);
}

foreach ( array(
    'order:1 !important;order:0' => null,
    'order:0 !important;order:1' => 'core/media-text',
) as $orderCascade => $expectedBlockName ) {
    $fallbacks = array();
    $record = array();
    $orderCascadeElement = $elementFromHtml('<section style="display:flex"><img src="order-cascade.jpg"><div style="' . $orderCascade . '"><p>Order cascade</p></div></section>');
    $orderCascadeBlock = $match($orderCascadeElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedBlockName, $orderCascadeBlock['blockName'] ?? null, 'Order gate honors declaration importance: ' . $orderCascade);
}

foreach ( array(
    'flex-direction:row;flex-flow:row-reverse wrap' => null,
    'flex-flow:row-reverse wrap;flex-direction:row' => 'core/media-text',
    'flex-flow:row;flex-direction:row;flex-flow:row-reverse wrap' => null,
    'flex-direction:row !important;flex-flow:column' => 'core/media-text',
) as $directionOrder => $expectedBlockName ) {
    $fallbacks = array();
    $record = array();
    $directionOrderElement = $elementFromHtml('<section style="display:flex;' . $directionOrder . '"><img src="flow-order.jpg"><div><p>Flow order</p></div></section>');
    $directionOrderBlock = $match($directionOrderElement, array( $paragraph ), $fallbacks, $record);
    $assertSame($expectedBlockName, $directionOrderBlock['blockName'] ?? null, 'Last flex-flow/flex-direction declaration controls direction: ' . $directionOrder);
}

foreach ( array(
    'display:flex;flex-flow:column;flex-direction:banana',
    'display:flex;flex-direction:column;flex-flow:nope',
    'display:flex;display:banana;flex-direction:column',
) as $invalidDirectionStyle ) {
    $fallbacks = array();
    $record = array();
    $invalidDirectionElement = $elementFromHtml('<section style="' . $invalidDirectionStyle . '"><img src="invalid-direction.jpg"><div><p>Invalid direction</p></div></section>');
    $invalidDirectionBlock = $match($invalidDirectionElement, array( $paragraph ), $fallbacks, $record);
    $assertNull($invalidDirectionBlock, 'Invalid CSS value does not override earlier valid layout declaration: ' . $invalidDirectionStyle);
}

$fallbacks = array();
$record = array();
$invalidInitialOrderElement = $elementFromHtml('<section style="display:flex"><img src="invalid-order.jpg"><div style="order:0;order:banana"><p>Invalid order</p></div></section>');
$invalidInitialOrderBlock = $match($invalidInitialOrderElement, array( $paragraph ), $fallbacks, $record);
$assertSame('core/media-text', $invalidInitialOrderBlock['blockName'] ?? null, 'Invalid order does not override earlier zero order.');

$fallbacks = array();
$record = array();
$invalidAlignmentElement = $elementFromHtml('<section style="display:flex;align-items:center;align-items:banana"><img src="invalid-align.jpg"><div><p>Invalid align</p></div></section>');
$invalidAlignmentBlock = $match($invalidAlignmentElement, array( $paragraph ), $fallbacks, $record);
$assertSame('center', $invalidAlignmentBlock['attrs']['verticalAlignment'] ?? null, 'Invalid alignment does not override earlier center alignment.');

$fallbacks = array();
$record = array();
$invalidGridElement = $elementFromHtml('<section style="grid-template-columns:30% auto;grid-template-columns:banana"><img src="invalid-grid.jpg"><div><p>Invalid grid</p></div></section>');
$invalidGridBlock = $match($invalidGridElement, array( $paragraph ), $fallbacks, $record);
$assertSame(30, $invalidGridBlock['attrs']['mediaWidth'] ?? null, 'Invalid grid template does not override earlier valid tracks.');

$fallbacks = array();
$record = array();
$invalidWidthElement = $elementFromHtml('<section style="display:flex"><img style="width:40%;width:banana" src="invalid-width.jpg"><div><p>Invalid width</p></div></section>');
$invalidWidthBlock = $match($invalidWidthElement, array( $paragraph ), $fallbacks, $record);
$assertSame(40, $invalidWidthBlock['attrs']['mediaWidth'] ?? null, 'Invalid media width does not override earlier percentage width.');

// Authored direction/order rules reach strict gates for low-value direct children.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$authoredOrderElement = $elementFromHtml('<section><img src="ordered.jpg"><div class="copy"><p>Ordered</p></div></section>');
$authoredOrder = $match(
    $authoredOrderElement,
    array( $paragraph ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    false,
    static fn (DOMElement $sourceElement): string => str_contains(' ' . $sourceElement->getAttribute('class') . ' ', ' copy ')
        ? 'order:2'
        : $sourceElement->getAttribute('style')
);
$assertNull($authoredOrder, 'Authored child order declines match.');
$assertSame(0, $record['convertCalls'], 'Authored child order declines before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Authored child order leaves host fallbacks unchanged.');

$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$authoredRtlElement = $elementFromHtml('<section class="shell"><img src="rtl.jpg"><div><p>RTL</p></div></section>');
$authoredRtl = $match(
    $authoredRtlElement,
    array( $paragraph ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    false,
    static fn (DOMElement $sourceElement): string => str_contains(' ' . $sourceElement->getAttribute('class') . ' ', ' shell ')
        ? 'display:grid;direction:rtl'
        : $sourceElement->getAttribute('style')
);
$assertNull($authoredRtl, 'Authored container rtl declines match.');
$assertSame(0, $record['convertCalls'], 'Authored container rtl declines before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Authored container rtl leaves host fallbacks unchanged.');

// Link-wrapped video is not representable by core/media-text save markup.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$linkedVideoElement = $elementFromHtml('<section><a href="https://example.com/go"><video src="clip.mp4"></video></a><div><p>Copy</p></div></section>');
$assertNull($match($linkedVideoElement, array( $paragraph ), $fallbacks, $record, array(), true), 'Link-wrapped video declines.');
$assertSame(0, $record['convertCalls'], 'Link-wrapped video declines before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Link-wrapped video decline leaves host fallbacks unchanged.');

// Vertical flex declines before conversion and leaves local fallbacks untouched.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$verticalElement = $elementFromHtml('<section style="display:flex;flex-direction:column"><figure><img src="stacked.jpg"></figure><div><p>Stacked</p></div></section>');
$assertNull($match($verticalElement, array( $paragraph ), $fallbacks, $record, array(), true), 'Vertical flex container declines.');
$assertSame(0, $record['convertCalls'], 'Vertical gate runs before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Vertical decline discards text-side local fallbacks.');

// Converted text side must contain a recursive text-bearing block.
$fallbacks = array();
$record = array();
$imageOnly = array(
    'blockName'   => 'core/group',
    'attrs'       => array(),
    'innerBlocks' => array( array( 'blockName' => 'core/image', 'attrs' => array(), 'innerBlocks' => array() ) ),
);
$assertNull($match($mediaLeftElement, array( $imageOnly ), $fallbacks, $record), 'Non-text text side declines.');
$assertSame(1, $record['convertCalls'], 'Non-text side converts once for gate and output reuse.');

// Underivable grid geometries omit mediaWidth.
foreach ( array( 'minmax(12rem,1fr) auto', '1fr 40%' ) as $gridTemplate ) {
    $fallbacks = array();
    $record = array();
    $underivableElement = $elementFromHtml('<section style="display:grid;grid-template-columns:' . $gridTemplate . '"><figure style="width:25%"><img src="unknown.jpg"></figure><div><p>Unknown</p></div></section>');
    $underivable = $match($underivableElement, array( $paragraph ), $fallbacks, $record);
    $assertTrue(! array_key_exists('mediaWidth', $underivable['attrs'] ?? array()), 'Underivable grid width is omitted: ' . $gridTemplate);
}

// Text-side fallbacks push only after successful block creation.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$matchedWithFallback = $match($mediaLeftElement, array( $heading ), $fallbacks, $record, array(), true);
$assertSame('core/media-text', $matchedWithFallback['blockName'] ?? null, 'Text fallback does not suppress valid match.');
$assertSame(
    array( array( 'reason' => 'existing' ), array( 'type' => 'html', 'reason' => 'unsupported_element' ) ),
    $fallbacks,
    'Matched text-side fallback pushes to host accumulator.'
);

$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$createFailure = $match(
    $mediaLeftElement,
    array( $heading ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    true
);
$assertNull($createFailure, 'Block creation failure declines match.');
$assertSame(1, $record['convertCalls'], 'Block creation failure occurs after one text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Block creation failure discards text-side local fallbacks.');

// Ladder fallthrough remains unchanged for strict declines.
$geometryResult = $transformHtml(
    '<section style="display:grid;grid-template-columns:30% auto;max-width:900px;min-height:30rem;aspect-ratio:16/9;--media-gap:2rem;padding:1rem;background-color:var(--wp--preset--color--accent)"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>'
);
$geometryBlock = $geometryResult['blocks'][0] ?? array();
$geometryOpening = (string) ($geometryBlock['innerContent'][0] ?? '');
$geometryAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $geometryResult['assets'] ?? array()));
$assertSame('core/media-text', $geometryBlock['blockName'] ?? null, 'Grid geometry case emits media-text.');
$assertSame(
    array( 'top' => '1rem', 'right' => '1rem', 'bottom' => '1rem', 'left' => '1rem' ),
    $geometryBlock['attrs']['style']['spacing']['padding'] ?? null,
    'Media-text attrs preserve supported padding.'
);
$assertTrue(! isset($geometryBlock['attrs']['style']['dimensions']), 'Media-text attrs omit unsupported dimensions.');
$assertSame('accent', $geometryBlock['attrs']['backgroundColor'] ?? null, 'Media-text preserves top-level preset attr.');
$assertContains('has-accent-background-color has-background', $geometryOpening, 'Media-text preserves top-level preset classes.');
$assertContains('be-inline-geometry-', (string) ($geometryBlock['attrs']['className'] ?? ''), 'Media-text preserves generated geometry carrier class.');
$assertContains('padding-top:1rem;padding-right:1rem;padding-bottom:1rem;padding-left:1rem;grid-template-columns:30% auto', $geometryOpening, 'Media-text wrapper merges support styles with grid tracks.');
foreach ( array( 'max-width', 'min-height', 'aspect-ratio', '--media-gap' ) as $leakedProperty ) {
    $assertTrue(! str_contains($geometryOpening, $leakedProperty), 'Media-text wrapper style omits source property: ' . $leakedProperty);
}
$assertContains('max-width:900px !important', $geometryAssets, 'Carrier stylesheet preserves source max-width.');
$assertContains('min-height:30rem !important', $geometryAssets, 'Carrier stylesheet preserves source min-height.');
$assertContains('aspect-ratio:16/9 !important', $geometryAssets, 'Carrier stylesheet preserves source aspect-ratio.');

$variableGeometryResult = $transformHtml(
    '<section style="display:flex;--base:420px;--pane:var(--base);min-height:var(--pane)"><figure><img src="x.jpg" alt=""></figure><div><p>Copy</p></div></section>'
);
$variableGeometryBlock = $variableGeometryResult['blocks'][0] ?? array();
$variableGeometryOpening = (string) ($variableGeometryBlock['innerContent'][0] ?? '');
$variableGeometryAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $variableGeometryResult['assets'] ?? array()));
$assertSame('core/media-text', $variableGeometryBlock['blockName'] ?? null, 'Variable geometry case emits media-text.');
$assertContains('--base:420px !important', $variableGeometryAssets, 'Carrier stylesheet preserves transitive custom-property definition.');
$assertContains('--pane:var(--base) !important', $variableGeometryAssets, 'Carrier stylesheet preserves directly referenced custom-property definition.');
$assertContains('min-height:var(--pane) !important', $variableGeometryAssets, 'Carrier stylesheet preserves variable geometry declaration.');
$assertTrue(! str_contains($variableGeometryOpening, '--pane'), 'Media-text wrapper keeps custom properties out of inline style.');
$assertTrue(! str_contains($variableGeometryOpening, 'min-height'), 'Media-text wrapper keeps variable geometry out of inline style.');

$importantGeometryResult = $transformHtml(
    '<section style="display:flex;min-height:420px !important"><figure><img src="x.jpg" alt=""></figure><div><p>Copy</p></div></section>'
);
$importantGeometryBlock = $importantGeometryResult['blocks'][0] ?? array();
$importantGeometryOpening = (string) ($importantGeometryBlock['innerContent'][0] ?? '');
$importantGeometryAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $importantGeometryResult['assets'] ?? array()));
$assertSame('core/media-text', $importantGeometryBlock['blockName'] ?? null, 'Important geometry case emits media-text.');
$assertContains('min-height:420px !important', $importantGeometryAssets, 'Carrier stylesheet preserves important-only geometry.');
$assertTrue(! str_contains($importantGeometryOpening, 'min-height'), 'Media-text wrapper keeps important geometry out of inline style.');

$importantCascadeResult = $transformHtml(
    '<section style="display:flex;min-height:420px !important;min-height:200px"><figure><img src="x.jpg" alt=""></figure><div><p>Copy</p></div></section>'
);
$importantCascadeAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $importantCascadeResult['assets'] ?? array()));
$assertContains('min-height:420px !important', $importantCascadeAssets, 'Carrier stylesheet honors important geometry over later normal declaration.');
$assertTrue(! str_contains($importantCascadeAssets, 'min-height:200px'), 'Carrier stylesheet drops losing normal geometry declaration.');

$caseSensitiveVariableResult = $transformHtml(
    '<section style="display:flex;--x:400px;--X:500px;min-height:var(--x)"><figure><img src="x.jpg" alt=""></figure><div><p>Copy</p></div></section>'
);
$caseSensitiveVariableAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $caseSensitiveVariableResult['assets'] ?? array()));
$assertContains('--x:400px !important', $caseSensitiveVariableAssets, 'Carrier stylesheet preserves case-sensitive custom-property identity.');
$assertTrue(! str_contains($caseSensitiveVariableAssets, '--x:500px'), 'Carrier stylesheet does not merge differently cased custom properties.');

$clampedWidthResult = $transformHtml('<section style="display:grid;grid-template-columns:10% auto"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$clampedWidthBlock = $clampedWidthResult['blocks'][0] ?? array();
$assertSame(15, $clampedWidthBlock['attrs']['mediaWidth'] ?? null, 'Out-of-range source width clamps in emitted attrs.');
$assertContains('grid-template-columns:15% auto', (string) ($clampedWidthBlock['innerContent'][0] ?? ''), 'Clamped width controls emitted wrapper track.');

$impliedGridResult = $transformHtml('<section style="grid-template-columns:30% auto"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertSame(30, $impliedGridResult['blocks'][0]['attrs']['mediaWidth'] ?? null, 'Grid tracks derive emitted width without explicit display grid.');

$inlineFlexAlignmentResult = $transformHtml('<section style="display:inline-flex;align-items:center"><figure><img src="x.jpg" alt=""></figure><div><p>Copy</p></div></section>');
$assertSame('center', $inlineFlexAlignmentResult['blocks'][0]['attrs']['verticalAlignment'] ?? null, 'Inline flex preserves emitted vertical alignment.');

$rowReverseResult = $transformHtml('<section style="display:flex;flex-direction:row-reverse"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($rowReverseResult['blocks'][0]['blockName'] ?? null), 'Flex row-reverse falls through without media-text.');

$inlineFlexColumnResult = $transformHtml('<section style="display:inline-flex;flex-direction:column"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($inlineFlexColumnResult['blocks'][0]['blockName'] ?? null), 'Inline-flex column falls through without media-text.');

$flexFlowReverseResult = $transformHtml('<section style="display:flex;flex-flow:row-reverse wrap"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($flexFlowReverseResult['blocks'][0]['blockName'] ?? null), 'Flex-flow row-reverse falls through without media-text.');

$authoredFlexFlowResult = $transformHtml('<style>.flow-shell{display:flex;flex-flow:row-reverse wrap}</style><section class="flow-shell"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($authoredFlexFlowResult['blocks'][0]['blockName'] ?? null), 'Stylesheet-authored flex-flow row-reverse reaches media-text gate.');

$importantAuthoredFlowResult = $transformHtml('<style>.flow-priority{display:flex;flex-flow:column !important}</style><section class="flow-priority" style="flex-flow:row"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($importantAuthoredFlowResult['blocks'][0]['blockName'] ?? null), 'Stylesheet important flex-flow beats inline normal flex-flow.');

$repeatedAuthoredFlowResult = $transformHtml('<style>.flow-repeat{display:flex;flex-flow:row;flex-direction:row;flex-flow:row-reverse wrap}</style><section class="flow-repeat"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($repeatedAuthoredFlowResult['blocks'][0]['blockName'] ?? null), 'Stylesheet declaration order resolves repeated flex-flow against flex-direction.');

$inlineImportantFlowResult = $transformHtml('<style>.flow-inline-priority{display:flex;flex-flow:column !important}</style><section class="flow-inline-priority" style="flex-direction:row !important"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertSame('core/media-text', $inlineImportantFlowResult['blocks'][0]['blockName'] ?? null, 'Inline important flex-direction beats stylesheet important flex-flow.');

$specificAuthoredFlowResult = $transformHtml('<style>#specific-flow{display:flex;flex-flow:column}.specific-flow{flex-flow:row}</style><section id="specific-flow" class="specific-flow"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($specificAuthoredFlowResult['blocks'][0]['blockName'] ?? null), 'Higher-specificity stylesheet flex-flow beats later lower-specificity rule.');

$tupleSpecificityFlowResult = $transformHtml('<style>#target{display:flex;flex-flow:column}.a.b.c.d.e.f.g.h.i.j.k{flex-flow:row}</style><section id="target" class="a b c d e f g h i j k"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($tupleSpecificityFlowResult['blocks'][0]['blockName'] ?? null), 'ID specificity beats any number of class selectors without scalar carry.');

$attributeValueSpecificityResult = $transformHtml('<style>#target{display:flex;flex-flow:column}[data-token="#fake"]{flex-flow:row}</style><section id="target" data-token="#fake"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($attributeValueSpecificityResult['blocks'][0]['blockName'] ?? null), 'ID-like text inside attribute value does not add ID specificity.');

foreach ( array(
    'display:flex;flex-flow:column;flex-direction:banana',
    'display:flex;flex-direction:column;flex-flow:nope',
    'display:flex;display:banana;flex-direction:column',
) as $invalidIntegrationStyle ) {
    $invalidIntegrationResult = $transformHtml('<section style="' . $invalidIntegrationStyle . '"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
    $assertTrue('core/media-text' !== ($invalidIntegrationResult['blocks'][0]['blockName'] ?? null), 'Transform ignores invalid layout declaration: ' . $invalidIntegrationStyle);
}

$invalidAuthoredLayoutResult = $transformHtml('<style>.invalid-layout{display:flex;flex-flow:column;flex-direction:banana}</style><section class="invalid-layout"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($invalidAuthoredLayoutResult['blocks'][0]['blockName'] ?? null), 'Stylesheet invalid value does not override earlier valid layout declaration.');

$initialOrderResult = $transformHtml('<section style="display:flex"><img src="x.jpg" alt=""><div style="order:0"><p>Copy</p></div></section>');
$assertSame('core/media-text', $initialOrderResult['blocks'][0]['blockName'] ?? null, 'Authored order zero remains eligible for media-text.');

$authoredOrderResult = $transformHtml('<style>.copy{order:2}</style><section><img src="x.jpg"><div class="copy"><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($authoredOrderResult['blocks'][0]['blockName'] ?? null), 'Authored .copy{order:2} declines media-text.');

$importantAuthoredOrderResult = $transformHtml('<style>.ordered-copy{order:1 !important}</style><section style="display:flex"><img src="x.jpg"><div class="ordered-copy" style="order:0"><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($importantAuthoredOrderResult['blocks'][0]['blockName'] ?? null), 'Stylesheet important order beats inline normal order.');

$repeatedAuthoredOrderResult = $transformHtml('<style>.repeated-order{order:1 !important;order:0}</style><section style="display:flex"><img src="x.jpg"><div class="repeated-order"><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($repeatedAuthoredOrderResult['blocks'][0]['blockName'] ?? null), 'Stylesheet declaration importance resolves repeated order declarations.');

$authoredRtlResult = $transformHtml('<style>.shell{display:grid;direction:rtl}</style><section class="shell"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($authoredRtlResult['blocks'][0]['blockName'] ?? null), 'Authored .shell{display:grid;direction:rtl} declines media-text.');

$dirRtlResult = $transformHtml('<section dir="rtl" style="display:grid;grid-template-columns:30% auto"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($dirRtlResult['blocks'][0]['blockName'] ?? null), 'Container dir=rtl declines media-text.');

$svgDataResult = $transformHtml('<section><img src="data:image/svg+xml;base64,AAAA" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($svgDataResult['blocks'][0]['blockName'] ?? null), 'SVG data media URL declines media-text.');

$lastDisplayWinsResult = $transformHtml('<section style="display:flex;display:grid;flex-direction:row-reverse"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertSame('core/media-text', $lastDisplayWinsResult['blocks'][0]['blockName'] ?? null, 'Last duplicate display declaration controls row-reverse gate.');

$lastFlexDirectionWinsResult = $transformHtml('<section style="display:flex;flex-direction:row-reverse;flex-direction:row"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertSame('core/media-text', $lastFlexDirectionWinsResult['blocks'][0]['blockName'] ?? null, 'Last duplicate flex-direction declaration controls row-reverse gate.');

$reviewerLastDisplayResult = $transformHtml('<section style="display:flex;display:block;flex-direction:column"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($reviewerLastDisplayResult['blocks'][0]['blockName'] ?? null), 'Last display:block declaration declines via the mechanism gate, not the stale flex column.');

$reviewerLastDirectionResult = $transformHtml('<section style="display:flex;flex-direction:column;flex-direction:row"><img src="x.jpg"><div><p>Copy</p></div></section>');
$assertSame('core/media-text', $reviewerLastDirectionResult['blocks'][0]['blockName'] ?? null, 'Last flex-direction:row declaration supersedes stale column.');

$linkedVideoResult = $transformHtml('<section><a href="https://e.com/go"><video src="v.mp4"></video></a><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($linkedVideoResult['blocks'][0]['blockName'] ?? null), 'Linked video falls through without media-text.');

$captionResult = $transformHtml('<section class="media-text"><figure><img src="caption.jpg"><figcaption>Caption</figcaption></figure><div><p>Copy</p></div></section>');
$assertSame('core/columns', $captionResult['blocks'][0]['blockName'] ?? null, 'Figcaption decline falls through to existing columns path.');

$ambiguousGalleryResult = $transformHtml(
    '<div class="media-grid" data-layout="grid"><figure><img src="c.jpg" alt="C"></figure><figure class="tile"><img src="d.jpg" alt="D"><figcaption>D caption</figcaption></figure></div>'
);
$assertSame('core/gallery', $ambiguousGalleryResult['blocks'][0]['blockName'] ?? null, 'Two media-bearing figure panes remain core/gallery.');

$threeChildrenResult = $transformHtml('<section style="display:flex"><figure><img src="three.jpg"></figure><div><p>Copy</p></div><aside>Extra</aside></section>');
$assertSame('core/group', $threeChildrenResult['blocks'][0]['blockName'] ?? null, 'Three-child decline falls through to author-owned layout preservation.');

$verticalResult = $transformHtml('<section class="media-text" style="display:flex;flex-direction:column"><figure><img src="stacked.jpg"></figure><div><p>Stacked</p></div></section>');
$assertTrue('core/media-text' !== ($verticalResult['blocks'][0]['blockName'] ?? null), 'Vertical flex decline never emits media-text.');
$assertTrue('core/columns' !== ($verticalResult['blocks'][0]['blockName'] ?? null), 'Vertical flex decline keeps existing columns rejection.');

// Unresolvable var() on gate properties fails closed instead of converting
// with the default layout.
foreach ( array(
    'display:flex;flex-direction:var(--stack-direction)',
    'display:flex;flex-flow:var(--stack-flow)',
    'display:var(--layout-mode)',
    'display:flex;direction:var(--text-direction)',
) as $unresolvableContainerStyle ) {
    $unresolvableContainerResult = $transformHtml('<section style="' . $unresolvableContainerStyle . '"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
    $assertTrue('core/media-text' !== ($unresolvableContainerResult['blocks'][0]['blockName'] ?? null), 'Unresolvable container gate value declines: ' . $unresolvableContainerStyle);
}

$authoredVarDirectionResult = $transformHtml('<style>.token-flow{display:flex;flex-direction:var(--stack-direction)}</style><section class="token-flow"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($authoredVarDirectionResult['blocks'][0]['blockName'] ?? null), 'Stylesheet var() flex-direction declines media-text.');

$varOrderResult = $transformHtml('<section style="display:flex"><img src="x.jpg" alt="" style="order:var(--o)"><div><p>Copy</p></div></section>');
$assertTrue('core/media-text' !== ($varOrderResult['blocks'][0]['blockName'] ?? null), 'Unresolvable child order declines media-text.');

// Inherited RTL declines even when declared on an ancestor.
$ancestorDirResult = $transformHtml('<div dir="rtl"><section style="display:flex"><img src="x.jpg" alt=""><div><p>Copy</p></div></section></div>');
$assertTrue('core/media-text' !== ($ancestorDirResult['blocks'][0]['blockName'] ?? null) && ! str_contains(json_encode($ancestorDirResult['blocks']), 'core\/media-text'), 'Ancestor dir=rtl declines media-text.');

$bodyDirectionResult = $transformHtml('<style>body{direction:rtl}</style><section style="display:flex"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue(! str_contains(json_encode($bodyDirectionResult['blocks']), 'core\/media-text'), 'Inherited body{direction:rtl} declines media-text.');

$nearestLtrResult = $transformHtml('<div dir="rtl"><section dir="ltr" style="display:flex"><img src="x.jpg" alt=""><div><p>Copy</p></div></section></div>');
$assertTrue(str_contains(json_encode($nearestLtrResult['blocks']), 'core\/media-text'), 'Nearest dir=ltr overrides ancestor rtl and converts.');

$dirAutoResult = $transformHtml('<section dir="auto" style="display:flex"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue(! str_contains(json_encode($dirAutoResult['blocks']), 'core\/media-text'), 'dir=auto fails closed and declines media-text.');

// Floated panes decline instead of converting with DOM-order position.
$floatRightResult = $transformHtml('<section><img src="x.jpg" alt="" style="float:right;width:40%"><div><p>Copy</p></div></section>');
$assertTrue(! str_contains(json_encode($floatRightResult['blocks']), 'core\/media-text'), 'Floated media pane declines media-text.');

$authoredFloatResult = $transformHtml('<style>.pull{float:left}</style><section><img src="x.jpg" alt=""><div class="pull"><p>Copy</p></div></section>');
$assertTrue(! str_contains(json_encode($authoredFloatResult['blocks']), 'core\/media-text'), 'Stylesheet-floated text pane declines media-text.');

// Grid templates that cannot express a mediaWidth decline instead of
// silently rendering 50/50.
foreach ( array(
    'display:grid;grid-template-columns:300px auto',
    'display:grid;grid-template-columns:minmax(200px,1fr) 2fr',
    'display:grid;grid-template-columns:none',
    'display:grid;grid-template-columns:var(--cols)',
) as $inexpressibleGridStyle ) {
    $inexpressibleGridResult = $transformHtml('<section style="' . $inexpressibleGridStyle . '"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
    $assertTrue(! str_contains(json_encode($inexpressibleGridResult['blocks']), 'core\/media-text'), 'Inexpressible grid template declines: ' . $inexpressibleGridStyle);
}

$expressibleGridResult = $transformHtml('<section style="display:grid;grid-template-columns:30% auto"><img src="x.jpg" alt=""><div><p>Copy</p></div></section>');
$assertTrue(str_contains(json_encode($expressibleGridResult['blocks']), 'core\/media-text'), 'Percentage grid template still converts.');

// A split-implying class with no authored horizontal CSS renders stacked and
// defers to the columns demotion policy instead of fabricating a side pair.
$classOnlySplitResult = $transformHtml('<div class="hero-grid"><div class="hero-text"><h1>Fresh Bread Daily</h1><p>Baked every morning.</p></div><figure><img src="https://example.com/bread.jpg" alt="Bread"></figure></div>');
$assertTrue(! str_contains(json_encode($classOnlySplitResult['blocks']), 'core\/media-text'), 'Class-implied split without authored CSS declines media-text.');

$classSplitWithCssResult = $transformHtml('<div class="hero-grid" style="display:grid;grid-template-columns:60% auto"><div><h1>Fresh Bread Daily</h1><p>Baked every morning.</p></div><figure><img src="https://example.com/bread.jpg" alt="Bread"></figure></div>');
$assertTrue(str_contains(json_encode($classSplitWithCssResult['blocks']), 'core\/media-text'), 'Class-implied split with authored grid converts.');

// Existing wp-block-media-text markup round-trips through same strict gate.
$roundTripResult = $transformHtml(
    '<div class="wp-block-media-text has-media-on-the-right is-stacked-on-mobile">'
    . '<div class="wp-block-media-text__content"><p>Round trip</p></div>'
    . '<figure class="wp-block-media-text__media"><img src="round-trip.jpg" alt="Round"></figure>'
    . '</div>'
);
$roundTrip = $roundTripResult['blocks'][0] ?? array();
$assertSame('core/media-text', $roundTrip['blockName'] ?? null, 'wp-block-media-text markup passes strict round-trip gate.');
$assertSame('right', $roundTrip['attrs']['mediaPosition'] ?? null, 'Round-trip DOM order restores right position.');
$assertContains('has-media-on-the-right', (string) ($roundTrip['innerHTML'] ?? ''), 'Round-trip save shape restores right class.');

// Media-text style resolution memoizes by the shared presentation cache key.
$memoizedCompilation = new HtmlCompilation();
$memoizedElement = $elementFromHtml('<section style="display:flex"><img src="memo.jpg"><div><p>Memo</p></div></section>');
// Style resolution moved to StyleResolver under #242; reach it through the
// run-scoped compilation collaborator rather than the public facade.
$styleResolverProperty = new ReflectionProperty(HtmlCompilation::class, 'styleResolver');
$memoizedResolver = $styleResolverProperty->getValue($memoizedCompilation);
$sessionProperty = new ReflectionProperty(HtmlCompilation::class, 'session');
$firstMediaStyle = $memoizedResolver->mediaTextPresentation()->mediaTextPresentationStyle($memoizedElement);
$memoizedElement->setAttribute('style', 'display:grid');
$secondMediaStyle = $memoizedResolver->mediaTextPresentation()->mediaTextPresentationStyle($memoizedElement);
$presentationCache = $sessionProperty->getValue($memoizedCompilation)->presentationResolutionCache();
$mediaStyleCache = $presentationCache->mediaTextStyles;
$presentationKey = $presentationCache->elementKey($memoizedElement);
$assertSame('display:flex', $firstMediaStyle, 'Media-text presentation style resolves initial authored style.');
$assertSame($firstMediaStyle, $secondMediaStyle, 'Media-text presentation style reuses cached value for same DOM node.');
$assertSame($firstMediaStyle, $mediaStyleCache[$presentationKey] ?? null, 'Media-text style cache uses shared presentation cache key.');

// Emitted media-text markup passes Runtime serialization validation.
$runtime = new Runtime();
$serializedRoundTrip = $runtime->serializeBlocks(array( $roundTrip ));
$validity = $runtime->validateBlockSerialization($serializedRoundTrip);
$assertSame('pass', $validity['status'] ?? null, 'Emitted media-text markup passes serialization validity.');

// A source `<figure>` that exclusively wraps the matched media/text pane
// through a chain of sole-child wrapper divs has nowhere else to route its
// classes once the pane becomes core/media-text: the block's own wrapper is
// a `<div>`, never a `<figure>`, so a class an author selector keys off the
// figure tag itself (a scroll-reveal state class, `figure.is-visible`, ...)
// would otherwise be silently dropped, permanently hiding the tile.
$elementByClass = static function (string $html, string $tagName, string $className): DOMElement {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    foreach ( $document->getElementsByTagName($tagName) as $candidate ) {
        if ( $candidate instanceof DOMElement && in_array($className, preg_split('/\s+/', trim($candidate->getAttribute('class'))) ?: array(), true) ) {
            return $candidate;
        }
    }

    throw new RuntimeException('Fixture did not produce expected DOMElement.');
};

$fallbacks = array();
$record = array();
$figureWrappedElement = $elementByClass(
    '<figure class="in"><div class="frame"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div></figure>',
    'div',
    'vid'
);
$figureWrapped = $match($figureWrappedElement, array( $paragraph ), $fallbacks, $record);
$assertSame('core/media-text', $figureWrapped['blockName'] ?? null, 'Figure-wrapped image pane still matches core/media-text.');
$assertSame('in', $figureWrapped['attrs']['mediaFigureClassName'] ?? null, 'Enclosing source figure class reaches mediaFigureClassName.');
$assertSame(MediaTextPattern::SOURCE_PADDING_CLASS, $figureWrapped['attrs']['className'] ?? null, 'Enclosing source figure class does not leak onto the wrapper className.');

$fallbacks = array();
$record = array();
$noFigureElement = $elementByClass(
    '<div class="shell"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div>',
    'div',
    'vid'
);
$noFigure = $match($noFigureElement, array( $paragraph ), $fallbacks, $record);
$assertTrue(! array_key_exists('mediaFigureClassName', $noFigure['attrs'] ?? array()), 'No enclosing figure means no mediaFigureClassName.');

$fallbacks = array();
$record = array();
$unclassedFigureElement = $elementByClass(
    '<figure><div class="frame"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div></figure>',
    'div',
    'vid'
);
$unclassedFigure = $match($unclassedFigureElement, array( $paragraph ), $fallbacks, $record);
$assertTrue(! array_key_exists('mediaFigureClassName', $unclassedFigure['attrs'] ?? array()), 'A classless enclosing figure emits no mediaFigureClassName.');

// A figure that also owns unrelated sibling content is not exclusive to this
// media/text pane; its classes describe more than the pane, so they are left
// alone rather than misattributed to the generated media-text block.
$fallbacks = array();
$record = array();
$sharedFigureElement = $elementByClass(
    '<figure class="in"><div class="frame"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div><figcaption>Shared caption</figcaption></figure>',
    'div',
    'vid'
);
$sharedFigure = $match($sharedFigureElement, array( $paragraph ), $fallbacks, $record);
$assertTrue(! array_key_exists('mediaFigureClassName', $sharedFigure['attrs'] ?? array()), 'A figure with a non-wrapper sibling emits no mediaFigureClassName.');

// End-to-end invariant: a source `<figure class="X">` wrapping an image tile
// must still be matched by a literal `figure.X` author selector once
// converted — the exact rule shape a scroll-reveal script depends on
// (`figure { opacity: 0 } figure.X { opacity: 1 }`). Losing this either
// direction (the source figure not staying a `<figure>`, or the class not
// landing on a `<figure>`) leaves the base rule permanently in effect and
// the tile permanently hidden. Only the fix's own `figureSelectorMatches()`
// helper below asserts this by literally parsing and matching the selector
// against the emitted markup, independent of which element carries it.
$figureSelectorMatches = static function (string $selector, string $html): bool {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $parsed = CssSelectorMatcher::parse($selector);
    foreach ( $document->getElementsByTagName('*') as $candidate ) {
        if ( $candidate instanceof DOMElement && CssSelectorMatcher::matches($candidate, $parsed)['matches'] ) {
            return true;
        }
    }

    return false;
};

$collectMediaText = static function (array $blocks) use (&$collectMediaText): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( 'core/media-text' === ($block['blockName'] ?? null) ) {
            return $block;
        }
        if ( is_array($block['innerBlocks'] ?? null) ) {
            $found = $collectMediaText($block['innerBlocks']);
            if ( null !== $found ) {
                return $found;
            }
        }
    }

    return null;
};

// A single "frame" wrapper between the source figure and the matched
// media/text container — the exact shape #2087 fixed and #2101 regressed.
$revealResult = $transformHtml(
    '<figure class="in"><div class="frame"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div></figure>'
);
$revealMediaTextBlock = $collectMediaText($revealResult['blocks'] ?? array());
$assertTrue(is_array($revealMediaTextBlock), 'Reveal fixture converts to a core/media-text block somewhere in the tree.');
$assertContains(
    '<figure class="wp-block-media-text__media in">',
    (string) ($revealMediaTextBlock['innerHTML'] ?? ''),
    'Generated media-text figure carries the source figure class.'
);
$assertTrue(
    $figureSelectorMatches('figure.in', (string) ($revealMediaTextBlock['innerHTML'] ?? '')),
    'A literal figure.in author selector matches an element in the emitted media-text markup.'
);
$assertTrue(
    ! str_contains(json_encode($revealResult['blocks']), 'mediaFigureClassName'),
    'Internal media figure carrier never leaks into serialized block attrs.'
);

// Two "frame"-style wrappers between the source figure and the matched
// container: an even deeper chain than what regressed #2087, proving the
// carrier does not depend on a specific wrapper count.
$deeplyWrappedResult = $transformHtml(
    '<figure class="in"><div class="frame"><div class="inner"><div class="vid" style="display:flex"><img src="photo.jpg"><button class="play" type="button">Play</button></div></div></div></figure>'
);
$deeplyWrappedMediaTextBlock = $collectMediaText($deeplyWrappedResult['blocks'] ?? array());
$assertTrue(is_array($deeplyWrappedMediaTextBlock), 'Deeply wrapped reveal fixture converts to a core/media-text block somewhere in the tree.');
$assertTrue(
    $figureSelectorMatches('figure.in', (string) ($deeplyWrappedMediaTextBlock['innerHTML'] ?? '')),
    'A literal figure.in author selector still matches with two wrapper levels between the source figure and the media/text container.'
);

// The equivalent image case is unaffected: core/image already puts source
// figure classes on its own wrapper figure, unchanged by this fix.
$revealImageResult = $transformHtml('<figure class="in"><img src="photo.jpg" width="100" height="100"></figure>');
$assertSame('core/image', $revealImageResult['blocks'][0]['blockName'] ?? null, 'Image reveal fixture still converts to core/image.');
$assertContains(
    '<figure class="wp-block-image is-resized in blocks-engine-inline-image-leaf blocks-engine-baseline-image-leaf blocks-engine-image">',
    (string) ($revealImageResult['blocks'][0]['innerHTML'] ?? ''),
    'Image case keeps preserving the source figure class on its own wrapper figure, exactly as before.'
);
$assertTrue(
    $figureSelectorMatches('figure.in', (string) ($revealImageResult['blocks'][0]['innerHTML'] ?? '')),
    'A literal figure.in author selector matches the emitted core/image markup too.'
);

// An absolutely-positioned control removed from flow can never be a real
// flex/grid item, so it can never be the container's second pane — the
// unit-level gate declines before text conversion, independent of what the
// control itself contains.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$overlayElement = $elementFromHtml('<section style="display:flex;position:relative"><video src="clip.mp4"></video><button class="play" type="button">Play</button></section>');
$overlayDeclined = $match(
    $overlayElement,
    array( $paragraph ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    false,
    null,
    static fn (DOMElement $sourceElement): string => 'button' === strtolower($sourceElement->tagName)
        ? 'position:absolute;inset:0'
        : $sourceElement->getAttribute('style')
);
$assertNull($overlayDeclined, 'Out-of-flow text-side control declines media-text.');
$assertSame(0, $record['convertCalls'], 'Out-of-flow gate runs before text conversion.');
$assertSame(array( array( 'reason' => 'existing' ) ), $fallbacks, 'Out-of-flow decline leaves host fallbacks unchanged.');

$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$fixedOverlayElement = $elementFromHtml('<section style="display:flex"><video src="clip.mp4"></video><button class="play" type="button">Play</button></section>');
$fixedOverlayDeclined = $match(
    $fixedOverlayElement,
    array( $paragraph ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    false,
    null,
    static fn (DOMElement $sourceElement): string => 'button' === strtolower($sourceElement->tagName)
        ? 'position:fixed;top:0;left:0'
        : $sourceElement->getAttribute('style')
);
$assertNull($fixedOverlayDeclined, 'Fixed-position text-side control also declines media-text.');

// In-flow positioning (relative/sticky/static, or no position at all) never
// disqualifies a genuine text pane: only out-of-flow positions do.
foreach ( array( '', 'position:relative', 'position:sticky;top:0', 'position:static' ) as $inFlowPosition ) {
    $fallbacks = array();
    $record = array();
    $inFlowElement = $elementFromHtml('<section style="display:flex"><img src="photo.jpg"><div><p>Watch</p></div></section>');
    $inFlowBlock = $match(
        $inFlowElement,
        array( $paragraph ),
        $fallbacks,
        $record,
        array(),
        false,
        false,
        null,
        false,
        null,
        static fn (DOMElement $sourceElement): string => 'div' === strtolower($sourceElement->tagName)
            ? $inFlowPosition
            : $sourceElement->getAttribute('style')
    );
    $assertSame('core/media-text', $inFlowBlock['blockName'] ?? null, 'In-flow text-side position remains eligible: ' . json_encode($inFlowPosition));
}

// An unresolvable `position` on the text side fails closed, exactly like the
// other strict gates: it might be absolute, so the pattern must not guess.
$fallbacks = array( array( 'reason' => 'existing' ) );
$record = array();
$unresolvablePositionElement = $elementFromHtml('<section style="display:flex"><video src="clip.mp4"></video><div><p>Watch</p></div></section>');
$unresolvablePositionBlock = $match(
    $unresolvablePositionElement,
    array( $paragraph ),
    $fallbacks,
    $record,
    array(),
    true,
    false,
    null,
    false,
    null,
    static fn (DOMElement $sourceElement): string => 'div' === strtolower($sourceElement->tagName)
        ? 'position:var(--overlay-position)'
        : $sourceElement->getAttribute('style')
);
$assertNull($unresolvablePositionBlock, 'Unresolvable text-side position declines media-text.');
$assertSame(0, $record['convertCalls'], 'Unresolvable text-side position runs before text conversion.');

// End-to-end: the reported shape — a video with an absolutely-positioned
// play-button overlay authored entirely through class-based CSS (the
// overlay is not identified by tag name or class name, only by its own
// `position: absolute; inset: 0`).
$overlayStylesheet = '<style>'
    . '.frame{display:flex;justify-content:center}'
    . '.vid{position:relative;display:flex;justify-content:center;max-width:100%}'
    . '.vid .play{position:absolute;inset:0;width:100%;height:100%;display:grid;place-items:center}'
    . '</style>';
$overlayVideoResult = $transformHtml(
    $overlayStylesheet
    . '<figure class="in"><div class="frame"><div class="vid">'
    . '<video src="clip.mp4" poster="clip.jpg" width="1280" height="720"></video>'
    . '<button class="play" type="button" aria-label="Play video"><svg aria-hidden="true"></svg></button>'
    . '</div></div></figure>'
);
$overlayVideoBlocks = $overlayVideoResult['blocks'] ?? array();
$assertTrue(null === $collectMediaText($overlayVideoBlocks), 'An absolutely-positioned overlay control never produces core/media-text anywhere in the tree.');
$overlayVideoJson = json_encode($overlayVideoBlocks);
$assertTrue(is_string($overlayVideoJson) && ! str_contains($overlayVideoJson, '"core/media-text"'), 'Overlay video fixture emits no core/media-text block.');
$findBlockByName = static function (array $blocks, array $names) use (&$findBlockByName): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( in_array($block['blockName'] ?? null, $names, true) ) {
            return $block;
        }
        if ( is_array($block['innerBlocks'] ?? null) ) {
            $found = $findBlockByName($block['innerBlocks'], $names);
            if ( null !== $found ) {
                return $found;
            }
        }
    }

    return null;
};
$overlayVideoBlockNode = $findBlockByName($overlayVideoBlocks, array( 'core/video', 'core/html' ));
$assertTrue(is_array($overlayVideoBlockNode), 'Overlay video fixture still emits a video-carrying block.');
$overlayVideoMarkup = (string) ($overlayVideoBlockNode['innerHTML'] ?? '');
$overlayVideoCss = implode("\n", array_column($overlayVideoResult['assets'] ?? array(), 'content'));
$assertContains('width:1280px;height:720px;', $overlayVideoCss, 'Video keeps its source dimensions as CSS rather than media-text pane sizing.');
$assertTrue(! str_contains($overlayVideoMarkup, 'width=') && ! str_contains($overlayVideoMarkup, 'height='), 'Video omits dimensions that core save drops.');
$assertTrue(! str_contains($overlayVideoJson, '"mediaWidth"'), 'No mediaWidth (media-text pane share) attribute is fabricated anywhere in the tree.');

$overlayButtonBlock = $findBlockByName($overlayVideoBlocks, array( 'core/button' ));
$assertTrue(is_array($overlayButtonBlock), 'The overlay control survives conversion as a real, editable block.');
$overlayButtonMarkup = (string) ($overlayButtonBlock['innerHTML'] ?? '');
$assertContains('<button', $overlayButtonMarkup, 'The overlay control keeps a native button role in the saved markup.');
$assertContains('Play video', $overlayButtonMarkup, 'The overlay control keeps its accessible label text in the saved markup.');

$overlayValidity = ( new Runtime() )->validateBlockSerialization($overlayVideoBlocks);
$assertSame('pass', $overlayValidity['status'] ?? null, 'Overlay video fixture passes serialization validity.');
$overlayFindings = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator() )->findings($overlayVideoBlocks);
$assertSame(array(), $overlayFindings, 'Overlay video fixture passes the canonical save-shape validator.');

// The same shape generalizes to an image with an absolutely-positioned
// badge: overlays are recognized by their own CSS, not by tag name.
$overlayImageResult = $transformHtml(
    '<style>.tile{position:relative;display:flex}.tile .badge{position:absolute;inset:0 auto auto 0}</style>'
    . '<div class="tile"><img src="photo.jpg" width="640" height="480" alt="Product"><span class="badge">New</span></div>'
);
$overlayImageJson = json_encode($overlayImageResult['blocks'] ?? array());
$assertTrue(is_string($overlayImageJson) && ! str_contains($overlayImageJson, '"core/media-text"'), 'Absolutely-positioned badge over an image never produces core/media-text.');

// Regression: the same container shape with a genuine, in-flow text pane
// (no positioning CSS anywhere) still converts to core/media-text — the
// overlay gate must not over-fire on ordinary media/text sections.
$genuineTwoPaneResult = $transformHtml(
    '<style>.frame{display:flex;justify-content:center}.vid{display:flex;justify-content:center;max-width:100%}</style>'
    . '<figure class="in"><div class="frame"><div class="vid">'
    . '<img src="photo.jpg" width="1280" height="720">'
    . '<div><h2>About this clip</h2><p>Behind the scenes footage.</p></div>'
    . '</div></div></figure>'
);
$genuineTwoPaneBlock = $collectMediaText($genuineTwoPaneResult['blocks'] ?? array());
$assertTrue(is_array($genuineTwoPaneBlock), 'A genuine in-flow media/text pair still converts to core/media-text.');
$assertSame('core/heading', $genuineTwoPaneBlock['innerBlocks'][0]['blockName'] ?? null, 'Genuine two-pane text side keeps its heading identity.');

// Out-of-flow media sizes against its source wrapper (the containing block),
// not a media-text grid track. Replacing that wrapper with media-text's figure
// lets the image resolve against the viewport, so the pattern declines and the
// authored wrapper survives with its stylesheet positioning.
$positionedMediaHtml = '<style>.hero{display:grid;grid-template-columns:1.35fr 1fr}.hero-media{position:relative;min-height:560px;overflow:hidden}.hero-media img{width:100%;height:100%;object-fit:cover;position:absolute}</style>'
    . '<section class="hero"><div class="hero-text"><h1>Heading</h1><p>Copy beside a cover image.</p></div>'
    . '<div class="hero-media"><img src="photo.jpg" alt="Photo"></div></section>';
$positionedMediaResult = $transformHtml($positionedMediaHtml);
$assertNull($collectMediaText($positionedMediaResult['blocks'] ?? array()), 'Absolutely positioned media keeps its source wrapper instead of lowering to core/media-text.');
$fixedMediaResult = $transformHtml(str_replace('position:absolute}', 'position:fixed}', $positionedMediaHtml));
$assertNull($collectMediaText($fixedMediaResult['blocks'] ?? array()), 'Fixed-position media also declines core/media-text.');
$inFlowMediaResult = $transformHtml(str_replace(';position:absolute}', '}', $positionedMediaHtml));
$assertTrue(is_array($collectMediaText($inFlowMediaResult['blocks'] ?? array())), 'In-flow media in the same layout still lowers to core/media-text.');

// Authored flex geometry must survive lowering, including the visual pane.
// Vary each independent contract so no single incidental declaration gates
// the reproduction, and retain a representable Media & Text control.
$geometryCases = array();
$mediaTextCoreCss = '.wp-block-media-text{display:grid;grid-template-columns:50% 1fr;align-items:center}'
    . '.wp-block-media-text.has-media-on-the-right{grid-template-columns:1fr 50%}'
    . '.wp-block-media-text__media{grid-column:1;grid-row:1;margin:0}'
    . '.wp-block-media-text__content{grid-column:2;grid-row:1;padding:0 8%;word-break:break-word}'
    . '.has-media-on-the-right>.wp-block-media-text__media{grid-column:2}'
    . '.has-media-on-the-right>.wp-block-media-text__content{grid-column:1}'
    . '.wp-block-media-text__media img{height:auto;max-width:unset;width:100%;vertical-align:middle}'
    . '.wp-block-image{margin:0 0 1em}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}'
    . '.is-layout-flex{display:flex;flex-wrap:wrap;align-items:center}.is-layout-flex>*{margin:0}'
    . '@media(max-width:600px){.wp-block-media-text.is-stacked-on-mobile{grid-template-columns:100%!important}'
    . '.wp-block-media-text.is-stacked-on-mobile>.wp-block-media-text__media{grid-column:1;grid-row:1}'
    . '.wp-block-media-text.is-stacked-on-mobile>.wp-block-media-text__content{grid-column:1;grid-row:2}}';
foreach ( array(
    'authored row' => array( 'gap:80px', 'flex:1 1 0%;max-width:480px', 'flex:1.2 1 0%', '', false ),
    'gap alone' => array( 'gap:80px', 'flex:1', 'flex:1', '', false ),
    'column bound alone' => array( '', 'flex:1;max-width:480px', 'flex:1', '', false ),
    'unequal growth alone' => array( '', 'flex:1', 'flex:1.2', '', false ),
    'visual decoration alone' => array( '', 'flex:1', 'flex:1;perspective:1000px', '', false ),
    'responsive row' => array( 'gap:80px', 'flex:1 1 0%;max-width:480px', 'flex:1.2 1 0%;perspective:1000px', '@media(max-width:600px){.row{flex-direction:column;gap:24px}.copy,.visual{max-width:100%;width:100%}}', false ),
    'representable split' => array( '', 'flex:1', 'flex:1', '', true ),
) as $label => [$rowStyle, $copyStyle, $visualStyle, $breakpoint, $promotes] ) {
    $source = '<style>body{margin:0}.row{max-width:1200px;margin:0 auto;display:flex;align-items:center;justify-content:space-between;' . $rowStyle . '}'
        . '.copy{' . $copyStyle . '}.copy h2{font-size:46px;line-height:1.12;margin:0 0 25px}'
        . '.visual{' . $visualStyle . ';display:flex;justify-content:center;align-items:center}'
        . '.visual img{width:100%;max-width:780px;height:auto;display:block}'
        . '.visual::before{content:"";position:absolute;width:80%;height:80%;background:gold;filter:blur(30px)}' . $breakpoint . '</style>'
        . '<div class="row"><div class="copy"><h2>Complete care for your computer in one click</h2><p>A short paragraph that explains the product in a couple of lines of body copy.</p></div>'
        . '<div class="visual"><img src="shot.png" width="1600" height="1000" alt="Dashboard"></div></div>';
    $compiled = $transformHtml($source);
    $blocks = $compiled['blocks'];
    $assertSame($promotes ? 'core/media-text' : 'core/group', $blocks[0]['blockName'] ?? null, $label . ': select a geometry-preserving composition.');
    $assertSame(array(), $compiled['fallbacks'], $label . ': no HTML fallback.');
    $assertSame('pass', (new Runtime())->validateBlockSerialization($blocks)['status'] ?? null, $label . ': valid block serialization.');
    $assertSame(array(), (new \Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator())->findings($blocks), $label . ': canonical save shape.');
    if ( $promotes ) {
        continue;
    }
    $assertContains('copy', (string) ($blocks[0]['innerBlocks'][0]['attrs']['className'] ?? ''), $label . ': text stays a direct flex item.');
    $visual = $blocks[0]['innerBlocks'][1] ?? array();
    $assertSame('core/group', $visual['blockName'] ?? null, $label . ': retain visual wrapper.');
    $assertContains('visual', (string) ($visual['attrs']['className'] ?? ''), $label . ': retain visual styling hook.');
    $assertSame('core/image', $visual['innerBlocks'][0]['blockName'] ?? null, $label . ': image stays editable inside wrapper.');
    $css = implode("\n", array_column($compiled['assets'], 'content'));
    foreach ( array_filter(array( $rowStyle, $copyStyle, $visualStyle, 'font-size:46px;line-height:1.12', 'margin:0 0 25px', 'width:100%;max-width:780px;height:auto;display:block', 'filter:blur(30px)' )) as $declaration ) {
        $assertContains($declaration, $css, $label . ': retain authored geometry and decoration.');
    }
    if ( '' !== $breakpoint ) {
        $assertContains('flex-direction:column;gap:24px', $css, $label . ': retain stacked mobile geometry.');
    }
    // Match source and compiled boxes in the browser, with the core frontend
    // rules relevant to these blocks (including Media & Text's grid/padding).
    // Every case and width is measured by the one Chromium launch below.
    foreach ( '' === $breakpoint ? array(1440) : array(1440, 390) as $width ) {
        $geometryCases[] = array('label' => $label, 'width' => $width, 'pages' => array($source, '<style>' . $mediaTextCoreCss . '</style><style>' . $css . '</style>' . $compiled['serialized_blocks']));
    }
}
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ( '' !== $chrome && array() !== $geometryCases ) {
    $probe = '<script>addEventListener("load",()=>{parent.document.body.dataset["boxes"+frameElement.dataset.key]=JSON.stringify(["h2","img"].map(s=>{const r=document.querySelector(s).getBoundingClientRect();return [r.x,r.y,r.width,r.height]}))});</script>';
    $frames = '';
    foreach ( $geometryCases as $index => $case ) {
        foreach ( $case['pages'] as $side => $page ) {
            // Supply neutral intrinsic media, not a broken file URL.
            $page = str_replace('shot.png', 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%221600%22 height=%221000%22/%3E', $page);
            $frame = '<!doctype html><html><body>' . $page . $probe . '</body></html>';
            $frames .= '<iframe data-key="' . (2 * $index + $side) . '" style="display:block;border:0;width:' . $case['width'] . 'px;height:900px" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>';
        }
    }
    $file = tempnam(sys_get_temp_dir(), 'flex-geometry-') . '.html';
    try {
        file_put_contents($file, '<!doctype html><body>' . $frames . '</body>');
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --window-size=1440,900 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    } finally {
        unlink($file);
        unlink(substr($file, 0, -5));
    }
    foreach ( $geometryCases as $index => $case ) {
        $boxes = array();
        foreach ( array(0, 1) as $side ) {
            preg_match('/data-boxes' . (2 * $index + $side) . '="([^"]+)"/', $output, $match);
            $boxes[] = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        }
        $label = $case['label'];
        $width = $case['width'];
        $assertTrue(is_array($boxes[0]) && is_array($boxes[1]), $label . ': browser measured source and compiled output.');
        foreach ( $boxes[0] ?? array() as $boxIndex => $box ) {
            foreach ( $box as $axis => $value ) {
                $assertTrue(isset($boxes[1][$boxIndex][$axis]) && abs($value - $boxes[1][$boxIndex][$axis]) <= 1, $label . ': h2/img boxes match within 1px at ' . $width . ': ' . json_encode($boxes));
            }
        }
    }
}

if ( 0 === $failures ) {
    echo "media text pattern ok\n";
}

exit(0 === $failures ? 0 : 1);
