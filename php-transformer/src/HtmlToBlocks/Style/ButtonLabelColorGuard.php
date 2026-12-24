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
 */
final class ButtonLabelColorGuard
{
    /**
     * A form's native button becomes a core/button once a form provider renders
     * it. An accordion's toggle is a button too, but never a core/button.
     */
    private const LINK = '//*[self::button[not(contains(concat(" ", normalize-space(@class), " "), " wp-block-accordion-heading__toggle "))] or contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]';

    private const GUARD = ':where(:not(.wp-block-button__link.has-text-color *))';

    /**
     * @param list<DOMElement> $labels Emitted elements with text inside a button link.
     * @param list<DOMElement> $owned  Those whose link already has a text colour.
     */
    private function __construct(private readonly array $labels, private readonly array $owned)
    {
    }

    /** `$css` with the resting colours of the button labels in `$document` guarded. */
    public static function stylesheet(string $css, DOMDocument $document): string
    {
        $labels = array();
        $owned = array();
        $xpath = new DOMXPath($document);
        foreach ( $xpath->query(self::LINK . '//*[normalize-space(.) != ""]') ?: array() as $label ) {
            if ( $label instanceof DOMElement ) $labels[] = $label;
        }
        if ( array() === $labels ) {
            return $css;
        }
        foreach ( $xpath->query(self::LINK . '[contains(concat(" ", normalize-space(@class), " "), " has-text-color ")]//*[normalize-space(.) != ""]') ?: array() as $label ) {
            if ( $label instanceof DOMElement ) $owned[] = $label;
        }
        $guard = new self($labels, $owned);
        return ( new CssStylesheetTransformer() )->transformStyleRules($css, static fn (string $prelude, string $body): string => $guard->rule($prelude, $body));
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
        $guarded = array_map($this->guardedArm(...), $arms);
        if ( $guarded === $arms ) {
            return $whole;
        }
        return ( array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}' )
            . implode(',', $guarded) . '{' . implode(';', $colors) . '}';
    }

    /** The arm yielding to the link's own colour, or unchanged when it paints no label at rest. */
    private function guardedArm(string $arm): string
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&')
            || 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked|disabled)(?![\w-])/i', $arm) ) {
            return $arm;
        }
        $parsed = CssSelectorMatcher::parse($arm);
        // An imported link colour under this label rule lost to it and still must.
        if ( ! ( $parsed['supported'] ?? false ) || array() === CssSelectorMatcher::filterMatching($this->labels, $parsed)
            || ( array() !== $this->owned && array() !== CssSelectorMatcher::filterMatching($this->owned, $parsed) ) ) {
            return $arm;
        }
        $end = $tokens['compound_spans'][count($tokens['compound_spans']) - 1]['end'];
        return substr($arm, 0, $end) . self::GUARD . substr($arm, $end);
    }
}
