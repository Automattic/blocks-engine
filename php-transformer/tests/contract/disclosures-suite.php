<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$accordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item active"><button class="faq-question" aria-expanded="true" aria-controls="answer-a">What is covered?</button><div id="answer-a" class="faq-answer"><p>Assessment and treatment planning.</p></div></div><div class="faq-item"><button class="faq-question" aria-expanded="false" aria-controls="answer-b">How long is a visit?</button><div id="answer-b" class="faq-answer"><p>Most visits take 45 minutes.</p></div></div></section>')->toArray();
$accordionBlock = $accordionResult['blocks'][0] ?? array();
$accordionItems = $accordionBlock['innerBlocks'] ?? array();
$assert('core/accordion' === ($accordionBlock['blockName'] ?? null), 'clean FAQ containers convert to core accordion');
$assert(2 === count($accordionItems), 'accordion conversion preserves repeated items');
$assert('core/accordion-item' === ($accordionItems[0]['blockName'] ?? null), 'accordion conversion emits core accordion items');
$assert(true === ($accordionItems[0]['attrs']['openByDefault'] ?? null), 'accordion conversion maps obvious expanded state');
$assert('What is covered?' === ($accordionItems[0]['innerBlocks'][0]['attrs']['title'] ?? null), 'accordion conversion preserves item heading text');
$assert('core/accordion-panel' === ($accordionItems[0]['innerBlocks'][1]['blockName'] ?? null), 'accordion conversion emits core accordion panels');
$assert('Assessment and treatment planning.' === ($accordionItems[0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['content'] ?? null), 'accordion conversion preserves panel text');
$assert(str_contains((string) ($accordionResult['serialized_blocks'] ?? ''), '<!-- wp:accordion '), 'accordion conversion serializes native accordion block comments');

$decorativeAccordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item"><button aria-controls="answer-a"><svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is covered?</button><div id="answer-a"><p>Assessment and treatment planning.</p></div></div><div class="faq-item"><button aria-controls="answer-b">How long is a visit?</button><div id="answer-b"><p>Most visits take 45 minutes.</p></div></div></section>')->toArray();
$assert('What is covered?' === ($decorativeAccordionResult['blocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['title'] ?? null), 'accordion labels omit decorative SVG and hidden text');

$complexAccordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item"><button aria-controls="a">Question A</button><div id="a"><script src="accordion.js"></script><p>Answer A</p></div></div><div class="faq-item"><button aria-controls="b">Question B</button><div id="b"><p>Answer B</p></div></div></section>')->toArray();
$assert('core/accordion' !== (($complexAccordionResult['blocks'][0] ?? array())['blockName'] ?? null), 'runtime-heavy accordion markup is not forced into native accordion');

$detailsAccordionResult = ( new HtmlTransformer() )->transform('<div class="accordion"><details open><summary>Can I reschedule?</summary><p>Yes, with notice.</p></details><details><summary>Do you take cards?</summary><p>Yes.</p></details></div>')->toArray();
$detailsAccordionItems = $detailsAccordionResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/accordion' === (($detailsAccordionResult['blocks'][0] ?? array())['blockName'] ?? null), 'repeated details inside accordion wrappers convert to core accordion');
$assert(true === ($detailsAccordionItems[0]['attrs']['openByDefault'] ?? null), 'details open state maps to accordion item open state');
$assert('Can I reschedule?' === ($detailsAccordionItems[0]['innerBlocks'][0]['attrs']['title'] ?? null), 'details summary text maps to accordion heading');
$assert('Yes, with notice.' === ($detailsAccordionItems[0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['content'] ?? null), 'details body text maps to accordion panel');

$openDetailsResult = ( new HtmlTransformer() )->transform('<details open><summary>Open summary</summary><p>Open content.</p></details>')->toArray();
$openDetailsBlock = $openDetailsResult['blocks'][0] ?? array();
$openDetailsMarkup = (string) ($openDetailsResult['serialized_blocks'] ?? '');
$assert('core/details' === ($openDetailsBlock['blockName'] ?? null), 'open native details converts to core/details');
$assert(true === ($openDetailsBlock['attrs']['showContent'] ?? null), 'open native details maps to the core/details showContent attribute');
$assert(str_contains($openDetailsMarkup, '<details class="wp-block-details" open><summary>Open summary</summary>'), 'open native details serializes the frontend open attribute before its summary');
$assert(strpos($openDetailsMarkup, '<summary>Open summary</summary>') < strpos($openDetailsMarkup, '<p>Open content.</p>'), 'open native details preserves summary before content through final serialization');
$assert('pass' === ($openDetailsResult['source_reports']['wp_block_validity']['status'] ?? ''), 'open native details serialization remains Gutenberg-valid');

$closedDetailsResult = ( new HtmlTransformer() )->transform('<details><summary>Closed summary</summary><p>Closed content.</p></details>')->toArray();
$closedDetailsBlock = $closedDetailsResult['blocks'][0] ?? array();
$closedDetailsMarkup = (string) ($closedDetailsResult['serialized_blocks'] ?? '');
$assert('core/details' === ($closedDetailsBlock['blockName'] ?? null), 'closed native details converts to core/details');
$assert(false === ($closedDetailsBlock['attrs']['showContent'] ?? false), 'closed native details keeps the core/details default closed state');
$assert(str_contains($closedDetailsMarkup, '<details class="wp-block-details"><summary>Closed summary</summary>'), 'closed native details serializes without the frontend open attribute');
$assert(strpos($closedDetailsMarkup, '<summary>Closed summary</summary>') < strpos($closedDetailsMarkup, '<p>Closed content.</p>'), 'closed native details preserves summary before content through final serialization');
$assert('pass' === ($closedDetailsResult['source_reports']['wp_block_validity']['status'] ?? ''), 'closed native details serialization remains Gutenberg-valid');

// Native captured disclosures without explicit dialog trigger linkage retain their
// browser-native summary behavior through core/details.
$capturedDisclosureResult = ( new HtmlTransformer() )->transform('<div class="rich-text"><p>Copyright text</p><details class="data-blocks-engine-capture-disclosure"><summary>&nbsp;</summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav><a href="/about">About</a><a href="/contact">Contact</a></nav></div></details></div>')->toArray();
$capturedDisclosureRoot = $capturedDisclosureResult['blocks'][0] ?? array();
$capturedDisclosureChildren = $capturedDisclosureRoot['innerBlocks'] ?? array();
$capturedDisclosureDialog = $capturedDisclosureChildren[1] ?? array();
$capturedDisclosureMarkup = (string) ($capturedDisclosureResult['serialized_blocks'] ?? '');
$assert('core/group' === ($capturedDisclosureRoot['blockName'] ?? null) && 'core/paragraph' === (($capturedDisclosureChildren[0] ?? array())['blockName'] ?? null) && 'Copyright text' === (($capturedDisclosureChildren[0]['attrs']['content'] ?? null)), 'mixed rich text keeps ordinary sibling prose editable when an empty-summary disclosure is present');
$assert('core/details' === ($capturedDisclosureDialog['blockName'] ?? null) && 'core/navigation' === (($capturedDisclosureDialog['innerBlocks'][0]['innerBlocks'][0] ?? array())['blockName'] ?? null), 'bounded empty-summary dialog disclosures retain a native details trigger with navigation children');
$assert(str_contains($capturedDisclosureMarkup, '<!-- wp:details') && ! str_contains($capturedDisclosureMarkup, '/collection') && str_contains($capturedDisclosureMarkup, '<summary>'), 'empty-summary dialog disclosures preserve their source disclosure instead of lowering to a triggerless dialog');

$capturedMenuDisclosure = ( new HtmlTransformer() )->transform('<details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"><path d="M0 0h1v1"></path></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog" aria-label="Site"><nav aria-label="Site"><a href="/">Home</a><a href="/contact">Contact</a></nav></div></details>')->toArray();
$capturedMenuDisclosureMarkup = (string) ($capturedMenuDisclosure['serialized_blocks'] ?? '');
$capturedMenuDisclosureBlock = $capturedMenuDisclosure['blocks'][0] ?? array();
$assert('core/details' === ($capturedMenuDisclosureBlock['blockName'] ?? null) && 'core/navigation' === (($capturedMenuDisclosureBlock['innerBlocks'][0]['innerBlocks'][0] ?? array())['blockName'] ?? null), 'icon-only menu disclosures preserve their native trigger and navigation content');
$assert(str_contains($capturedMenuDisclosureMarkup, '<summary><svg aria-hidden="true">') && str_contains($capturedMenuDisclosureMarkup, '>Menu</span></summary>') && str_contains($capturedMenuDisclosureMarkup, '<!-- wp:navigation'), 'icon-only menu disclosures retain an operable summary with editable navigation content');

$capturedMobileMenuDisclosure = ( new ArtifactCompiler() )->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav class="mobile-nav"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></div></details></header>',
        ),
    )
)->toArray();
$capturedMobileMenuDisclosureMarkup = (string) ($capturedMobileMenuDisclosure['serialized_blocks'] ?? '');
$assert(str_contains($capturedMobileMenuDisclosureMarkup, '"overlayMenu":"never"') && ! str_contains($capturedMobileMenuDisclosureMarkup, 'blocks-engine-native-responsive-navigation'), 'navigation inside a captured native disclosure does not create a nested mobile overlay', $capturedMobileMenuDisclosureMarkup);

$structuralDisclosureReveal = ( new HtmlTransformer() )->transform(
    '<style>details.data-blocks-engine-capture-disclosure[open]>.data-blocks-engine-capture-dialog>:first-child{display:block!important;visibility:visible!important}</style>'
    . '<details class="data-blocks-engine-capture-disclosure"><summary>Menu</summary><div class="data-blocks-engine-capture-dialog"><button>Close</button><nav><a href="/">Home</a></nav></div></details>'
)->toArray();
$structuralDisclosureRevealCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $structuralDisclosureReveal['assets'] ?? array()));
$assert(str_contains($structuralDisclosureRevealCss, 'details.data-blocks-engine-capture-disclosure[open]>.data-blocks-engine-capture-dialog>:first-child{display:block!important;visibility:visible!important}'), 'universal structural child selectors preserve their relationship instead of binding to the captured child identity', $structuralDisclosureRevealCss);

