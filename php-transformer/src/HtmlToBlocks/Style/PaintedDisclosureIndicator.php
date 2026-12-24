<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/**
 * An empty disclosure indicator drawn entirely by CSS.
 *
 * A source toggle often marks its state with an empty element whose own box
 * (a bordered circle, a filled square) and `::before`/`::after` boxes (the
 * bars of a plus or a chevron) are the whole artwork. The element has no text
 * and no SVG, so it is not label content and it carries nothing core's
 * accordion heading can save: core saves its own icon slot instead. The
 * indicator's resolved box and pseudo-element boxes, closed and open, are
 * restated on that slot so the row keeps its indicator and its height.
 *
 * The bars may instead be two empty elements laid over each other in an empty
 * wrapper. The wrapper is then the indicator, and the slot's two generated
 * boxes draw its bars.
 *
 * The open state is resolved by the source's own disclosure state: the nearest
 * `<details>` with `open`, or the control with `aria-expanded="true"`.
 */
final class PaintedDisclosureIndicator
{
    /** The indicator's own box. */
    private const BOX_PROPERTIES = array(
        'box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-width', 'border-style', 'border-color',
        'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius',
        'background', 'background-color', 'background-image', 'background-position', 'background-size', 'background-repeat', 'background-clip', 'background-origin',
        'box-shadow', 'outline', 'color', 'opacity', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'align-self', 'order',
        'transform', 'rotate', 'scale', 'translate', 'transform-origin',
        'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay',
    );

    /** A generated box's paint and placement. */
    private const PSEUDO_PROPERTIES = array(
        'content', 'display', 'position', 'inset', 'top', 'right', 'bottom', 'left',
        'box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'border', 'border-width', 'border-style', 'border-color',
        'border-top', 'border-right', 'border-bottom', 'border-left', 'border-radius',
        'background', 'background-color', 'background-image', 'background-position', 'background-size', 'background-repeat',
        'box-shadow', 'color', 'opacity', 'font', 'font-family', 'font-size', 'font-weight', 'line-height',
        'transform', 'rotate', 'scale', 'translate', 'transform-origin',
        'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay',
    );

    /** Properties whose open value the indicator restates when its state changes them. */
    private const STATEFUL_PROPERTIES = array(
        'background', 'background-color', 'background-image', 'border-color', 'color', 'opacity',
        'transform', 'rotate', 'scale', 'translate',
    );

    public function __construct(private readonly StyleResolver $styles)
    {
    }

