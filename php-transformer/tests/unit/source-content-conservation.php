<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceContentConservationReporter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ContentConservation;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Issue #6456: rendered source text that reaches no emitted block is a named
// html_content_dropped finding, not a silent drop.

$assert = static function (bool $condition, string $message, mixed $context = null): void {
    if ( ! $condition ) {
        throw new RuntimeException($message . ( null === $context ? '' : ': ' . json_encode($context, JSON_UNESCAPED_SLASHES) ));
    }
};
$dropped = static fn (array $result): array => array_values(array_filter(
    $result['diagnostics'] ?? array(),
    static fn (array $diagnostic): bool => SourceContentConservationReporter::CODE === ( $diagnostic['code'] ?? null )
));
$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray();

// The #6440 fixture: a product wrapper whose gallery survives while its
// heading and description silently vanished.
$fixture = '<!DOCTYPE html><html lang="en"><head><title>Sample</title></head><body><main><item-info><div><div class="product product--thumbnail_slider"><div><item-gallery><item-slider><ul><li><div><item-opener><div><img src="/media/p.jpg" alt="Photo"></div></item-opener></div></li><li><div><item-opener><div><img src="/media/p.jpg" alt="Photo"></div></item-opener></div></li></ul></item-slider><item-slider><ul><li><button><img srcset="/media/thumb1.webp 416w, /media/thumb1-s.webp 104w" width="416"></button></li><li><button><img srcset="/media/thumb2.webp 416w, /media/thumb2-s.webp 104w" width="416"></button></li></ul></item-slider></item-gallery></div><div><section><div><h1>Sample product</h1><p>Short description of the product.</p></div></section></div></div></div></item-info></main></body></html>';
// #6475 fixed the #6440 drop: the wrapper now keeps its heading and
// description, so the check must stay quiet on it.
$result = $transform($fixture);
$assert(str_contains((string) $result['serialized_blocks'], 'Sample product'), 'The #6440 fixture keeps its heading on trunk', $result['serialized_blocks']);
$assert(array() === $dropped($result), 'The #6440 fixture yields no html_content_dropped finding once its content survives', $dropped($result));

// A definition term beside a block-level description used to vanish while
// its description survived. The list now keeps its terms, so the check stays
// quiet on it.
$definitionList = '<!DOCTYPE html><html lang="en"><head><title>Glossary</title></head><body><main><dl><dt>Term</dt><dd><p>Block-level description</p></dd></dl></main></body></html>';
$definitionResult = $transform($definitionList);
$assert(str_contains((string) $definitionResult['serialized_blocks'], 'Term'), 'A definition term beside a block-level description survives conversion', $definitionResult['serialized_blocks']);
$assert(array() === $dropped($definitionResult), 'A definition list that keeps its terms yields no html_content_dropped finding', $dropped($definitionResult));

// A converter that drops a subtree is named, not silent: the term is missing
// from the emitted markup while its description survives.
$lossyDocument = new DOMDocument();
$lossyDocument->loadHTML('<!DOCTYPE html><html><body><main><dl><dt>Term</dt><dd><p>Block-level description</p></dd></dl></main></body></html>', LIBXML_NOERROR);
$lossyBody = $lossyDocument->getElementsByTagName('body')->item(0);
$findings = ( new SourceContentConservationReporter() )->evaluate($lossyBody, array('<!-- wp:paragraph --><p>Block-level description</p><!-- /wp:paragraph -->'), array());
$assert(1 === count($findings) && in_array('Term', $findings[0]['lost_text'], true), 'A definition term lost from its list is reported', $findings);
$finding = $findings[0];
$assert(SourceContentConservationReporter::CODE === $finding['code'] && 'content_loss' === $finding['loss_class'] && 'warning' === $finding['severity'], 'The finding is a content-loss warning', $finding);
$assert(is_string($finding['selector'] ?? null) && '' !== $finding['selector'], 'The finding names the dropped subtree', $finding);