// Separate desktop and mobile source surfaces are not an overlay pair when the
// mobile menu keeps its own native details interaction. In particular, the
// desktop menu must retain its authored display at desktop widths instead of
// receiving the global native-responsive display:flex bridge.
$separateResponsiveMenuArtifact = ( new ArtifactCompiler() )->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><style>'
                . '.data-blocks-engine-capture-mobile-document{display:none!important}'
                . '@media(max-width:768px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}'
                . '@media(min-width:769px){.desktop-navbar{display:block}}'
                . '</style></head><body><div class="data-blocks-engine-capture-desktop-document"><header><nav class="desktop-navbar"><ul><li><a href="/">Home</a></li><li><a href="/contact">Contact</a></li></ul></nav></header></div>'
                . '<div class="data-blocks-engine-capture-mobile-document"><header><details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav class="mobile-navbar"><ul><li><a href="/">Home</a></li><li><a href="/contact">Contact</a></li></ul></nav></div></details></header></div></body></html>',
        ),
    )
)->toArray();
$separateResponsiveMenuMarkup = (string) ($separateResponsiveMenuArtifact['serialized_blocks'] ?? '');
$separateResponsiveMenuCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $separateResponsiveMenuArtifact['assets'] ?? array()));
$assert(! str_contains($separateResponsiveMenuMarkup, 'blocks-engine-native-responsive-navigation') && 2 === substr_count($separateResponsiveMenuMarkup, '"overlayMenu":"never"'), 'a separately preserved disclosure menu does not promote its desktop companion to native responsive navigation', $separateResponsiveMenuMarkup);
$assert(str_contains($separateResponsiveMenuMarkup, '<!-- wp:details') && str_contains($separateResponsiveMenuMarkup, '<summary><svg aria-hidden="true">'), 'the mobile source summary remains the emitted interactive menu control', $separateResponsiveMenuMarkup);
$assert(str_contains($separateResponsiveMenuCss, '@media(max-width:768px)') && str_contains($separateResponsiveMenuCss, '@media(min-width:769px)') && ! str_contains($separateResponsiveMenuCss, 'blocks-engine-native-responsive-navigation{display:flex!important}'), 'the emitted artifact retains authored mobile and desktop menu visibility without a native host override', $separateResponsiveMenuCss);

