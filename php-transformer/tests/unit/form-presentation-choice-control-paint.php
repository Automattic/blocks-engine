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

// Paint facts are owned by choice controls; a label claiming one is invalid.
$tampered = $presentation;
foreach ( $tampered['controls'] as &$controlRow ) {
    if ( 0 === $controlRow['index'] ) {
        $controlRow['label']['styles']['opacity'] = '0';
        $controlRow['label']['provenance'][0]['properties'][] = 'opacity';
    }
}
unset($controlRow);
try {
    FormPresentationGraphBuilder::assertValid($tampered);
    $assert(false, 'a label paint fact is rejected');
} catch (InvalidArgumentException $expected) {
    $assert(true, 'a label paint fact is rejected');
}

if ( 0 < $failures ) {
    fwrite(STDERR, "form presentation choice control paint FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "form presentation choice control paint passed: {$passes} assertions\n";
