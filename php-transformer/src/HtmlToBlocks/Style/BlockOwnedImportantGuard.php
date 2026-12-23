<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Closure;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lets a block's own colour, font size and text or button padding win over an `!important` rule.
 *
 * The editor saves a block's text colour, background colour and font size as
 * an inline declaration (custom value) or a preset class, and marks colours
 * with `has-text-color` / `has-background`. An inline value loses to any
 * `!important` author rule, and a preset class loses to one with more class
 * weight, so an owner's edit never shows on a heading the source painted
 * with `h1{color:#123!important}`. Each such declaration moves to a copy of
 * its rule whose subject steps aside for that marker, as the native-button
 * restatements do (AuthorStylesheetProjector::nativeButtonEditedPropertyExclusion()).
 * The guard sits in `:where()`, so the rule keeps its specificity, and an
 * element without its own value matches exactly as before. A pseudo-element
 * subject is not the block, and the editor sets a resting value, not a hover
 * or focus one, so those subjects keep their declaration unguarded.
 *
 * The imported page must render as before, so an arm stays unguarded when an
 * emitted element that already sets the property matches it: the source rule
 * overrode that imported value (often at one breakpoint only) and still must.
 * A button's imported padding does not count when every important rule reaching
 * the button gives that same value: whichever of them yields, it renders alike.
 *
 * Padding is guarded per side, on paragraphs, headings and button links only:
 * container padding is also handed from the stylesheet to the block
 * (PresetCascade), and a guard there would take that handoff away.
 */
final class BlockOwnedImportantGuard
{
    /** Property => the guard that excludes a block setting it itself. */
    private const OWNED_BY = array(
        'color' => ':not(.has-text-color)',
        'background-color' => ':not(.has-background)',
        // Custom sizes are inline only; presets are `has-<slug>-font-size`.
        'font-size' => ':not([style*="font-size"]):not([class*="-font-size"])',
        'padding-top' => ':not([style*="padding-top"])',
        'padding-right' => ':not([style*="padding-right"])',
        'padding-bottom' => ':not([style*="padding-bottom"])',
        'padding-left' => ':not([style*="padding-left"])',
    );

    /** Property => the emitted elements that already set it; a padding subject => every such emitted element. */
    private const OWNERS = array(
        'color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-text-color ")]',
        'background-color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-background ")]',
        'font-size' => '//*[contains(@style, "font-size") or contains(@class, "-font-size")]',
        'padding-top' => '//*[contains(@style, "padding-top")]',
        'padding-right' => '//*[contains(@style, "padding-right")]',
        'padding-bottom' => '//*[contains(@style, "padding-bottom")]',
        'padding-left' => '//*[contains(@style, "padding-left")]',
        self::TEXT_TAGS => '//p|//h1|//h2|//h3|//h4|//h5|//h6',
        self::BUTTON_LINK => '//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]',
    );

    /** The text blocks whose padding is guarded. */
    private const TEXT_TAGS = 'p,h1,h2,h3,h4,h5,h6';

    /** The element core/button saves its padding on, guarded as well. */
    private const BUTTON_LINK = '.wp-block-button__link';

    /** @var array<string, list<DOMElement>>|null */
    private ?array $owners = null;

    /** @param Closure(DOMElement, string): bool $restatesSource */
    private function __construct(private readonly DOMDocument $document, private readonly Closure $restatesSource)
    {
    }

    /**
     * `$css` with its important block-controlled declarations guarded, checked against the emitted markup's `$document`.
     *
     * @param Closure(DOMElement, string): bool $restatesSource Whether the padding side an emitted
     *     button link carries is the value of every important source rule for it.
     */
    public static function stylesheet(string $css, DOMDocument $document, Closure $restatesSource): string
    {
        if ( ! str_contains($css, 'important') ) {
            return $css;
        }
        $guard = new self($document, $restatesSource);
        return ( new CssStylesheetTransformer() )->transformStyleRules($css, static fn (string $prelude, string $body): string => $guard->rule($prelude, $body));
    }

    /**
     * The prelude with each arm's subject stepping aside for a block that sets `$property`.
     *
     * @param (callable(string): bool)|null $keepsArm Whether an arm must stay unguarded.
     */
    public static function prelude(string $prelude, string $property, ?callable $keepsArm = null): string
    {
        $guard = self::OWNED_BY[$property] ?? null;
        $arms = null === $guard ? null : CssStylesheetTransformer::splitSelectorList($prelude);
        if ( null === $arms ) {
            return $prelude;
        }
        foreach ( $arms as &$arm ) {
            $arm = trim($arm);
            $span = self::restingSubject($arm);
            if ( null === $span || ( null !== $keepsArm && $keepsArm($arm) ) ) {
                continue;
            }
            $arm = substr($arm, 0, $span['end']) . ':where(' . $guard . ')' . substr($arm, $span['end']);
        }
        unset($arm);
        return implode(',', $arms);
    }