    /**
     * Slot presentation for the control's painted indicator, or an empty array
     * when the control holds no single empty element that paints.
     *
     * A source may swap two elements with the state (a chevron pointing down,
     * another pointing up): the slot shows the one each state shows.
     *
     * @return array<string, string|list<DOMElement>> `closed`/`open` for the
     *   slot, `before_closed`/`before_open`/`after_closed`/`after_open` for its
     *   generated boxes, and the source `elements` the slot now paints.
     */
    public function presentation(DOMElement $control): array
    {
        $indicator = $this->indicator($control);
        if ( null === $indicator ) return array();
        $closed = $this->resolve($indicator);
        $elements = array($indicator);
        $open = $this->resolveOpen($control, $elements) ?? $closed;
        if ( array() === $closed['box'] && array() === $closed['before'] && array() === $closed['after'] ) return array();

        // Core fills its slot with a `+` glyph and sizes it in `em`; the glyph
        // is hidden and the source box replaces core's. Generated boxes keep
        // the indicator's own type size so their `em` lengths still resolve.
        $fontSize = $this->styles->typography()->authoredInheritedPropertyWinner($indicator, 'font-size');
        $fontSize = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($fontSize, $indicator));
        $slot = array_merge(
            array('display' => 'block', 'position' => 'relative', 'box-sizing' => 'content-box', 'width' => 'auto', 'height' => 'auto', 'transform' => 'none', 'rotate' => 'none'),
            $closed['box'],
            array('font-size' => '0', 'line-height' => '0')
        );
        $states = array(
            'elements' => $elements,
            'closed' => $this->css($slot),
            // Core turns its slot on open; the source state decides instead.
            'open' => $this->css(array_merge(
                array('transform' => $slot['transform'], 'rotate' => $slot['rotate']),
                $this->changed($closed['box'], $open['box'])
            )),
        );
        foreach ( array('before', 'after') as $pseudo ) {
            if ( array() === $closed[ $pseudo ] && array() === $open[ $pseudo ] ) continue;
            $base = '' !== $fontSize && ! isset($closed[ $pseudo ]['font-size']) && ! isset($closed[ $pseudo ]['font']) ? array('font-size' => $fontSize) : array();
            // A glyph is drawn in the indicator's own type, usually an icon
            // font its class names; the slot would draw it in the label's.
            if ( ! isset($closed[ $pseudo ]['font']) && 1 !== preg_match('/^(["\'])\s*\1$/', trim($closed[ $pseudo ]['content'] ?? '""')) ) {
                foreach ( array('font-family' => '', 'font-weight' => '', 'font-style' => '', 'line-height' => 'normal') as $property => $default ) {
                    $value = $this->styles->typography()->authoredInheritedPropertyWinner($indicator, $property);
                    $value = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $indicator));
                    if ( '' !== ( $value = '' !== $value ? $value : $default ) ) $base[ $property ] = $value;
                }
            }
            $states[ $pseudo . '_closed' ] = $this->css(array_merge($base, $closed[ $pseudo ]));
            $states[ $pseudo . '_open' ] = $this->css($this->changed($closed[ $pseudo ], $open[ $pseudo ]));
        }

        return $states;
    }

    /** The control's one empty, visible element that paints a box or generated boxes. */
    private function indicator(DOMElement $control): ?DOMElement
    {
        $found = array();
        foreach ( $control->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || '' !== trim($element->textContent) ) continue;
            if ( in_array(strtolower($element->tagName), array('svg', 'img', 'picture', 'video', 'canvas', 'iframe', 'input', 'br', 'wbr', 'template', 'script', 'style'), true) ) continue;
            if ( null !== $element->firstElementChild ) continue;
            if ( CssValueInspector::hidesBox($this->styles->resolvedPresentationDeclarations($element)) ) continue;
            if ( ! $this->paints($element) ) continue;
            $found[] = $element;
        }
        if ( 2 !== count($found) ) return $found[0] ?? null;
        $wrapper = $found[0]->parentNode;

        return $wrapper instanceof DOMElement && ! $wrapper->isSameNode($control) && $found === $this->bars($wrapper) ? $wrapper : null;
    }

    /**
     * The two bars an empty wrapper lays over each other, or an empty array.
     *
     * A generated box of the slot stands in for a bar only when the bar is out
     * of flow, has no generated box of its own, and is placed by the wrapper:
     * the slot is positioned, so an offset that the source measures from an
     * outer box would move.
     *
     * @return list<DOMElement>
     */
    private function bars(DOMElement $wrapper): array
    {
        if ( '' !== trim($wrapper->textContent) || $this->styles->generatesPseudoElementBox($wrapper) ) return array();
        $positioned = ! in_array($this->declared($wrapper, array('position'))['position'] ?? 'static', array('static', 'initial', 'unset', 'revert'), true);
        $bars = array();
        foreach ( $wrapper->childNodes as $bar ) {
            if ( ! $bar instanceof DOMElement ) continue;
            if ( null !== $bar->firstElementChild || $this->styles->generatesPseudoElementBox($bar) ) return array();
            $placement = $this->declared($bar, array('position', 'inset', 'top', 'right', 'bottom', 'left'));
            if ( 'absolute' !== ( $placement['position'] ?? '' ) ) return array();
            unset($placement['position']);
            if ( ! $positioned && array() !== array_diff($placement, array('auto')) ) return array();
            $bars[] = $bar;
        }

        return 2 === count($bars) ? $bars : array();
    }

    private function paints(DOMElement $element): bool
    {
        if ( $this->styles->generatesPseudoElementBox($element) ) return true;
        $box = $this->declared($element, self::BOX_PROPERTIES);
        if ( ! CssValueInspector::isNonZero($box['width'] ?? '') || ! CssValueInspector::isNonZero($box['height'] ?? '') ) return false;
        foreach ( $box as $property => $value ) {
            if ( str_starts_with($property, 'background') && CssValueInspector::backgroundPaints($value) ) return true;
            if ( preg_match('/^border(?:-(?:top|right|bottom|left))?(?:-width)?$/', $property) && CssValueInspector::isNonZero($value) && ! str_contains($value, 'none') ) return true;
        }

        return false;
    }

    /** @return array{box: array<string, string>, before: array<string, string>, after: array<string, string>} */
    private function resolve(DOMElement $indicator): array
    {
        $resolved = array('box' => $this->declared($indicator, self::BOX_PROPERTIES), 'before' => array(), 'after' => array());
        if ( null !== $indicator->firstElementChild ) {
            foreach ( $this->bars($indicator) as $index => $bar ) {
                $resolved[ 0 === $index ? 'before' : 'after' ] = array('content' => '""') + $this->declared($bar, self::PSEUDO_PROPERTIES);
            }

            return $resolved;
        }
        foreach ( array('before', 'after') as $pseudo ) {
            $declarations = $this->declared($indicator, self::PSEUDO_PROPERTIES, $pseudo);
            $content = strtolower($declarations['content'] ?? '');
            if ( in_array($content, array('', 'none', 'normal'), true) ) continue;
            $resolved[ $pseudo ] = $declarations;
        }

        return $resolved;
    }

    /**
     * The indicator resolved in its source's open state, through a connected
     * clone of the disclosure so author rules addressing its ancestors match.
     *
     * @param list<DOMElement> $elements The closed indicator; the element the
     *   open state shows instead is added.
     * @return array{box: array<string, string>, before: array<string, string>, after: array<string, string>}|null
     */
    private function resolveOpen(DOMElement $control, array &$elements): ?array
    {
        $root = null;
        for ( $node = $control; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'details' === strtolower($node->tagName) ) {
                $root = $node;
                break;
            }
        }
        if ( null === $root && $control->hasAttribute('aria-expanded') ) $root = $control;
        $parent = $root?->parentNode;
        if ( null === $root || null === $parent ) return null;
        $clone = $root->cloneNode(true);
        if ( ! $clone instanceof DOMElement ) return null;
        $clonedControl = $control->isSameNode($root) ? $clone : self::counterpart($root, $clone, $control);
        if ( null === $clonedControl ) return null;
        if ( 'details' === strtolower($clone->tagName) ) $clone->setAttribute('open', '');
        if ( $clonedControl->hasAttribute('aria-expanded') ) {
            $clonedControl->setAttribute('aria-expanded', 'true');
            // Collapse scripts mark the closed control with this class and
            // remove it together with the attribute's `false`.
            $classes = preg_split('/\s+/', $clonedControl->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            if ( in_array('collapsed', $classes, true) ) $clonedControl->setAttribute('class', implode(' ', array_diff($classes, array('collapsed'))));
        }

        $parent->replaceChild($clone, $root);
        try {
            // The open state may hide one bar; both still belong to the wrapper.
            $indicator = ( null === $elements[0]->firstElementChild ? $this->indicator($clonedControl) : null )
                ?? self::counterpart($control, $clonedControl, $elements[0]);
            $open = null === $indicator ? null : $this->resolve($indicator);
        } finally {
            $parent->replaceChild($root, $clone);
        }
        $source = null === $indicator ? null : self::counterpart($clonedControl, $control, $indicator);
        if ( null !== $source && ! $source->isSameNode($elements[0]) ) $elements[] = $source;

        return $open;
    }

    /** The element at the same place in a copy of the tree. */
    private static function counterpart(DOMElement $from, DOMElement $to, DOMElement $element): ?DOMElement
    {
        foreach ( $from->getElementsByTagName('*') as $index => $candidate ) {
            if ( $candidate->isSameNode($element) ) return $to->getElementsByTagName('*')->item($index);
        }

        return null;
    }

    /**
     * Author declarations at the reference viewport, weakest first, with
     * custom properties resolved and anything a rule cannot carry dropped.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function declared(DOMElement $element, array $properties, string $pseudo = ''): array
    {
        $declarations = array();
        $resolved = $this->styles->authorViewport->atViewport($element, $properties, StyleResolver::DESKTOP_REFERENCE_WIDTH, pseudoElement: $pseudo);
        foreach ( $resolved as $property => $value ) {
            $value = CssValueInspector::carriableDeclarationValue($this->styles->customProperties->resolve($value, $element));
            if ( '' !== $value ) $declarations[ $property ] = $value;
        }

        return $declarations;
    }

    /**
     * The open declarations that differ from the closed ones. A stateful
     * property the open state drops returns to its initial value.
     *
     * @param array<string, string> $closed
     * @param array<string, string> $open
     * @return array<string, string>
     */
    private function changed(array $closed, array $open): array
    {
        $changed = array();
        foreach ( $open as $property => $value ) {
            if ( ( $closed[ $property ] ?? null ) !== $value ) $changed[ $property ] = $value;
        }
        foreach ( array_diff_key($closed, $open) as $property => $value ) {
            if ( in_array($property, self::STATEFUL_PROPERTIES, true) ) $changed[ $property ] = 'initial';
        }

        return $changed;
    }

    /** @param array<string, string> $declarations */
    private function css(array $declarations): string
    {
        return $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
    }
}
