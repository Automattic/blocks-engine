<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use DOMXPath;

/**
 * Lets a block's own colour and font size win over an `!important` rule.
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
 */
final class BlockOwnedImportantGuard
{
    /** Property => the guard that excludes a block setting it itself. */
    private const OWNED_BY = array(
        'color' => ':not(.has-text-color)',
        'background-color' => ':not(.has-background)',
        // Custom sizes are inline only; presets are `has-<slug>-font-size`.
        'font-size' => ':not([style*="font-size"]):not([class*="-font-size"])',
    );

    /** Property => the emitted elements that already set it. */
    private const OWNERS = array(
        'color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-text-color ")]',
        'background-color' => '//*[contains(concat(" ", normalize-space(@class), " "), " has-background ")]',
        'font-size' => '//*[contains(@style, "font-size") or contains(@class, "-font-size")]',
    );

    /** @var array<string, list<DOMElement>>|null */
    private ?array $owners = null;

    private function __construct(private readonly string $markup)
    {
    }

    /** `$css` with its important block-controlled declarations guarded, checked against `$markup`. */
    public static function stylesheet(string $css, string $markup): string
    {
        if ( ! str_contains($css, 'important') ) {
            return $css;
        }
        $guard = new self($markup);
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
            $tokens = CssSelectorTokenizer::tokenize($arm);
            if ( ! $tokens['supported'] || array() === $tokens['compound_spans'] || str_contains($arm, '&') ) {
                continue;
            }
            $span = $tokens['compound_spans'][count($tokens['compound_spans']) - 1];
            $subject = substr($arm, $span['start'], $span['end'] - $span['start']);
            if ( 1 === preg_match('/::|:(?:before|after|first-line|first-letter|hover|focus|focus-visible|focus-within|active|visited|target|checked)(?![\w-])/i', $subject) ) {
                continue;
            }
            if ( null !== $keepsArm && $keepsArm($arm) ) {
                continue;
            }
            $arm = substr($arm, 0, $span['end']) . ':where(' . $guard . ')' . substr($arm, $span['end']);
        }
        unset($arm);
        return implode(',', $arms);
    }

    private function rule(string $prelude, string $body): string
    {
        if ( str_contains($body, '{') ) {
            return $prelude . '{' . $body . '}';
        }
        $kept = array();
        $guarded = array();
        foreach ( CssRuleAnalyzer::declarationList($body) as [ 'name' => $name, 'value' => $value ] ) {
            if ( isset(self::OWNED_BY[$name]) && CssValueInspector::isImportant($value) ) {
                $guarded[$name][] = $name . ':' . $value;
            } else {
                $kept[] = $name . ':' . $value;
            }
        }
        if ( array() === $guarded ) {
            return $prelude . '{' . $body . '}';
        }
        $css = array() === $kept ? '' : $prelude . '{' . implode(';', $kept) . '}';
        foreach ( $guarded as $property => $declarations ) {
            $css .= self::prelude($prelude, $property, fn (string $arm): bool => $this->reachesOwner($arm, $property)) . '{' . implode(';', $declarations) . '}';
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
            $xpath = new DOMXPath(HtmlSerialization::parseFragment($this->markup));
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