    /**
     * The span of an arm's subject compound when it selects a block at rest;
     * null for a pseudo-element, an interaction state or an unread selector.
     *
     * @return array{start:int,end:int}|null
     */
    private static function restingSubject(string $arm): ?array
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&') ) {
            return null;
        }
        $span = $tokens['compound_spans'][count($tokens['compound_spans']) - 1];
        $subject = substr($arm, $span['start'], $span['end'] - $span['start']);
        return 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked)(?![\w-])/i', $subject) ? null : $span;
    }

    private function rule(string $prelude, string $body): string
    {
        if ( str_contains($body, '{') ) {
            return $prelude . '{' . $body . '}';
        }
        $kept = array();
        $guarded = array();
        $padding = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( str_starts_with($name, 'padding') && CssValueInspector::isImportant($value) ) {
                $padding[] = array( $name, $value );
            } elseif ( isset(self::OWNED_BY[$name]) && CssValueInspector::isImportant($value) ) {
                $guarded[$name][] = $name . ':' . $value;
            } else {
                $kept[] = $name . ':' . $value;
            }
        }
        $paddingRules = array() === $padding ? null : $this->paddingRules($prelude, $padding);
        if ( null === $paddingRules ) {
            foreach ( $padding as [ $name, $value ] ) $kept[] = $name . ':' . $value;
        }
        if ( array() === $guarded && null === $paddingRules ) {
            return $prelude . '{' . $body . '}';
        }
        $css = array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}';
        foreach ( $guarded as $property => $declarations ) {
            $css .= self::prelude($prelude, $property, fn (string $arm): bool => $this->reachesOwner($arm, $property)) . '{' . implode(';', $declarations) . '}';
        }
        return $css . $paddingRules;
    }

    /**
     * Important padding, guarded side by side on the text blocks and button
     * links the rule can select and as authored on everything else; null when it stays whole.
     *
     * @param list<array{0:string,1:string}> $declarations
     */
    private function paddingRules(string $prelude, array $declarations): ?string
    {
        $sides = array();
        foreach ( $declarations as [ $name, $value ] ) {
            if ( 'padding' === $name && CssValueInspector::hasPositionalSides($value) ) {
                $values = CssValueInspector::expandBoxShorthand((string) preg_replace('/!\s*important\s*$/i', '', $value));
                foreach ( array( 'top', 'right', 'bottom', 'left' ) as $index => $side ) $sides['padding-' . $side][] = $values[$index] . '!important';
            } elseif ( isset(self::OWNED_BY[$name]) ) {
                $sides[$name][] = $value;
            } else {
                return null;
            }
        }
        $owned = array();
        $other = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
            $arm = trim($arm);
            $span = self::restingSubject($arm);
            $subject = null === $span ? '' : substr($arm, $span['start'], $span['end'] - $span['start']);
            // A restatement that yields to any inline padding needs no guard.
            if ( null === $span || str_contains($subject, ':not([style*="padding"])') ) {
                $other[] = $arm;
                continue;
            }
            $tag = 1 === preg_match('/^[a-z][a-z0-9-]*/i', $subject, $match) ? strtolower($match[0]) : null;
            if ( in_array($tag, explode(',', self::TEXT_TAGS), true) ) {
                $owned[] = $arm;
                continue;
            }
            // A rule none of these blocks meets stays whole: splitting it
            // guards nothing and grows the stylesheet every later pass reads.
            $reached = array_filter(
                null === $tag ? array( self::TEXT_TAGS, self::BUTTON_LINK ) : array( self::BUTTON_LINK ),
                fn (string $blocks): bool => $this->reachesOwner($arm, $blocks)
            );
            if ( array() === $reached ) {
                $other[] = $arm;
            } elseif ( str_contains($subject, self::BUTTON_LINK) ) {
                $owned[] = $arm;
            } else {
                $scope = static fn (string $condition): string => substr($arm, 0, $span['end']) . $condition . substr($arm, $span['end']);
                foreach ( $reached as $blocks ) $owned[] = $scope(':where(' . $blocks . ')');
                $other[] = $scope(':where(:not(' . implode(',', $reached) . '))');
            }
        }
        if ( array() === $owned ) {
            return null;
        }
        $css = array() === $other ? '' : implode(',', $other) . '{' . implode(';', array_map(static fn (array $declaration): string => implode(':', $declaration), $declarations)) . '}';
        foreach ( $sides as $side => $values ) {
            $css .= self::prelude(implode(',', $owned), $side, fn (string $arm): bool => $this->reachesOwner($arm, $side)) . '{' . implode(';', array_map(static fn (string $value): string => $side . ':' . $value, $values)) . '}';
        }
        return $css;
    }

    /** Whether the arm can reach an emitted element that already sets `$property`; unknown counts as yes. */
    private function reachesOwner(string $arm, string $property): bool
    {
        $owners = $this->owners($property);
        if ( array() === $owners ) {
            return false;
        }
        $parsed = CssSelectorMatcher::parse($arm);
        return ! ( $parsed['supported'] ?? false ) || array() !== CssSelectorMatcher::filterMatching($owners, $parsed);
    }

    /** @return list<DOMElement> */
    private function owners(string $property): array
    {
        if ( null === $this->owners ) {
            $xpath = new DOMXPath($this->document);
            $this->owners = array();
            foreach ( self::OWNERS as $name => $query ) {
                $nodes = $xpath->query($query);
                $this->owners[$name] = array();
                foreach ( false === $nodes ? array() : $nodes as $node ) {
                    if ( $node instanceof DOMElement && ! ( str_starts_with($name, 'padding-') && ( $this->restatesSource )($node, $name) ) ) $this->owners[$name][] = $node;
                }
            }
        }
        return $this->owners[$property] ?? array();
    }
}
