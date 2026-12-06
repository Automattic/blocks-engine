<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use DOMElement;

/**
 * A container whose text font is set by its own component rule
 * (`.article-body{font:20px/1.85 var(--serif)}`) owns that font as its
 * block's typography attributes (`style.typography.fontFamily`, `fontSize`,
 * `lineHeight`), so the editor shows it and descendants inherit it from the
 * block.
 *
 * The block paints these on the container itself, which is exactly where the
 * rule painted them, so the container owns a property only when one rule
 * decides it at rest, at every screen width and in print: no inline or
 * `!important` value, no viewport, print or interaction-state variant (the
 * block's value would outrank a `:hover` rule), a value the rule spells
 * out (not a CSS-wide keyword or an unreadable `font` shorthand) that
 * differs from what the container inherits, and a rule whose subject names
 * the component by class or id.
 *
 * The author rule keeps its declarations: they render the same value, and a
 * part detached from the container (a footer becoming a template part) still
 * inherits them through its retained ancestor context. An editor's choice
 * outranks them either way, as an inline style or a `!important` preset
 * class.
 */
final class ContainerTypographyOwnership
{
    /** Source font longhands a container block owns, with their typography attribute. */
    public const ATTRIBUTES = array(
        'font-family' => 'fontFamily',
        'font-size' => 'fontSize',
        'line-height' => 'lineHeight',
    );

    public function __construct(private readonly StyleResolver $styles)
    {
    }

    /**
     * The typography `$container` owns, as block
     * `style.typography` values keyed by attribute; empty when none.
     *
     * @param array<string, mixed> $typography The block's existing typography, which keeps its values.
     * @return array<string, string>
     */
    public function claim(DOMElement $container, array $typography = array()): array
    {
        $inline = SourceDeclarations::inline($container);
        if ( isset($inline['font']) || ! $this->styles->conditionalStyle()->declaresFont() ) {
            return array();
        }
        $owned = array();
        foreach ( self::ATTRIBUTES as $property => $attribute ) {
            if ( isset($inline[ $property ]) || isset($typography[ $attribute ]) ) {
                continue;
            }
            $rules = $this->styles->conditionalStyle()->declaringRules($container, $property, true);
            if ( array() === $rules || $this->styles->hasStateStyleFamily($container, $property) || $this->styles->hasStateStyleFamily($container, 'font') ) {
                continue;
            }
            foreach ( $rules as $rule ) {
                if ( array() !== $rule['queries'] ) {
                    continue 2;
                }
            }
            $winner = $rules[ count($rules) - 1 ];
            $value = trim($winner['value']);
            if ( $winner['important'] || '' === $value || CssValueInspector::isCssWideKeyword($value) || ! self::namesComponent($winner['selector']) || $this->restatesInherited($container, $property, $value) ) {
                continue;
            }
            $owned[ $attribute ] = $value;
        }

        return $owned;
    }

    /**
     * Whether the container's value is the one it would inherit anyway: such a
     * rule changes nothing at the container, and a block value would pin the
     * text against a Global Styles change the rule otherwise yields to.
     */
    private function restatesInherited(DOMElement $container, string $property, string $value): bool
    {
        $parent = $container->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $own = $this->styles->customProperties->resolve($value, $container);
        $inherited = $this->styles->typography()->resolvedInheritedTypographyValue($parent, $property);

        return ! str_contains($own, 'var(') && CssValueInspector::comparable($own) === CssValueInspector::comparable($inherited);
    }

    /** Whether the subject compound of `$selector` names a class or id. */
    private static function namesComponent(string $selector): bool
    {
        $parsed = CssSelectorMatcher::parse($selector);
        $compounds = $parsed['compounds'] ?? array();
        $subject = $compounds[ count($compounds) - 1 ] ?? array();

        return ($parsed['supported'] ?? false) && (array() !== ($subject['classes'] ?? array()) || array() !== ($subject['ids'] ?? array()));
    }
}