$linkedCapturedDisclosure = ( new HtmlTransformer() )->transform('<details><summary>&nbsp;</summary><div role="dialog" data-blocks-engine-triggers="menu-trigger"><nav><a href="/about">About</a></nav></div></details>')->toArray();
$linkedCapturedDisclosureBlock = $linkedCapturedDisclosure['blocks'][0] ?? array();
$assert('core/group' === ($linkedCapturedDisclosureBlock['blockName'] ?? '') && 'menu-trigger' === ($linkedCapturedDisclosureBlock['attrs']['metadata']['blocksEngineDialog']['attributes']['data-blocks-engine-triggers'] ?? null), 'explicitly linked captured disclosures lower to the typed dialog block');

$unsafeCapturedDisclosureResult = ( new HtmlTransformer() )->transform('<div class="rich-text"><p>Copyright text</p><details><summary>&nbsp;</summary><div role="dialog"><script>window.open()</script><nav><a href="/about">About</a></nav></div></details></div>')->toArray();
$unsafeCapturedDisclosureMarkup = (string) ($unsafeCapturedDisclosureResult['serialized_blocks'] ?? '');
$assert(! str_contains($unsafeCapturedDisclosureMarkup, '/captured-dialog') && str_contains($unsafeCapturedDisclosureMarkup, 'Copyright text'), 'runtime-heavy empty-summary dialogs fail closed without swallowing adjacent editable prose');