// The site plan counts a converter's dropped content the same as plan loss.
$compiled = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $definitionList)))->toArray();
$plan = ( new WordPressSitePlan() )->fromResult($compiled);
$assert(0 === ( $plan['quality']['metrics']['content_loss_count'] ?? null ), 'The site plan counts no loss for a fully kept page', $plan['quality']['metrics'] ?? array());
$plan['diagnostics'][] = $finding;
$metrics = ContentConservation::check($plan, $compiled['source_reports']['compiled_site']['pages'])['quality']['metrics'] ?? array();
$assert(1 === ( $metrics['content_loss_count'] ?? 0 ), 'The site plan counts the dropped content', $metrics);

// Content that conversion keeps, or that never renders, is no finding.
$negatives = array(
    'script, style and template' => '<body><main><p>Visible copy</p><script>var message = "Script words";</script><style>.x::after{content:"Style words"}</style><template><p>Template words</p></template><noscript>Enable scripts please</noscript></main></body>',
    'hidden and inert' => '<body><main><p>Visible copy</p><div hidden><p>Hidden words</p></div><div inert style="display:none"><p>Inert words</p></div><p style="display:none">Inline hidden words</p></main></body>',
    'aria-hidden and visually hidden' => '<body><main><a href="/photo"><span class="screen-reader-text">View fullsize</span><img src="/photo.webp" alt="Photo"></a><div aria-hidden="true" role="presentation">Ghost copy words</div><p>Visible copy</p></main></body>',
    'stylesheet hidden at every viewport' => '<body><style>.mf{display:none}</style><main><p class="mf">Never shown words</p><p>Visible copy</p></main></body>',
    // A stylesheet rule, not a class name or inline style, clips the slide
    // status out of sight; the rebuilt carousel announces its own.
    'stylesheet visually clipped' => '<body><style>.status{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}</style><main><div class="slider" id="g" data-blocks-engine-capture-gallery data-blocks-engine-capture-gallery-source="#g" data-blocks-engine-capture-gallery-index="0"><div class="track" data-blocks-engine-capture-gallery-stage data-blocks-engine-capture-gallery-initial="0"><div class="slide" data-blocks-engine-capture-gallery-frame="0"><img src="a.jpg" alt=""></div><div class="slide" data-blocks-engine-capture-gallery-frame="1" hidden><img src="b.jpg" alt=""></div><div class="status" aria-live="off">Slide 1 of 2.</div></div><div class="prev" role="button" tabindex="0" aria-label="Previous slide" data-blocks-engine-capture-gallery-direction="-1"></div><div class="next" role="button" tabindex="0" aria-label="Next slide" data-blocks-engine-capture-gallery-direction="1"></div></div><p>Visible copy</p></main></body>',
    'responsive counterparts' => '<body><style>.desk{display:block}.mob{display:none}@media(max-width:600px){.desk{display:none}.mob{display:block}}</style><header><nav class="desk" aria-label="Main"><a href="/">Home</a><a href="/about/">About us</a></nav><nav class="mob" aria-label="Mobile"><a href="/">Home</a><a href="/about/">About us</a></nav></header><main><p>Visible copy</p></main></body>',
    'generated block content attributes' => '<body><main><ul class="products"><li class="column"><product-card class="product-card"><figure><a href="/products/alpha"><img src="Alpha.jpg" alt="Alpha"></a></figure><h2><a href="/products/alpha">Alpha</a></h2><span>$145.000</span></product-card></li><li class="column"><product-card class="product-card"><figure><a href="/products/beta"><img src="Beta.jpg" alt="Beta"></a></figure><h2><a href="/products/beta">Beta</a></h2><span>$145.000</span></product-card></li></ul></main></body>',
    'plain conversion' => '<body><main><h1>Title words</h1><p>Body with <strong>bold</strong> and <a href="/x">link text</a>.</p><ul><li>First item</li><li>Second item</li></ul><blockquote><p>Quoted words</p></blockquote></main></body>',
);
foreach ( $negatives as $name => $html ) {
    $findings = $dropped($transform($html));
    $assert(array() === $findings, $name . ' produces no html_content_dropped finding', $findings);
}

// The generated-block negative only proves something when the text truly
// lives in a block attribute rather than in saved HTML.
$generated = $transform($negatives['generated block content attributes']);
$assert(str_contains((string) $generated['serialized_blocks'], '"content":'), 'Product cards convert to a generated block carrying a content attribute', $generated['serialized_blocks']);

echo "source-content-conservation: ok\n";
