<?php
declare(strict_types=1);

/**
 * #7851: a radio or checkbox the source hides behind its own label (a star
 * rating, a styled consent box) is invisible because of its paint, not its
 * box. The presentation graph reports the resolved paint-visibility facts of a
 * choice control's own element, next to the option-label typography and the
 * group row it already reports, so a provider can keep an editable choice field
 * that paints like the source instead of stacking native dots.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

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

$graph = static function (string $fields, string $css): array {
    $html = '<form action="https://example.com/review" method="post">' . $fields . '<label>Name <input type="text" name="name" required></label><button type="submit">Send</button></form>';
    return (new HtmlTransformer())->transform($html, array( 'static_css' => $css ))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
};
$stars = '';
for ( $i = 1; $i <= 5; ++$i ) {
    $stars .= '<label title="' . $i . '/5"><input type="radio" required name="rating" value="' . $i . '"><span>★</span></label>';
}
$starForm = '<fieldset class="rating-fieldset"><legend>Your rating</legend><div class="rating-input">' . $stars . '</div></fieldset>';
$starCss = '.rating-input{align-items:center;gap:6px;display:flex}.rating-input label{cursor:pointer;position:relative}.rating-input input{opacity:0;position:absolute}.rating-input label>span{color:#514d43;font-size:27px;line-height:1}';
$consent = '<label class="review-consent"><input type="checkbox" name="consent" required><span>I agree</span></label>';

// Each case: fields, CSS, control index, expected control paint facts (a
// subset of the control role's styles), properties that must stay absent.
$cases = array(
    'opacity-hidden star radio' => array( $starForm, $starCss, 0, array( 'opacity' => '0', 'position' => 'absolute' ), array() ),
    'every star option reports its hidden paint' => array( $starForm, $starCss, 4, array( 'opacity' => '0' ), array() ),
    'opacity-hidden consent checkbox' => array( $consent, '.review-consent input{opacity:0;position:absolute}', 0, array( 'opacity' => '0', 'position' => 'absolute' ), array() ),
    'clip-hidden checkbox' => array( $consent, '.review-consent input{position:absolute;clip:rect(0 0 0 0);clip-path:inset(50%)}', 0, array( 'clip' => 'rect(0 0 0 0)', 'clip_path' => 'inset(50%)' ), array() ),
    'visibility-hidden radio' => array( $starForm, '.rating-input input{visibility:hidden}', 0, array( 'visibility' => 'hidden' ), array() ),
    'a later rule wins the cascade' => array( $starForm, '.rating-input input{opacity:0}.rating-input input[name]{opacity:1}', 0, array( 'opacity' => '1' ), array() ),
    'a text control keeps its shared vocabulary' => array( $consent, '.review-consent ~ label input{opacity:0;visibility:hidden;width:10em}', 1, array( 'width' => '10em' ), array( 'opacity', 'visibility' ) ),
);
foreach ( $cases as $name => [ $fields, $css, $index, $expected, $absent ] ) {
    $presentation = $graph($fields, $css);
    $rows = array_column($presentation['controls'] ?? array(), null, 'index');
    $styles = $rows[$index]['control']['styles'] ?? array();
    $assert($expected === array_intersect_key($styles, $expected), $name . ': control paint', json_encode($styles));
    $assert(array() === array_intersect_key($styles, array_flip($absent)), $name . ': no paint facts outside choice controls', json_encode($styles));
    $properties = array_merge(...array_map(static fn (array $fact): array => $fact['properties'], $rows[$index]['control']['provenance'] ?? array( array( 'properties' => array() ) )));
    foreach ( array_keys($expected) as $key ) {
        $assert(in_array(str_replace('_', '-', $key), $properties, true), $name . ': ' . $key . ' carries provenance', json_encode($properties));
    }
    try {
        FormPresentationGraphBuilder::assertValid($presentation);
        $assert(true, $name . ': graph is valid');
    } catch (InvalidArgumentException $error) {
        $assert(false, $name . ': graph is valid', $error->getMessage());
    }
}

// The rest of the star rating is already in the graph: option-label typography
// from the label's text carrier and the group's flex row.
$presentation = $graph($starForm, $starCss);
$label = array_column($presentation['controls'] ?? array(), null, 'index')[2]['label']['styles'] ?? array();
$assert(array( 'color' => '#514d43', 'font_size' => '27px', 'line_height' => '1' ) === array_intersect_key($label, array_flip(array( 'color', 'font_size', 'line_height' ))), 'star option labels carry their glyph typography', json_encode($label));
$row = $presentation['control_rows'][0] ?? array();
$assert('flex' === ($row['styles']['display'] ?? null) && '6px' === ($row['styles']['gap'] ?? null) && array(0, 1, 2, 3, 4) === array_column($row['members'] ?? array(), 'index'), 'the five stars share one flex row', json_encode($row));

// Conditional paint is a control variant under the same vocabulary.
$conditional = $graph($starForm, '@media (max-width:40rem){.rating-input input{opacity:0}}');
$variants = array_values(array_filter($conditional['variants'] ?? array(), static fn (array $variant): bool => 'control' === $variant['role'] && 0 === $variant['index']));
$assert('0' === ($variants[0]['style_patch']['opacity'] ?? null), 'conditional choice paint is a control variant', json_encode($conditional['variants'] ?? array()));
FormPresentationGraphBuilder::assertValid($conditional);

// Clips are owned by choice controls; a label claiming one is invalid.
$tampered = $presentation;
foreach ( $tampered['controls'] as &$controlRow ) {
    if ( 0 === $controlRow['index'] ) {
        $controlRow['label']['styles']['clip_path'] = 'inset(50%)';
        $controlRow['label']['provenance'][0]['properties'][] = 'clip-path';
    }
}
unset($controlRow);
try {
    FormPresentationGraphBuilder::assertValid($tampered);
    $assert(false, 'a label paint fact is rejected');
} catch (InvalidArgumentException $expected) {
    $assert(true, 'a label paint fact is rejected');
}

// #7899: a hidden choice input whose next sibling draws the visible box (a
// styled consent checkbox) reports that visual proxy's box and its checked
// paint, so a provider can draw its own native input as the source box.
$check = '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="m5 12 4 4L19 6"></path></svg>';
$proxyConsent = '<label class="review-consent"><input type="checkbox" name="consent" required><span>' . $check . '</span>I agree</label>';
$proxyCss = ':root{--gold-light:#d1b879}.review-consent{display:flex;gap:9px;padding:12px}.review-consent input{opacity:0;position:absolute}'
    . '.review-consent>span{border:1px solid #ffffff40;flex:none;place-items:center;width:17px;height:17px;display:grid;color:#0000!important;margin:0!important}'
    . '.review-consent input:checked+span{background:var(--gold-light);border-color:var(--gold-light);color:#121210!important}';
// Each case: fields, CSS, expected proxy styles (null: no proxy), expected checked patch (null: no variant).
$proxyCases = array(
    'opacity-hidden checkbox draws its sibling box' => array( $proxyConsent, $proxyCss, array( 'border' => '1px solid #ffffff40', 'color' => '#0000', 'flex' => 'none', 'height' => '17px', 'margin' => '0', 'width' => '17px' ), array( 'background' => '#d1b879', 'border_color' => '#d1b879', 'color' => '#121210' ) ),
    'general sibling checked rule' => array( $proxyConsent, '.review-consent input{clip-path:inset(50%)}.review-consent span{width:1rem;height:1rem;border-radius:3px}.review-consent input:checked~span{background:#000}', array( 'border_radius' => '3px', 'height' => '1rem', 'width' => '1rem' ), array( 'background' => '#000' ) ),
    'a weaker checked rule loses to the base' => array( $proxyConsent, '.review-consent input{opacity:0}.review-consent>span{width:17px;height:17px;background:#fff!important}input:checked+span{background:#000}', array( 'background' => '#fff', 'height' => '17px', 'width' => '17px' ), null ),
    'a visible input keeps its own paint' => array( $proxyConsent, '.review-consent>span{width:17px;height:17px}.review-consent input:checked+span{background:#000}', null, null ),
    'a sibling without a box is not a proxy' => array( $proxyConsent, '.review-consent input{opacity:0}.review-consent>span{color:red}', null, null ),
    'a sibling with text is not a proxy' => array( '<label class="review-consent"><input type="checkbox" name="consent" required><span>I agree</span></label>', '.review-consent input{opacity:0}.review-consent>span{width:17px;height:17px}', null, null ),
    // The option's text can sit between the input and the box it draws.
    'a box after the option text' => array( '<label class="choice"><input type="checkbox" name="consent" required><span class="choice-label">I agree</span><span class="choice-mark"></span><span class="choice-outline"></span></label>', '.choice{display:inline-flex;align-items:center;column-gap:11px;position:relative}.choice input{opacity:0;width:20px;height:20px}.choice-mark,.choice-outline{position:absolute;left:0;width:20px;height:20px}.choice-mark{box-sizing:border-box;border:1px solid #1a1a1a;border-radius:25%}.choice input:checked~.choice-mark{background-color:#1a1a1a}', array( 'border' => '1px solid #1a1a1a', 'border_radius' => '25%', 'box_sizing' => 'border-box', 'height' => '20px', 'width' => '20px' ), array( 'background_color' => '#1a1a1a' ) ),
    'a later sibling holding another control is not a proxy' => array( '<label class="choice"><input type="checkbox" name="other"><span>Other</span><span class="choice-mark"><input type="text" name="other_text"></span></label>', '.choice input[type=checkbox]{opacity:0}.choice-mark{width:20px;height:20px}', null, null ),
);
foreach ( $proxyCases as $name => [ $fields, $css, $expected, $checked ] ) {
    $presentation = $graph($fields, $css);
    $row = array_column($presentation['controls'] ?? array(), null, 'index')[0] ?? array();
    $proxy = $row['control_proxy'] ?? null;
    $variants = array_values(array_filter($presentation['variants'] ?? array(), static fn (array $variant): bool => 'control_proxy' === $variant['role']));
    $assert($expected === ( null === $proxy ? null : $proxy['styles'] ), $name . ': proxy box', json_encode($proxy));
    $assert(( null === $checked ? array() : array( array( 'kind' => 'state', 'state' => 'checked' ) ) ) === array_column($variants, 'condition'), $name . ': one checked state variant', json_encode($variants));
    if ( null !== $checked ) {
        $assert($checked === ( $variants[0]['style_patch'] ?? null ), $name . ': checked paint', json_encode($variants));
        $assert(str_contains($variants[0]['provenance'][0]['selector'] ?? '', ':checked'), $name . ': checked provenance names its rule', json_encode($variants[0]['provenance'] ?? null));
    }
    if ( null !== $proxy ) {
        // The input's own hidden paint stays reported beside its proxy.
        $assert(isset($row['control']['styles']) && array() !== array_intersect_key($row['control']['styles'], array_flip(array( 'opacity', 'clip_path' ))), $name . ': input keeps its own paint facts', json_encode($row['control'] ?? null));
        $assert('generic/computed-form-presentation/v1' !== $presentation['schema'], $name . ': proxy graphs use the v2 envelope');
    }
    try {
        FormPresentationGraphBuilder::assertValid($presentation);
        $assert(true, $name . ': graph is valid');
    } catch (InvalidArgumentException $error) {
        $assert(false, $name . ': graph is valid', $error->getMessage());
    }
}

// A hidden checkbox whose next sibling is a text-free spacing wrapper around
// the sized box (`<span class="slot"><span class="box"></span></span>`):
// the box is the proxy, and the wrapper's outer margins space it from the
// label. Without them the provider draws a native box beside the caption.
$nestedConsent = '<label class="n"><input type="checkbox" name="consent" required><span class="slot"><span class="box"></span></span><div class="caption">I agree</div></label>';
$nestedCss = 'span{margin:0;padding:0;border:0}.n{display:flex;align-items:center}'
    . '.n input{clip:rect(1px,1px,1px,1px);clip-path:inset(50%);position:absolute;width:1px;height:1px;margin:-1px}'
    . '.n .slot{display:flex;align-items:center;margin-inline-end:12px}'
    . '.n .box{border:1px solid #515b2a;box-sizing:content-box;display:inline-block;width:14px;height:14px}';
// Each case: fields, CSS, expected proxy styles (null: no proxy).
$nestedCases = array(
    'a spacing wrapper around the sized box' => array( $nestedConsent, $nestedCss, array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '14px' ) ),
    'a sized line slot around the box' => array( $nestedConsent, $nestedCss . '.n .slot{height:1lh;background:0 0}', array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '14px' ) ),
    'a centred line slot offsets its box' => array( $nestedConsent, $nestedCss . '.n .slot{height:1lh;line-height:1.5;font-size:16px}', array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_bottom' => '4px', 'margin_inline_end' => '12px', 'margin_top' => '4px', 'width' => '14px' ) ),
    'a centred px slot offsets its box' => array( $nestedConsent, $nestedCss . '.n .slot{height:21px}', array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_bottom' => '2.5px', 'margin_inline_end' => '12px', 'margin_top' => '2.5px', 'width' => '14px' ) ),
    'a scaled border width counts toward the box height' => array( $nestedConsent, $nestedCss . '.n .slot{height:24px}.n .box{border-width:calc(2 * 1px)}', array( 'border' => '1px solid #515b2a', 'border_width' => 'calc(2 * 1px)', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_bottom' => '3px', 'margin_inline_end' => '12px', 'margin_top' => '3px', 'width' => '14px' ) ),
    'a layout-relative border width adds no offset' => array( $nestedConsent, $nestedCss . '.n .slot{height:24px}.n .box{border-width:1vw}', array( 'border' => '1px solid #515b2a', 'border_width' => '1vw', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '14px' ) ),
    'a top-aligned slot keeps its box at the top' => array( $nestedConsent, $nestedCss . '.n .slot{height:24px;align-items:flex-start}', array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '14px' ) ),
    'an unresolved slot line height adds no offset' => array( $nestedConsent, $nestedCss . '.n .slot{height:1lh;line-height:1.5}', array( 'border' => '1px solid #515b2a', 'box_sizing' => 'content-box', 'height' => '14px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '14px' ) ),
    'a wrapper that paints is not a spacing wrapper' => array( $nestedConsent, $nestedCss . '.n .slot{background:#fff}', null ),
    'a painted sized wrapper stays the proxy' => array( $nestedConsent, $nestedCss . '.n .slot{width:20px;height:20px;border:1px solid #000}', array( 'border' => '1px solid #000', 'height' => '20px', 'margin' => '0', 'margin_inline_end' => '12px', 'width' => '20px' ) ),
    'a wrapper with two children is not a spacing wrapper' => array( str_replace('<span class="box"></span>', '<span class="box"></span><i></i>', $nestedConsent), $nestedCss, null ),
    'a wrapper around an unsized child is not a proxy' => array( $nestedConsent, str_replace('width:14px;height:14px', 'color:red', $nestedCss), null ),
    'a box with its own margin keeps the wrapper unresolved' => array( $nestedConsent, $nestedCss . '.n .box{margin:2px}', null ),
);
foreach ( $nestedCases as $name => [ $fields, $css, $expected ] ) {
    $presentation = $graph($fields, $css);
    $row = array_column($presentation['controls'] ?? array(), null, 'index')[0] ?? array();
    $proxy = $row['control_proxy'] ?? null;
    $assert($expected === ( null === $proxy ? null : $proxy['styles'] ), $name . ': proxy box', json_encode($proxy));
    if ( null !== $proxy ) {
        $properties = array_merge(...array_map(static fn (array $fact): array => $fact['properties'], $proxy['provenance']));
        $assert(in_array('margin-inline-end', $properties, true) && in_array('width', $properties, true), $name . ': wrapper and box facts carry provenance', json_encode($proxy['provenance']));
    }
    try {
        FormPresentationGraphBuilder::assertValid($presentation);
        $assert(true, $name . ': graph is valid');
    } catch (InvalidArgumentException $error) {
        $assert(false, $name . ': graph is valid', $error->getMessage());
    }
}

// A checked state cannot be attached to the native control role.
$presentation = $graph($proxyConsent, $proxyCss);
foreach ( array( 'control' => 'a native control checked state is rejected', 'control_proxy' => 'a media-free proxy keeps its checked state valid' ) as $role => $message ) {
    $tampered = $presentation;
    foreach ( $tampered['variants'] as &$variant ) {
        if ( 'control_proxy' === $variant['role'] ) $variant['role'] = $role;
    }
    unset($variant);
    try {
        FormPresentationGraphBuilder::assertValid($tampered);
        $assert('control_proxy' === $role, $message);
    } catch (InvalidArgumentException $expected) {
        $assert('control' === $role, $message, $expected->getMessage());
    }
}

// The proxy's checkmark is reported as its glyph: sanitized standalone
// markup (currentColor kept, each state's colour beside it), its size, and
// whether it shows at rest and while checked.
$glyphMarkup = '<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="m5 12 4 4L19 6"></path></svg>';
$hiddenSvgCss = '.c input{opacity:0}.c>span{width:17px;height:17px;color:#000}.c span svg{opacity:0;width:12px;height:12px}.c input:checked+span svg{opacity:1}';
$glyphConsent = static fn (string $glyph): string => '<label class="c"><input type="checkbox" name="consent" required><span>' . $glyph . '</span>I agree</label>';
// Each case: fields, CSS, expected glyph (null: none).
$glyphCases = array(
    'transparent resting colour hides the checkmark until checked' => array( $proxyConsent, $proxyCss, array( 'markup' => $glyphMarkup, 'width' => '14px', 'height' => '14px', 'rest' => array( 'visible' => false, 'color' => '#0000' ), 'checked' => array( 'visible' => true, 'color' => '#121210' ) ) ),
    'a checked descendant rule shows a hidden svg' => array( $glyphConsent($check), $hiddenSvgCss, array( 'markup' => $glyphMarkup, 'width' => '12px', 'height' => '12px', 'rest' => array( 'visible' => false, 'color' => '#000' ), 'checked' => array( 'visible' => true, 'color' => '#000' ) ) ),
    'a glyph shown at rest stays visible in both states' => array( $glyphConsent($check), '.c input{opacity:0}.c>span{width:17px;height:17px;color:#333}.c input:checked+span{color:#fff}', array( 'markup' => $glyphMarkup, 'width' => '14px', 'height' => '14px', 'rest' => array( 'visible' => true, 'color' => '#333' ), 'checked' => array( 'visible' => true, 'color' => '#fff' ) ) ),
    'an inherited glyph colour is unknown' => array( $glyphConsent($check), '.c input{opacity:0}.c>span{width:17px;height:17px}', null ),
    'a glyph never shown is not reported' => array( $glyphConsent($check), '.c input{opacity:0}.c>span{width:17px;height:17px;color:transparent}', null ),
    'a proxy with text beside its svg draws no glyph' => array( $glyphConsent($check . '<b></b>'), '.c input{opacity:0}.c>span{width:17px;height:17px;color:#000}', null ),
);
foreach ( $glyphCases as $name => [ $fields, $css, $expected ] ) {
    $presentation = $graph($fields, $css);
    $row = array_column($presentation['controls'] ?? array(), null, 'index')[0] ?? array();
    $assert(isset($row['control_proxy']['styles']), $name . ': proxy reported', json_encode($row));
    $assert($expected === ( $row['control_proxy']['glyph'] ?? null ), $name . ': glyph', json_encode($row['control_proxy']['glyph'] ?? null));
    try {
        FormPresentationGraphBuilder::assertValid($presentation);
        $assert(true, $name . ': graph is valid');
    } catch (InvalidArgumentException $error) {
        $assert(false, $name . ': graph is valid', $error->getMessage());
    }
}

// A choice named by aria-label, with no label element, still reports its visible caption's typography.
$unlabelled = static fn (string $caption, string $around = ''): string => '<div class="option"><input type="radio" name="length" value="half" aria-label="Half day"><span class="ring"></span><span class="caption"><div>' . $caption . '</div></span></div>' . $around;
$captionCss = '.option input{position:absolute;width:1px;height:1px;clip:rect(1px,1px,1px,1px)}.ring{width:14px;height:14px;border:1px solid #e8a9b8;border-radius:50%}.caption{color:#223344;font-size:16px}';
$captionStyles = static function (string $fields) use ($graph, $captionCss): array {
    $row = array_column($graph($fields, $captionCss)['controls'] ?? array(), null, 'index')[0] ?? array();
    return array_intersect_key($row['label']['styles'] ?? array(), array( 'color' => 1, 'font_size' => 1 ));
};
$styles = $captionStyles($unlabelled('Half day'));
ksort($styles);
$assert(array( 'color' => '#223344', 'font_size' => '16px' ) === $styles, 'an unlabelled radio reports its caption typography', json_encode($styles));
$styles = $captionStyles($unlabelled('Half day with lunch'));
$assert(array() === $styles, 'text that is not the option name is not its caption', json_encode($styles));

// A glyph is passive standalone SVG with a size and a visible state.
$presentation = $graph($proxyConsent, $proxyCss);
$tampers = array(
    'script markup' => static fn (array $glyph): array => array( 'markup' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><path d="M0 0"/></svg>' ) + $glyph,
    'markup without a namespace' => static fn (array $glyph): array => array( 'markup' => '<svg viewBox="0 0 24 24" stroke="currentColor"><path d="M0 0"></path></svg>' ) + $glyph,
    'an unsized glyph' => static fn (array $glyph): array => array( 'width' => 'auto' ) + $glyph,
    'a never-visible glyph' => static fn (array $glyph): array => array( 'checked' => array( 'visible' => false, 'color' => '#121210' ) ) + $glyph,
    'a currentColor glyph without its colour' => static fn (array $glyph): array => array( 'checked' => array( 'visible' => true ) ) + $glyph,
);
foreach ( $tampers as $name => $tamper ) {
    $tampered = $presentation;
    foreach ( $tampered['controls'] as &$row ) {
        if ( isset($row['control_proxy']['glyph']) ) $row['control_proxy']['glyph'] = $tamper($row['control_proxy']['glyph']);
    }
    unset($row);
    try {
        FormPresentationGraphBuilder::assertValid($tampered);
        $assert(false, 'a glyph with ' . $name . ' is rejected');
    } catch (InvalidArgumentException $expected) {
        $assert(str_contains($expected->getMessage(), 'glyph'), 'a glyph with ' . $name . ' is rejected', $expected->getMessage());
    }
}

if ( 0 < $failures ) {
    fwrite(STDERR, "form presentation choice control paint FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "form presentation choice control paint passed: {$passes} assertions\n";