// A single disclosure widget (toggle control + collapsible region) carries no
// faq/accordion class, only the structural WAI-ARIA disclosure shape, and is
// converted to a native zero-JS core/details block instead of leaking a dead
// toggle button and an always-visible panel.
$disclosureResult = ( new HtmlTransformer() )->transform('<div><button aria-expanded="false" aria-controls="answer-1">What is your refund policy?</button><div id="answer-1" hidden><p>Full refund within 30 days.</p></div></div>')->toArray();
$disclosureBlock = $disclosureResult['blocks'][0] ?? array();
$assert('core/details' === ($disclosureBlock['blockName'] ?? null), 'a single aria disclosure widget converts to core/details');
$assert('What is your refund policy?' === ($disclosureBlock['attrs']['summary'] ?? null), 'disclosure toggle text maps to the details summary');
$assert('Full refund within 30 days.' === ($disclosureBlock['innerBlocks'][0]['attrs']['content'] ?? null), 'disclosure panel content is preserved inside core/details');
$assert(str_contains((string) ($disclosureResult['serialized_blocks'] ?? ''), '<!-- wp:details'), 'disclosure conversion serializes a native details block comment');

$decorativeDisclosureResult = ( new HtmlTransformer() )->transform('<div><button aria-expanded="false" aria-controls="answer-2"><svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is your refund policy?</button><div id="answer-2"><p>Full refund within 30 days.</p></div></div>')->toArray();
// aria-hidden excludes decoration from the accessible name, not the visible
// presentation. Keep that artwork and its ARIA semantics in the saved summary.
$decorativeDisclosureSummary = (string) ($decorativeDisclosureResult['blocks'][0]['attrs']['summary'] ?? '');
$assert('<svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is your refund policy?' === $decorativeDisclosureSummary, 'disclosure summaries preserve visible decoration with its aria-hidden semantics', $decorativeDisclosureSummary);
$decorativeDisclosureDocument = new DOMDocument();
$decorativeDisclosureDocument->loadHTML('<!doctype html><html><body><details><summary>' . $decorativeDisclosureSummary . '</summary></details></body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
$decorativeDisclosureXPath = new DOMXPath($decorativeDisclosureDocument);
foreach ( $decorativeDisclosureXPath->query('//summary//*[@aria-hidden="true"]') as $hiddenDecoration ) {
    $hiddenDecoration->parentNode->removeChild($hiddenDecoration);
}
$assert('What is your refund policy?' === trim($decorativeDisclosureDocument->getElementsByTagName('summary')->item(0)->textContent), 'disclosure accessible label text excludes aria-hidden decoration');

// A heading-wrapped toggle (button nested inside the header) is recognized by
// the same structural signal.
$headingDisclosureResult = ( new HtmlTransformer() )->transform('<div class="item"><h3><button aria-expanded="false" aria-controls="panel-1">Shipping times?</button></h3><div id="panel-1" role="region"><p>Ships in 2 days.</p></div></div>')->toArray();
$assert('core/details' === (($headingDisclosureResult['blocks'][0] ?? array())['blockName'] ?? null), 'a heading-wrapped disclosure toggle converts to core/details');
$assert('Shipping times?' === (($headingDisclosureResult['blocks'][0] ?? array())['attrs']['summary'] ?? null), 'heading-wrapped disclosure toggle text maps to the details summary');

// A nested navigation toggle cannot consume its page-container ancestor as a
// disclosure header and discard the sibling page content.
$pageShellDisclosureResult = ( new HtmlTransformer() )->transform('<div id="master-page"><div id="site-pages"><header><button aria-expanded="false">Open site navigation</button></header><main><h1>Portfolio heading</h1><p>Substantive page content.</p><img src="portrait.jpg" alt="Portrait"></main></div><div class="navigation-overlay"><nav><a href="/about">About</a></nav></div></div>')->toArray();
$pageShellDisclosureMarkup = (string) ($pageShellDisclosureResult['serialized_blocks'] ?? '');
$assert(! str_contains($pageShellDisclosureMarkup, '<!-- wp:details'), 'a page shell with a nested navigation toggle is not converted to core/details');
$assert(str_contains($pageShellDisclosureMarkup, 'Portfolio heading'), 'a false disclosure preserves the substantive page heading');
$assert(str_contains($pageShellDisclosureMarkup, 'Substantive page content.'), 'a false disclosure preserves the substantive page paragraph');
$assert(str_contains($pageShellDisclosureMarkup, '<!-- wp:image'), 'a false disclosure preserves the substantive page image');

// Negative guard: a plain heading followed by text is NOT a disclosure (no
// toggle control, aria-expanded, or aria-controls) and must stay as a heading +
// paragraph rather than being forced into core/details.
$plainResult = ( new HtmlTransformer() )->transform('<div><h3>About us</h3><p>We are a company.</p></div>')->toArray();
$plainBlock = $plainResult['blocks'][0] ?? array();
$assert('core/details' !== ($plainBlock['blockName'] ?? null), 'a plain heading followed by text is not converted to core/details');
$plainInner = $plainBlock['innerBlocks'] ?? array();
$assert('core/heading' === ($plainInner[0]['blockName'] ?? null), 'plain heading remains a core/heading');
$assert('core/paragraph' === ($plainInner[1]['blockName'] ?? null), 'plain body text remains a core/paragraph');

fwrite(STDOUT, "disclosures contract passed.\n");
