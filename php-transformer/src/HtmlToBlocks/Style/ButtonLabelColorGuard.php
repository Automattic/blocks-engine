<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lets a button's text colour reach a label the source painted separately.
 *
 * core/button saves its text colour on the link. A source that colours the
 * label inside the link keeps that rule on the label, which would hide every
 * colour chosen on the block. The label's resting colour therefore applies
 * only while the link has no colour of its own; with one, the label inherits
 * it. Moving the colour onto the link instead would repaint everything there
 * that reads `currentColor`, such as an icon the source left in another colour.
 *
 * The condition sits in `:where()`, so specificity is unchanged, and the
 * imported link carries no colour when its label owns one
 * ({@see SourceBlockAttributeProjector}), so the import renders as before. The
 * editor sets a resting colour, so interaction rules keep theirs.
 *
 * A control lowered to core groups has no colour setting that publishes, so
 * the text colour of a block around it colours its label. There the rule is
 * restated as `inherit` right after itself: leaving it out would let the
 * theme's link colour paint a control published as an `<a>`.
 */
final class ButtonLabelColorGuard
{
    /**
     * A form's native button becomes a core/button once a form provider renders
     * it. An accordion's toggle is a button too, but never a core/button.
     */
    private const LINK = '//*[self::button[not(contains(concat(" ", normalize-space(@class), " "), " wp-block-accordion-heading__toggle "))] or contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]';

    private const GUARD = ':where(:not(.wp-block-button__link.has-text-color *))';

    /** On the outer group of a control lowered to core groups. */
    public const LOWERED_CONTROL_CLASS = 'blocks-engine-lowered-control';

    private const INSIDE_COLORED_BLOCK = ':where([class~="has-text-color"] :is(.' . self::LOWERED_CONTROL_CLASS . ',.' . self::LOWERED_CONTROL_CLASS . ' *))';

    private const LOWERED = '//*[contains(concat(" ", normalize-space(@class), " "), " ' . self::LOWERED_CONTROL_CLASS . ' ")]/descendant-or-self::*[normalize-space(.) != ""]';

    /**
     * @param list<DOMElement> $labels Emitted elements with text inside a button link.
     * @param list<DOMElement> $owned  Those whose link already has a text colour.
     * @param list<DOMElement> $lowered Emitted elements with text in a lowered control, itself included.
     * @param list<DOMElement> $loweredOwned Those already inside a block with a text colour.
     */
    private function __construct(private readonly array $labels, private readonly array $owned, private readonly array $lowered, private readonly array $loweredOwned)
    {
    }

    /** `$css` with the resting colours of the button labels in `$document` guarded. */
    public static function stylesheet(string $css, DOMDocument $document): string
    {
        $xpath = new DOMXPath($document);
        $labels = self::elements($xpath, self::LINK . '//*[normalize-space(.) != ""]');
        $lowered = self::elements($xpath, self::LOWERED);
        if ( array() === $labels && array() === $lowered ) {
            return $css;
        }
        $colored = 'contains(concat(" ", normalize-space(@class), " "), " has-text-color ")';
        $guard = new self(
            $labels,
            self::elements($xpath, self::LINK . '[' . $colored . ']//*[normalize-space(.) != ""]'),
            $lowered,
            array() === $lowered ? array() : self::elements($xpath, self::LOWERED . '[ancestor::*[' . $colored . ']]')
        );
        return ( new CssStylesheetTransformer() )->transformStyleRules($css, static fn (string $prelude, string $body): string => $guard->rule($prelude, $body));
    }

    /** @return list<DOMElement> */
    private static function elements(DOMXPath $xpath, string $query): array
    {
        $elements = array();
        foreach ( $xpath->query($query) ?: array() as $element ) {
            if ( $element instanceof DOMElement ) $elements[] = $element;
        }
        return $elements;
    }

    private function rule(string $prelude, string $body): string
    {
        $whole = $prelude . '{' . $body . '}';
        if ( str_contains($body, '{') || false === stripos($body, 'color') ) {
            return $whole;
        }
        $kept = array();
        $colors = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( 'color' === $name ) {
                $colors[] = $name . ':' . $value;
            } else {
                $kept[] = $name . ':' . $value;
            }
        }
        $arms = array() === $colors ? null : CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms ) {
            return $whole;
        }
        $inheriting = array_values(array_filter(array_map($this->inheritingArm(...), $arms)));
        $important = array() !== array_filter($colors, CssValueInspector::isImportant(...)) ? '!important' : '';
        $inherit = array() === $inheriting ? '' : implode(',', $inheriting) . '{color:inherit' . $important . '}';
        $guarded = array_map($this->guardedArm(...), $arms);
        if ( $guarded === $arms ) {
            return $whole . $inherit;
        }
        return ( array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}' )
            . implode(',', $guarded) . '{' . implode(';', $colors) . '}' . $inherit;
    }

    /** The arm yielding to the link's own colour, or unchanged when it paints no label at rest. */
    private function guardedArm(string $arm): string
    {
        // An imported link colour under this label rule lost to it and still must.
        return $this->paintsOnly($arm, $this->labels, $this->owned) ? self::qualified($arm, self::GUARD) : $arm;
    }

    /** The arm for a lowered control inside a block with a text colour, or null when it paints none at rest. */
    private function inheritingArm(string $arm): ?string
    {
        // So does an imported colour of a block around the control.
        return $this->paintsOnly($arm, $this->lowered, $this->loweredOwned) ? self::qualified($arm, self::INSIDE_COLORED_BLOCK) : null;
    }

    /**
     * Whether a resting arm paints one of `$subjects` and none of `$owned`.
     *
     * @param list<DOMElement> $subjects
     * @param list<DOMElement> $owned
     */
    private function paintsOnly(string $arm, array $subjects, array $owned): bool
    {
        if ( array() === $subjects ) {
            return false;
        }
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&')
            || 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked|disabled)(?![\w-])/i', $arm) ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse($arm);

        return ( $parsed['supported'] ?? false ) && array() !== CssSelectorMatcher::filterMatching($subjects, $parsed)
            && ( array() === $owned || array() === CssSelectorMatcher::filterMatching($owned, $parsed) );
    }

    /** `$condition` added to the arm's subject. */
    private static function qualified(string $arm, string $condition): string
    {
        $spans = CssSelectorTokenizer::tokenize($arm)['compound_spans'];
        $end = $spans[count($spans) - 1]['end'];
        return substr($arm, 0, $end) . $condition . substr($arm, $end);
    }
}
