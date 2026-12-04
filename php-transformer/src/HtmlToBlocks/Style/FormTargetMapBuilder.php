<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Names the structural boxes of one source form by role, so a provider maps
 * each role onto its own markup instead of re-deriving the form's structure.
 *
 * Roles describe the form, never a provider:
 * - `container`: the form element and each `<fieldset>` holding controls,
 *   with the fields (control indexes) it holds.
 * - `row`: a field's outermost exclusive wrapper, the box holding the
 *   control and its caption (or, uncaptioned, the control alone).
 * - `control_frame`: an exclusive wrapper below the caption level that
 *   boxes the control without its caption, outermost first.
 * - `submit`: the element that paints a submit control.
 *
 * Exclusive wrappers are {@see FormControlTopologyBuilder::exclusiveWrapperAncestors()}:
 * ancestors holding no other control. A `<fieldset>` is always a container,
 * so a field's wrappers end below it. A label is the field's caption, not a
 * wrapper. The presentation graph attaches each target's classes and source
 * cascade facts.
 */
final class FormTargetMapBuilder
{
    public const ROLES = array( 'container', 'row', 'control_frame', 'submit' );

    /**
     * @param list<DOMElement>             $controls           Semantic control inventory in metadata row order.
     * @param array<int, DOMElement>       $presenters         The element painting each control, index for index.
     * @param array<int, list<DOMElement>> $exclusiveAncestors Each control's exclusive wrappers, nearest first.
     * @return list<array{role: string, element: DOMElement, index?: int, fields?: list<int>}>
     */
    public function targets(DOMElement $form, array $controls, array $presenters, array $exclusiveAncestors, int $maxControls): array
    {
        $controls = array_slice($controls, 0, $maxControls, true);
        $targets = array( array( 'role' => 'container', 'element' => $form, 'fields' => array_keys($controls) ) );
        foreach ( $form->getElementsByTagName('fieldset') as $fieldset ) {
            $fields = array_keys(array_filter($controls, static fn (DOMElement $control): bool => SourceDom::elementContains($fieldset, $control)));
            if ( array() !== $fields ) {
                $targets[] = array( 'role' => 'container', 'element' => $fieldset, 'fields' => $fields );
            }
        }
        $hasSoleActionControl = FormControlClassifier::soleActionControlMemo();
        foreach ( $controls as $index => $control ) {
            $label = FormControlLabel::element($control);
            $wrappers = array();
            foreach ( $exclusiveAncestors[$index] ?? array() as $ancestor ) {
                if ( 'fieldset' === strtolower($ancestor->tagName) ) {
                    break;
                }
                if ( null === $label || ! $ancestor->isSameNode($label) ) {
                    $wrappers[] = $ancestor;
                }
            }
            $row = null;
            $frames = array();
            foreach ( $wrappers as $position => $wrapper ) {
                // Uncaptioned, the outermost wrapper is the row; captioned, the row holds the caption.
                $isRow = null === $label ? $position === count($wrappers) - 1 : SourceDom::elementContains($wrapper, $label);
                if ( $isRow ) {
                    $row = $wrapper;
                } else {
                    $frames[] = $wrapper;
                }
            }
            if ( null !== $row ) {
                $targets[] = array( 'role' => 'row', 'element' => $row, 'index' => $index );
            }
            foreach ( array_reverse($frames) as $frame ) {
                $targets[] = array( 'role' => 'control_frame', 'element' => $frame, 'index' => $index );
            }
            if ( self::isSubmit($control, $hasSoleActionControl) ) {
                $targets[] = array( 'role' => 'submit', 'element' => $presenters[$index] ?? $control, 'index' => $index );
            }
        }
        return $targets;
    }

    /** A submit or image input, or a button that submits, as form control metadata decides it. */
    private static function isSubmit(DOMElement $control, \Closure $hasSoleActionControl): bool
    {
        $type = FormControlClassifier::controlType($control);
        return in_array($type, array( 'submit', 'image' ), true)
            || ( 'button' === $type && FormControlClassifier::isSubmitLikeControl($control, $hasSoleActionControl) );
    }
}
