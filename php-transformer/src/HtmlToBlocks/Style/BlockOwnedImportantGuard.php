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
 * Lets a block's own colour, font size and text padding win over an `!important` rule.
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
 *
 * Padding is guarded per side, on paragraphs and headings only: container
 * padding is also handed from the stylesheet to the block (PresetCascade), and
 * a guard there would take that handoff away.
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

    /** Property => the emitted elements that already set it; the text tags => every emitted text block. */
    private const OWNERS = array(
        'color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-text-color ")]',
        'background-color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-background ")]',
        'font-size' => '//*[contains(@style, "font-size") or contains(@class, "-font-size")]',
        'padding-top' => '//*[contains(@style, "padding-top")]',
        'padding-right' => '//*[contains(@style, "padding-right")]',
        'padding-bottom' => '//*[contains(@style, "padding-bottom")]',
        'padding-left' => '//*[contains(@style, "padding-left")]',
        self::TEXT_TAGS => '//p|//h1|//h2|//h3|//h4|//h5|//h6',
    );

    /** The text blocks whose padding is guarded. */
    private const TEXT_TAGS = 'p,h1,h2,h3,h4,h5,h6';

    /** @var array<string, list<DOMElement>>|null */
    private ?array $owners = null;

    private function __construct(private readonly DOMDocument $document)
    {
    }

    /** `$css` with its important block-controlled declarations guarded, checked against the emitted markup's `$document`. */
    public static function stylesheet(string $css, DOMDocument $document): string
    {
        if ( ! str_contains($css, 'important') ) {
            return $css;
        }
        $guard = new self($document);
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
     * Important padding, guarded side by side on the text blocks the rule can
     * select and as authored on everything else; null when it stays whole.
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
        $text = array();
        $other = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm ) {
            $arm = trim($arm);
            $span = self::restingSubject($arm);
            $tag = null !== $span && 1 === preg_match('/^[a-z][a-z0-9-]*/i', substr($arm, $span['start']), $match) ? strtolower($match[0]) : null;
            if ( null === $span || ( null !== $tag && ! in_array($tag, explode(',', self::TEXT_TAGS), true) ) ) {
                $other[] = $arm;
            } elseif ( null !== $tag ) {
                $text[] = $arm;
            } elseif ( ! $this->reachesOwner($arm, self::TEXT_TAGS) ) {
                // A rule no text block meets stays whole: splitting it guards
                // nothing and grows the stylesheet every later pass reads.
                $other[] = $arm;
            } else {
                $scope = static fn (string $condition): string => substr($arm, 0, $span['end']) . $condition . substr($arm, $span['end']);
                $text[] = $scope(':where(' . self::TEXT_TAGS . ')');
                $other[] = $scope(':where(:not(' . self::TEXT_TAGS . '))');
            }
        }
        if ( array() === $text ) {
            return null;
        }
        $css = array() === $other ? '' : implode(',', $other) . '{' . implode(';', array_map(static fn (array $declaration): string => implode(':', $declaration), $declarations)) . '}';
        foreach ( $sides as $side => $values ) {
            $css .= self::prelude(implode(',', $text), $side, fn (string $arm): bool => $this->reachesOwner($arm, $side)) . '{' . implode(';', array_map(static fn (string $value): string => $side . ':' . $value, $values)) . '}';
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
                    if ( $node instanceof DOMElement ) $this->owners[$name][] = $node;
                }
            }
        }
        return $this->owners[$property] ?? array();
    }
}
