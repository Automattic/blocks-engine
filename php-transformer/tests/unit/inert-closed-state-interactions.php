<?php
declare(strict_types=1);

/**
 * Closed interactive widgets must not import as dead hidden controls.
 *
 * Wix FAQ accordions and hover dropdowns hide their panels with closed-state
 * CSS (`height:0;overflow:hidden`, `visibility:hidden`) and reveal them from
 * script. Import strips that script. Leaving the closed CSS in place freezes
 * answers and submenu links as unreachable.
 *
 * Native operability wins when the structure can be represented
 * (`core/accordion`, `core/details`, `core/navigation-submenu`). Otherwise the
 * closed state is materialized visible/static rather than retained as inert
 * markup.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$passes = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$cssContent = static function (array $result, ?string $placement = null, ?string $target = null): string {
    $chunks = array();
    foreach ( is_array($result['assets'] ?? null) ? $result['assets'] : array() as $asset ) {
        if ( 'css' !== ($asset['kind'] ?? '') ) {
            continue;
        }
        if ( null !== $placement && $placement !== ($asset['stylesheet_placement'] ?? '') ) {
            continue;
        }
        if ( null !== $target && $target !== ($asset['stylesheet_target'] ?? 'both') ) {
            continue;
        }
        $chunks[] = (string) ($asset['content'] ?? '');
    }

    return implode("\n", $chunks);
};

// #3808: generated repairs must not restate a core-only authored selector.
$neutral = '<!doctype html><html><head><style>.wp-block-x{opacity:0;visibility:hidden}</style></head>'
    . '<body><div><p>Hi</p><div class="wp-block-x"><p>Hidden</p></div></div></body></html>';
$coreClosed = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(array('path' => 'index.html', 'content' => $neutral)),
))->toArray();
$coreRepairCss = $cssContent($coreClosed, 'after-author', 'both');
$assert('success' === $coreClosed['status'], 'a core-shaped closed-state selector compiles successfully');
$assert(
    1 === preg_match('/:root \.(blocks-engine-semantic-[a-f0-9]+-\d+)\{opacity:1!important[^}]*\}/', $coreRepairCss, $repairMatch),
    'the frontend closed-state repair targets an importer semantic marker',
    $coreRepairCss
);
$assert(
    isset($repairMatch[1]) && str_contains($coreClosed['serialized_blocks'], $repairMatch[1]),
    'the repaired element carries the importer marker used by its repair'
);

// #5198: a time readout is player chrome, not a hidden content panel.
$mediaControls = <<<'HTML'
<style>.ctl{opacity:0}.ctl.on{opacity:1}</style>
<div style="position:relative;overflow:hidden;height:400px">
  <video muted src="v.mp4"></video>
  <div role="group" aria-label="Video controls" style="position:absolute;top:24px">
    <div style="transform:translateY(82px)">
      <div class="ctl">
        <input type="range" aria-label="Seek bar" value="0" max="4.44">
        <p>0.0s</p>
        <button aria-label="Play"></button>
      </div>
    </div>
  </div>
</div>
HTML;
$mediaControlsResult = ( new HtmlTransformer() )->transform($mediaControls)->toArray();
$mediaControlsAfterAuthor = $cssContent($mediaControlsResult, 'after-author', 'both');
$assert(
    ! str_contains($mediaControlsAfterAuthor, 'opacity:1!important'),
    'hover-only media controls keep their idle opacity instead of revealing the time readout',
    $mediaControlsAfterAuthor
);

$nestedMediaControls = <<<'HTML'
<div class="onhyOQ">
  <div class="twbtjQ">
    <video muted></video>
    <div class="QhExXw">
      <div class="Lqh_3w" role="group" aria-label="Video controls">
        <div role="none"><div class="Qy939g"><div class="OLvpgw" style="transform:translateY(82px)"><div class="KTdHOA ctl">
          <input type="range" aria-label="Seek bar" value="0" max="4.44">
          <p>0.0s</p>
          <button aria-label="Toggle mute"></button><button aria-label="Play"></button><button aria-label="Pause"></button>
        </div></div></div></div>
      </div>
    </div>
  </div>
</div>
<style>.ctl{opacity:0}</style>
HTML;
foreach ( array(
    'nested Canva video controls' => $nestedMediaControls,
    'nested audio controls' => str_replace(array( '<video muted></video>', 'Video controls' ), array( '<audio></audio>', 'Audio controls' ), $nestedMediaControls),
    'media at the third ancestor' => str_replace(
        array( '<div class="QhExXw">', "      </div>\n    </div>" ),
        array( '<div class="QhExXw"><div>', "      </div></div>\n    </div>" ),
        $nestedMediaControls
    ),
) as $case => $playerChrome ) {
    $playerResult = ( new HtmlTransformer() )->transform($playerChrome)->toArray();
    $playerCss = $cssContent($playerResult, 'after-author', 'both');
    $assert(
        ! str_contains($playerCss, 'opacity:1!important'),
        $case . ' keep their idle opacity instead of revealing .ctl',
        $playerCss
    );
}

$audioControlsResult = ( new HtmlTransformer() )->transform(str_replace(
    array( '<video muted src="v.mp4"></video>', 'Video controls' ),
    array( '<audio src="a.mp3"></audio>', 'Audio controls' ),
    $mediaControls
))->toArray();
$assert(
    ! str_contains($cssContent($audioControlsResult, 'after-author', 'both'), 'opacity:1!important'),
    'audio player chrome also keeps its idle closed state'
);

foreach ( array(
    'without a media element' => str_replace('<video muted src="v.mp4"></video>', '', $mediaControls),
    'with media only in body' => '<html><body><video></video>' . str_replace('<video muted src="v.mp4"></video>', '', $mediaControls) . '</body></html>',
    'with media only in html' => '<html><video></video><body>' . str_replace('<video muted src="v.mp4"></video>', '', $mediaControls) . '</body></html>',
    'with media beyond three ancestors' => str_replace('<video muted src="v.mp4"></video>', '', '<div><video></video><div><div>' . $mediaControls . '</div></div></div>'),
    'without a controls group' => str_replace('role="group" aria-label="Video controls"', 'role="region" aria-label="Settings"', $mediaControls),
    'without a seek range' => str_replace('type="range"', 'type="text"', $mediaControls),
    'without a media button' => str_replace('aria-label="Play"', 'aria-label="Submit"', $mediaControls),
) as $case => $contentPanel ) {
    $contentPanelResult = ( new HtmlTransformer() )->transform($contentPanel)->toArray();
    $assert(
        str_contains($cssContent($contentPanelResult, 'after-author', 'both'), '.ctl{opacity:1!important'),
        'content ' . $case . ' still receives the closed-state reveal'
    );
}

$faq = <<<'HTML'
<div data-hook="widget-accordion-wrapper">
  <div role="region">
    <div>
      <div>
        <button aria-controls="a1" aria-expanded="false"><h4>What is a chiropractor?</h4></button>
      </div>
      <div style="height:0;overflow:hidden" class="rah-static rah-static--height-zero">
        <div style="opacity:0;display:none">
          <div id="a1" role="region" aria-hidden="true"><p>A chiropractor adjusts the spine.</p></div>
        </div>
      </div>
    </div>
    <div>
      <div>
        <button aria-controls="a2" aria-expanded="true"><h4>How long will I need care?</h4></button>
      </div>
      <div style="height:auto">
        <div id="a2" role="region" aria-hidden="false"><p>Care length varies by person.</p></div>
      </div>
    </div>
  </div>
</div>
HTML;

$faqResult = ( new HtmlTransformer() )->transform($faq)->toArray();
$faqMarkup = (string) ($faqResult['serialized_blocks'] ?? '');
$faqCss = $cssContent($faqResult);

$assert(
    str_contains($faqMarkup, '<!-- wp:accordion') || str_contains($faqMarkup, '<!-- wp:details'),
    'a structural disclosure list becomes native accordion or details rather than dead buttons',
    $faqMarkup
);
$assert(
    ! str_contains($faqMarkup, '<!-- wp:button'),
    'disclosure toggles are not left as inert core/button controls',
    $faqMarkup
);
$assert(
    ! str_contains($faqMarkup, 'aria-expanded="false"'),
    'imported FAQ markup does not keep source-closed aria-expanded controls',
    $faqMarkup
);
$assert(
    str_contains($faqMarkup, 'A chiropractor adjusts the spine.')
        && str_contains($faqMarkup, 'Care length varies by person.'),
    'closed and open disclosure panels both keep their answers',
    $faqMarkup
);
$assert(
    ! str_contains($faqCss, 'height:0') && ! str_contains($faqMarkup, 'height:0'),
    'collapsed height:0 closed state is not frozen into geometry',
    $faqCss
);

$nav = <<<'HTML'
<style>
.dropdown { visibility: hidden; display: none; }
.item:hover .dropdown { visibility: visible; display: block; }
</style>
<nav>
  <ul>
    <li><a href="/">Home</a></li>
    <li>
      <div class="_itemWrapper">
        <div class="item _labelContainer">
          <a href="/conditions">Conditions</a>
          <button aria-expanded="false" aria-label="More Conditions pages"></button>
        </div>
        <div class="dropdown _horizontalDropdown">
          <div role="group" aria-label="Conditions">
            <div class="submenu">
              <ul>
                <li><a class="dropdown-item" href="/back-pain-relief">Back Pain Relief</a></li>
                <li><a class="dropdown-item" href="/sciatica">Sciatica</a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>
    </li>
  </ul>
</nav>
HTML;

$navResult = ( new HtmlTransformer() )->transform($nav)->toArray();
$navMarkup = (string) ($navResult['serialized_blocks'] ?? '');
$navAfterAuthor = $cssContent($navResult, 'after-author', 'both');

$assert(
    str_contains($navMarkup, '<!-- wp:navigation '),
    'a landmark with nested dropdown items promotes to core/navigation',
    $navMarkup
);
$assert(
    str_contains($navMarkup, '<!-- wp:navigation-submenu')
        && str_contains($navMarkup, '"url":"/back-pain-relief"')
        && str_contains($navMarkup, 'Back Pain Relief')
        && str_contains($navMarkup, '"url":"/sciatica"'),
    'a nested closed dropdown becomes a native submenu with reachable child links',
    $navMarkup
);
$assert(
    str_contains($navAfterAuthor, 'visibility:visible') || ! str_contains($navMarkup, 'class="dropdown'),
    'closed dropdown CSS does not remain the only way to reach submenu links',
    $navMarkup . "\n" . $navAfterAuthor
);

$existingPanelState = htmlspecialchars(json_encode(array(
    'resting' => array('style' => null, 'class' => 'closed-panel data-blocks-engine-capture-dropdown', 'hidden' => false),
    'opened' => array('style' => 'display:block;visibility:visible!important', 'class' => 'closed-panel is-open data-blocks-engine-capture-dropdown', 'hidden' => false),
), JSON_THROW_ON_ERROR), ENT_QUOTES);
$capturedOpenNav = <<<HTML
<style>
.closed-panel { display: none; }
.menu:hover .closed-panel { display: block; }
</style>
<nav class="menu"><ul><li><a href="/services">Services</a>
  <nav id="captured-panel" class="closed-panel is-open data-blocks-engine-capture-dropdown" aria-labelledby="services-toggle" style="display:block;visibility:visible!important" data-blocks-engine-capture-existing-panel="{$existingPanelState}" hidden="" data-blocks-engine-capture-dialog-panel="captured-panel">
    <ul><li><a href="/consulting">Consulting</a></li></ul>
  </nav>
</li></ul></nav>
HTML;
$capturedOpenNavResult = ( new HtmlTransformer() )->transform($capturedOpenNav)->toArray();
$capturedOpenNavMarkup = (string) ($capturedOpenNavResult['serialized_blocks'] ?? '');
$capturedOpenNavAfterAuthor = $cssContent($capturedOpenNavResult, 'after-author', 'both');
$assert(
    str_contains($capturedOpenNavMarkup, '<!-- wp:navigation-submenu')
        && str_contains($capturedOpenNavMarkup, 'Consulting')
        && ! str_contains($capturedOpenNavMarkup, 'is-open')
        && ! str_contains($capturedOpenNavMarkup, 'data-blocks-engine-capture-existing-panel')
        && ! str_contains($capturedOpenNavAfterAuthor, '#captured-panel{display:revert!important}'),
    'native navigation owns the closed resting state and does not retain the captured open class',
    $capturedOpenNavMarkup . "\n" . $capturedOpenNavAfterAuthor
);

$hiddenAnswer = <<<'HTML'
<style>
.answer { display: none !important; visibility: hidden; height: 0; overflow: hidden; }
</style>
<p class="answer">This answer must remain readable after import.</p>
HTML;

$hiddenAnswerResult = ( new HtmlTransformer() )->transform($hiddenAnswer)->toArray();
$hiddenAnswerMarkup = (string) ($hiddenAnswerResult['serialized_blocks'] ?? '');
$hiddenAnswerAfterAuthor = $cssContent($hiddenAnswerResult, 'after-author', 'both');
$assert(
    str_contains($hiddenAnswerMarkup, 'This answer must remain readable after import.'),
    'closed-state stylesheet content is preserved in the document',
    $hiddenAnswerMarkup
);
$assert(
    ! str_contains($hiddenAnswerAfterAuthor, '.answer{display:revert!important}')
        && ! str_contains($hiddenAnswerAfterAuthor, '.answer{visibility:visible!important}')
        && ! str_contains($hiddenAnswerAfterAuthor, '.answer{height:auto!important}'),
    'permanently hidden authored content receives no visibility repair without source reveal evidence',
    $hiddenAnswerAfterAuthor
);

$permanentHidden = ( new HtmlTransformer() )->transform('<p style="display:none">Screen-reader-only source copy.</p><p style="visibility:hidden">Authored hidden copy.</p><p style="height:0;overflow:hidden">Collapsed authored copy.</p>')->toArray();
$permanentHiddenMarkup = (string) ($permanentHidden['serialized_blocks'] ?? '');
$permanentHiddenCss = $cssContent($permanentHidden);
$permanentHiddenAfterAuthor = $cssContent($permanentHidden, 'after-author', 'both');
$assert(
    str_contains($permanentHiddenCss, 'display:none')
        && str_contains($permanentHiddenCss, 'visibility:hidden')
        && str_contains($permanentHiddenCss, 'height:0px !important')
        && str_contains($permanentHiddenCss, 'overflow:hidden')
        && '' === $permanentHiddenAfterAuthor,
    'permanent inline display, visibility, and zero-geometry hidden states stay authored without repair CSS',
    $permanentHiddenMarkup . "\n" . $permanentHiddenCss . "\n" . $permanentHiddenAfterAuthor
);

$authoredState = ( new HtmlTransformer() )->transform('<style>[data-panel-state="closed"]{display:none;visibility:hidden;height:0;overflow:hidden}</style><p data-panel-state="closed">A deliberately closed authored state.</p>')->toArray();
$authoredStateAfterAuthor = $cssContent($authoredState, 'after-author', 'both');
$assert(
    ! str_contains($authoredStateAfterAuthor, 'display:revert!important')
        && ! str_contains($authoredStateAfterAuthor, 'visibility:visible!important')
        && ! str_contains($authoredStateAfterAuthor, 'height:auto!important'),
    'a source-authored state selector receives no repair without a matching reveal mechanism',
    $authoredStateAfterAuthor
);

$cssRevealPanel = ( new HtmlTransformer() )->transform('<style>.frozen-panel{display:none;visibility:hidden;height:0;overflow:hidden}.frozen-trigger:hover + .frozen-panel{display:block;visibility:visible;height:auto;overflow:visible}</style><div class="frozen-trigger">Reveal</div><div id="css-panel" class="frozen-panel"><p>A CSS-revealable panel.</p></div>')->toArray();
$cssRevealPanelAfterAuthor = $cssContent($cssRevealPanel, 'after-author', 'both');
$assert(
    str_contains($cssRevealPanelAfterAuthor, '#css-panel{display:revert!important;height:auto!important;overflow:visible!important;visibility:visible!important}'),
    'a frozen panel with CSS-only reveal evidence receives static recovery repairs',
    $cssRevealPanelAfterAuthor
);

$ariaRevealPanel = ( new HtmlTransformer() )->transform('<style>.frozen-panel{display:none;visibility:hidden;height:0;overflow:hidden}</style><button aria-controls="aria-panel" aria-expanded="false">Reveal</button><div id="aria-panel" class="frozen-panel"><p>An ARIA-revealable panel.</p></div>')->toArray();
$ariaRevealPanelAfterAuthor = $cssContent($ariaRevealPanel, 'after-author', 'both');
$assert(
    str_contains($ariaRevealPanelAfterAuthor, '#aria-panel{display:revert!important;height:auto!important;overflow:visible!important;visibility:visible!important}'),
    'an exact ARIA-controlled target receives static recovery without CSS reveal rules',
    $ariaRevealPanelAfterAuthor
);

$ariaDescendantOnly = ( new HtmlTransformer() )->transform('<style>.hidden-ancestor{display:none;visibility:hidden;height:0;overflow:hidden}</style><button aria-controls="controlled-child" aria-expanded="false">Reveal child</button><div id="hidden-ancestor" class="hidden-ancestor"><p id="controlled-child">Controlled child.</p></div>')->toArray();
$ariaDescendantOnlyAfterAuthor = $cssContent($ariaDescendantOnly, 'after-author', 'both');
$assert(
    ! str_contains($ariaDescendantOnlyAfterAuthor, '#hidden-ancestor{display:revert!important}'),
    'an ARIA-controlled descendant does not authorize repair of a hidden ancestor',
    $ariaDescendantOnlyAfterAuthor
);

$nonProvingConditionals = ( new HtmlTransformer() )->transform('<style>.height-only{display:none}.height-trigger:hover + .height-only{height:auto}.collapsed-visibility{visibility:hidden}.visibility-trigger:hover + .collapsed-visibility{visibility:collapse}</style><div class="height-trigger">Hover</div><p id="height-only" class="height-only">Permanently display-hidden copy.</p><div class="visibility-trigger">Hover</div><p id="collapsed-visibility" class="collapsed-visibility">Permanently visibility-hidden copy.</p>')->toArray();
$nonProvingAfterAuthor = $cssContent($nonProvingConditionals, 'after-author', 'both');
$assert(
    ! str_contains($nonProvingAfterAuthor, '#height-only{display:revert!important}')
        && ! str_contains($nonProvingAfterAuthor, '#collapsed-visibility{visibility:visible!important}'),
    'height-only and visibility:collapse conditional rules do not prove hidden barriers revealable',
    $nonProvingAfterAuthor
);

$ariaHiddenOverflow = ( new HtmlTransformer() )->transform('<style>.aria-hidden-overflow{height:0;overflow:hidden}</style><p id="aria-hidden-overflow" class="aria-hidden-overflow" aria-hidden="true">Retained hidden overflow content.</p>')->toArray();
$ariaHiddenOverflowMarkup = (string) ($ariaHiddenOverflow['serialized_blocks'] ?? '');
$ariaHiddenOverflowCss = $cssContent($ariaHiddenOverflow);
$ariaHiddenOverflowAfterAuthor = $cssContent($ariaHiddenOverflow, 'after-author', 'both');
$assert(
    str_contains($ariaHiddenOverflowMarkup, 'Retained hidden overflow content.')
        && str_contains($ariaHiddenOverflowCss, 'height:0')
        && str_contains($ariaHiddenOverflowCss, 'overflow:hidden')
        && '' === $ariaHiddenOverflowAfterAuthor,
    'source aria-hidden collapsed overflow content remains retained and receives no repair',
    $ariaHiddenOverflowMarkup . "\n" . $ariaHiddenOverflowCss . "\n" . $ariaHiddenOverflowAfterAuthor
);

$alternateLayer = <<<'HTML'
<style>
.card { position: relative; }
.card-state { position: absolute; inset: 0; }
.card-alternate { display: none; visibility: hidden; opacity: 0; }
</style>
<div class="card">
  <div class="card-state card-default"><p>Default card</p></div>
  <div class="card-state card-alternate"><p>Alternate card</p></div>
</div>
HTML;

$alternateLayerResult = ( new HtmlTransformer() )->transform($alternateLayer)->toArray();
$alternateLayerAfterAuthor = $cssContent($alternateLayerResult, 'after-author', 'both');
$assert(
    ! str_contains($alternateLayerAfterAuthor, '.card-state.card-alternate{display:revert')
        && ! str_contains($alternateLayerAfterAuthor, '.card-state.card-alternate{visibility:visible')
        && ! str_contains($alternateLayerAfterAuthor, '.card-state.card-alternate{opacity:1'),
    'a hidden positioned layer remains inactive instead of becoming a page-covering static overlay',
    $alternateLayerAfterAuthor
);

$projectedLayerCss = '.card{position:relative}.layer{position:absolute;inset:0}'
    . '.back{opacity:0;transform:scale(.7)}.card:hover .back{opacity:1;transform:none}';
$projectedLayerHtml = '<div class="card"><div class="layer front"><p>Service heading</p></div>'
    . '<div class="layer back"><a href="/services">View service</a></div></div>';
$projectedLayerResult = ( new HtmlTransformer() )->transform($projectedLayerHtml, array(
    'skip_author_stylesheet_materialization' => true,
    'author_stylesheet_assets' => array(array('path' => 'assets/css/card.css', 'content' => $projectedLayerCss)),
))->toArray();
$assert(
    ! str_contains($cssContent($projectedLayerResult, 'after-author'), '.layer.back{opacity:1'),
    'a positioned layer stays inactive when its author CSS arrives as a projected asset'
);

$responsiveDocument = <<<'HTML'
<style>
.mobile-document { display: none !important; }
@media (max-width: 600px) {
  .desktop-document { display: none !important; }
  .mobile-document { display: contents !important; }
}
</style>
<div class="desktop-document"><p>Desktop document</p></div>
<div class="mobile-document"><p>Mobile document</p></div>
HTML;

$responsiveDocumentResult = ( new HtmlTransformer() )->transform($responsiveDocument)->toArray();
$responsiveDocumentAfterAuthor = $cssContent($responsiveDocumentResult, 'after-author', 'both');
$assert(
    ! str_contains($responsiveDocumentAfterAuthor, '.mobile-document{display:revert'),
    'a media-revealed responsive document does not receive a global closed-state display repair',
    $responsiveDocumentAfterAuthor
);

$inactiveDialog = <<<'HTML'
<style>
#menu-portal { visibility: hidden; opacity: 0; }
</style>
<div id="menu-portal" role="dialog" aria-modal="true" data-visible="false">
  <nav><a href="/about">About</a></nav>
</div>
HTML;

$inactiveDialogResult = ( new HtmlTransformer() )->transform($inactiveDialog)->toArray();
$inactiveDialogAfterAuthor = $cssContent($inactiveDialogResult, 'after-author', 'both');
$assert(
    ! str_contains($inactiveDialogAfterAuthor, '#menu-portal{opacity:1')
        && ! str_contains($inactiveDialogAfterAuthor, '#menu-portal{visibility:visible'),
    'an explicitly inactive runtime state does not receive a global visibility repair',
    $inactiveDialogAfterAuthor
);

$dialogShell = <<<'HTML'
<style>
.dialog-shell { opacity: 0; }
</style>
<div class="dialog-shell">
  <div role="dialog" aria-label="Site navigation">
    <nav><a href="/about">About</a></nav>
  </div>
</div>
HTML;

$dialogShellResult = ( new HtmlTransformer() )->transform($dialogShell)->toArray();
$dialogShellAfterAuthor = $cssContent($dialogShellResult, 'after-author', 'both');
$assert(
    ! str_contains($dialogShellAfterAuthor, '.dialog-shell{opacity:1'),
    'a hidden shell around dialog content remains inactive instead of becoming a page-covering overlay',
    $dialogShellAfterAuthor
);

$products = <<<'HTML'
<div class="products">
  <div class="item"><h3>Product A</h3><p>Nice chair.</p></div>
  <div class="item"><h3>Product B</h3><p>Nice table.</p></div>
</div>
HTML;

$productsMarkup = (string) ( ( new HtmlTransformer() )->transform($products)->toArray()['serialized_blocks'] ?? '' );
$assert(
    ! str_contains($productsMarkup, '<!-- wp:accordion'),
    'ordinary item grids without disclosure controls are not converted to accordion',
    $productsMarkup
);

$nativeDetails = <<<'HTML'
<div class="questions">
  <details open><summary>How does this work?</summary><p>The first answer.</p></details>
  <details><summary>Can I inspect it?</summary><p>The second answer.</p></details>
</div>
HTML;

$nativeDetailsMarkup = (string) ( ( new HtmlTransformer() )->transform($nativeDetails)->toArray()['serialized_blocks'] ?? '' );
$assert(
    2 === substr_count($nativeDetailsMarkup, '<!-- wp:details')
        && ! str_contains($nativeDetailsMarkup, '<!-- wp:accordion'),
    'an ordinary group of native details keeps independently styleable details markup',
    $nativeDetailsMarkup
);

$emptyCollapsed = <<<'HTML'
<div>
  <div>
    <button aria-controls="empty-a" aria-expanded="false"><h4>Is treatment safe?</h4></button>
    <div style="height:0;overflow:hidden">
      <div id="empty-a" role="region" aria-hidden="true"><div></div></div>
    </div>
  </div>
  <div>
    <button aria-controls="empty-b" aria-expanded="false"><h4>Does treatment hurt?</h4></button>
    <div style="height:0;overflow:hidden">
      <div id="empty-b" role="region" aria-hidden="true"><div></div></div>
    </div>
  </div>
</div>
HTML;

$emptyResult = ( new HtmlTransformer() )->transform($emptyCollapsed)->toArray();
$emptyMarkup = (string) ($emptyResult['serialized_blocks'] ?? '');
$assert(
    ! str_contains($emptyMarkup, '<!-- wp:button'),
    'empty closed disclosures do not keep dead toggle buttons',
    $emptyMarkup
);
$assert(
    str_contains($emptyMarkup, 'Is treatment safe?') && str_contains($emptyMarkup, 'Does treatment hurt?'),
    'empty closed disclosures still expose their questions',
    $emptyMarkup
);

$boundaryMarker = <<<'HTML'
<style>.boundary-label { display: none; }</style>
<div id="scroll-top" role="region" tabindex="-1" aria-label="top of page">
  <span class="boundary-label">top of page</span>
</div>
HTML;

$boundaryMarkerResult = ( new HtmlTransformer() )->transform($boundaryMarker)->toArray();
$boundaryMarkerAfterAuthor = $cssContent($boundaryMarkerResult, 'after-author', 'both');
$assert(
    ! str_contains($boundaryMarkerAfterAuthor, '.boundary-label{display:revert!important}'),
    'a hidden accessibility boundary label stays out of layout',
    $boundaryMarkerAfterAuthor
);

$hiddenNavigationSupport = <<<'HTML'
<wix-dropdown-menu>
  <nav><ul><li><a href="/">Home</a></li></ul><div id="menu-hiddenA11ySubMenuIndication" style="display:none">Use tab to navigate through the menu items.</div></nav>
</wix-dropdown-menu>
HTML;

$hiddenNavigationSupportResult = ( new HtmlTransformer() )->transform($hiddenNavigationSupport)->toArray();
$hiddenNavigationSupportMarkup = (string) ($hiddenNavigationSupportResult['serialized_blocks'] ?? '');
$hiddenNavigationSupportBeforeAuthor = $cssContent($hiddenNavigationSupportResult, 'before-author', 'both');
$hiddenNavigationSupportAfterAuthor = $cssContent($hiddenNavigationSupportResult, 'after-author', 'both');
$assert(
    str_contains($hiddenNavigationSupportMarkup, 'Use tab to navigate through the menu items.')
        && str_contains($hiddenNavigationSupportMarkup, 'blocks-engine-hidden-richtext-marker')
        && str_contains($hiddenNavigationSupportBeforeAuthor, ':where(.blocks-engine-hidden-richtext-marker){display:none!important}')
        && ! str_contains($hiddenNavigationSupportAfterAuthor, 'display:revert!important'),
    'an explicitly hidden navigation accessibility support group retains its hidden state',
    $hiddenNavigationSupportMarkup . "\n" . $hiddenNavigationSupportBeforeAuthor . "\n" . $hiddenNavigationSupportAfterAuthor
);

$focusRevealedSkip = <<<'HTML'
<style>
.skip-links { opacity: 0; }
.skip-links:focus-within { opacity: 1; pointer-events: auto; }
</style>
<div class="skip-links"><a href="#main">Skip to main content</a><a href="#navigation">Skip to navigation</a></div>
<main id="main">Main content</main>
<nav id="navigation">Navigation</nav>
HTML;

$focusRevealedSkipResult = ( new HtmlTransformer() )->transform($focusRevealedSkip)->toArray();
$focusRevealedSkipMarkup = (string) ($focusRevealedSkipResult['serialized_blocks'] ?? '');
$focusRevealedSkipAfterAuthor = $cssContent($focusRevealedSkipResult, 'after-author', 'both');
$assert(
    str_contains($focusRevealedSkipMarkup, '"url":"#main"')
        && str_contains($focusRevealedSkipMarkup, '"url":"#navigation"')
        && ! str_contains($focusRevealedSkipAfterAuthor, '.skip-links{opacity:1!important}'),
    'focus-revealed skip controls retain their authored hidden rest state and keyboard destinations',
    $focusRevealedSkipMarkup . "\n" . $focusRevealedSkipAfterAuthor
);

// #9290: hovering opens the header submenu only. A footer list reusing its
// class outside that menu stays closed at the source, and at the import.
$submenu = '<ul class="sub"><li><a href="/legal.html">Legal</a></li><li><a href="/medical.html">Medical</a></li></ul>';
$sharedSubmenuStyle = '<style>.sub{display:none}.menu .has:hover>.sub{display:block}</style>';
$sharedSubmenuBody = '<header><nav aria-label="Primary"><ul class="menu"><li><a href="/index.html">Home</a></li><li class="has"><a href="/services.html">Services</a>' . $submenu . '</li></ul></nav></header>'
    . '<main><p>Body</p></main>'
    . '<footer><ul class="items"><li><a href="/index.html">Home</a></li><li class="has"><a href="/services.html">Services</a>' . $submenu . '</li></ul></footer>';
$sharedSubmenuCss = $cssContent(( new HtmlTransformer() )->transform($sharedSubmenuStyle . $sharedSubmenuBody)->toArray(), 'after-author', 'both');
$assert(
    ! str_contains($sharedSubmenuCss, ':root .sub{display:revert!important}'),
    'a repair for an openable submenu leaves a list sharing its class closed',
    $sharedSubmenuCss
);
$assert(
    1 === preg_match('/:root \.blocks-engine-semantic-[a-f0-9]+-\d+\{display:revert!important\}/', $sharedSubmenuCss),
    'the openable submenu keeps its own repair',
    $sharedSubmenuCss
);

// A header compiled once for several pages cannot see their footers, yet its
// styles join each of them.
$sharedShellPages = array();
foreach ( array( 'index', 'services', 'contact' ) as $sharedShellPage ) {
    $sharedShellPages[$sharedShellPage . '.html'] = '<!doctype html><html><head><title>' . $sharedShellPage . '</title>' . $sharedSubmenuStyle . '</head><body>'
        . str_replace('<p>Body</p>', '<h1>' . $sharedShellPage . '</h1><p>Body of ' . $sharedShellPage . '</p>', $sharedSubmenuBody) . '</body></html>';
}
$sharedShellPlan = json_encode(( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => $sharedShellPages ))->toArray()['source_reports']['wordpress_site_plan'] ?? array(), JSON_UNESCAPED_SLASHES);
$assert(
    str_contains((string) $sharedShellPlan, 'template_parts') && ! str_contains((string) $sharedShellPlan, ':root .sub{display:revert!important}'),
    'a shared header repair leaves the pages\' lists sharing its class closed'
);

if ( $failures > 0 ) {
    fwrite(STDERR, "inert closed-state interactions: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "inert closed-state interactions: {$passes} passed\n");
