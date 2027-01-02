<?php
declare(strict_types=1);

/**
 * A synthetic paragraph stands for inline source content: a text-only inline
 * element it was retagged from (`<span class="track-dur">`) or loose text. It
 * gets an inline box, not display:contents, so it keeps the source element's
 * own geometry (a flex parent blockifies it into the same item) and the
 * editor can focus it: an element with no box cannot take focus, so its
 * RichText never selects its block. A paragraph that only carries a source
 * anchor keeps its source layout, and a text-only source div is one lowered
 * paragraph that keeps its own padded block box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};
$css = static function (array $result): string {
    return implode("\n", array_map(static fn (array $asset): string => (string) ( $asset['content'] ?? '' ), (array) ( $result['assets'] ?? array() )));
};

$synthetic = SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS;
$sourceBox = SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS;
$inlineRule = ':where(p.' . $synthetic . ':not(.' . $sourceBox . ')){display:inline}';
$anchorRule = ':where(p.' . $synthetic . ':not(.' . $sourceBox . '):has(>a)){display:contents}';

$tracklist = ( new HtmlTransformer() )->transform(
    '<style>.tracklist li{display:flex;align-items:baseline;gap:1.25rem}.track-num{min-width:1.5rem}.track-title{flex:1}</style>'
    . '<ul class="tracklist"><li><span class="track-num">01</span><span class="track-title">Kindling</span><span class="track-dur">3:42</span></li></ul>'
)->toArray();
$tracklistMarkup = (string) ( $tracklist['serialized_blocks'] ?? '' );
$tracklistCss = $css($tracklist);
$assert(str_contains($tracklistMarkup, '<p class="track-title ' . $synthetic . '">Kindling</p>'), 'a text-only flex-item span is retagged as a synthetic paragraph carrying its class', $tracklistMarkup);
$assert(str_contains($tracklistCss, $inlineRule), 'a synthetic paragraph gets an inline box that a flex parent blockifies like the source span');
$assert(! str_contains($tracklistCss, ':where(p.' . $synthetic . ':not(.' . $sourceBox . ')){display:contents}'), 'a synthetic paragraph is not boxless, so min-width/flex and editor focus apply to it');
$assert(str_contains($tracklistCss, $anchorRule), 'layout-owning anchor carriers remain transparent');

$badge = ( new HtmlTransformer() )->transform(
    '<style>.card{position:relative}.featured-badge{position:absolute;top:-11px;padding:4px 14px;background:#e8a020}</style>'
    . '<div class="card"><div class="featured-badge">Most popular</div><h3>Pro</h3></div>'
)->toArray();
$badgeMarkup = (string) ( $badge['serialized_blocks'] ?? '' );
$assert(str_contains($badgeMarkup, 'featured-badge') && str_contains($badgeMarkup, HtmlCompilation::LOWERED_PARAGRAPH_CLASS) && ! preg_match('/<p class="[^"]*featured-badge[^"]*' . $synthetic . '/', $badgeMarkup), 'a text-only source div is one lowered paragraph that keeps its padded, positioned box', $badgeMarkup);
$assert('pass' === ( $badge['source_reports']['wp_block_validity']['status'] ?? '' ), 'the lowered badge paragraph remains editor-valid');

// Both unmarked and data-only spans must avoid UA paragraph margins.
foreach ( array('plain' => '', 'data hook' => ' data-hook="x"') as $label => $attributes ) {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<style>.price{display:inline-block;font-size:26px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}</style><main><div class="price"><span' . $attributes . '>R$ 85,00</span><span class="sr-only">Price</span></div></main>'),
    ))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $markup);
    $paragraphs = ( new DOMXPath($dom) )->query('//p[contains(., "R$ 85,00")]');
    $assert(1 === $paragraphs->length, $label . ': price has one paragraph carrier', $markup);
    $paragraph = $paragraphs->item(0);
    $assert($paragraph instanceof DOMElement && in_array($synthetic, explode(' ', $paragraph->getAttribute('class')), true), $label . ': price inline carrier resets paragraph margins', $markup);
    $assert($paragraph instanceof DOMElement && ! str_contains($paragraph->getAttribute('class'), SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS), $label . ': no undecorated-anchor class without anchors');
}

// A full-width label must size the flex item, not its inner RichText mark,
// even if the flex row only becomes visible at the narrow breakpoint.
$choices = ( new HtmlTransformer() )->transform(
    '<style>.options{display:flex;flex-wrap:wrap;gap:8px;align-items:center}'
    . '.options>span{font-weight:700;min-width:3em}.compact{display:none}'
    . '@media(max-width:720px){.compact{display:flex}.options>span{width:100%}}</style>'
    . '<main><div class="options"><span>Finish</span><button type="button">Matte</button><button type="button">Gloss</button></div>'
    . '<div class="options compact"><span>Size</span><button type="button">Large</button><button type="button">Small</button></div></main>'
)->toArray();
$choicesDom = new DOMDocument();
$choicesDom->loadHTML((string) $choices['serialized_blocks'], LIBXML_NOERROR);
$xpath = new DOMXPath($choicesDom);
foreach ( array( 'Finish', 'Size' ) as $label ) {
    $item = $xpath->query('//div[contains(@class,"options")]/p[normalize-space(.)="' . $label . '"]')->item(0);
    $matched = false;
    ( new CssStylesheetTransformer() )->transformStyleRules($css($choices), static function (string $selectors, string $body, array $conditions) use ($item, &$matched): string {
        if ( $item instanceof DOMElement && 'width:100%' === trim($body) && array( '@media(max-width:720px)' ) === $conditions ) {
            foreach ( CssStylesheetTransformer::splitSelectorList($selectors) ?? array() as $selector ) {
                $matched = $matched || CssSelectorMatcher::matches($item, CssSelectorMatcher::parse($selector))['matches'];
            }
        }
        return $body;
    });
    $assert($matched, $label . ': the narrow breakpoint sizes the flex item itself');
}

if ( $failures > 0 ) {
    fwrite(STDERR, "synthetic paragraph inline box: {$failures} failed, {$passes} passed\n");
    exit(1);
}
echo "synthetic paragraph inline box passed: {$passes} assertions\n";
