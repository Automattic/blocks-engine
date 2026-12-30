<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

/**
 * The Global Styles CSS WordPress prints for a site plan's theme.json button
 * element, ahead of every theme stylesheet, at zero specificity. A parity
 * check that renders only the theme stylesheets must add it, or a control
 * look that moved to the element appears to vanish.
 */
final class ButtonElementStyles
{
    private const PROPERTIES = array(
        'background-color' => array('color', 'background'),
        'color' => array('color', 'text'),
        'border-radius' => array('border', 'radius'),
        'font-family' => array('typography', 'fontFamily'),
        'font-size' => array('typography', 'fontSize'),
        'font-weight' => array('typography', 'fontWeight'),
        'letter-spacing' => array('typography', 'letterSpacing'),
        'text-transform' => array('typography', 'textTransform'),
    );

    /**
     * Preset custom properties plus the element rule; empty when the theme
     * declares no button element.
     *
     * @param array<string,mixed> $plan A WordPress site plan.
     */
    public static function css(array $plan): string
    {
        $theme = array();
        foreach ($plan['writes'] ?? array() as $write) {
            if ('theme.json' === ($write['target_path'] ?? null)) $theme = json_decode((string) ($write['payload']['data'] ?? ''), true) ?: array();
        }
        $element = $theme['styles']['elements']['button'] ?? array();
        if (!is_array($element) || array() === $element) return '';
        $declarations = array();
        foreach (self::PROPERTIES as $property => [$group, $key]) {
            if (is_string($element[$group][$key] ?? null)) $declarations[] = $property . ':' . self::value($element[$group][$key]);
        }
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            if (is_string($element['spacing']['padding'][$side] ?? null)) $declarations[] = 'padding-' . $side . ':' . self::value($element['spacing']['padding'][$side]);
        }
        $presets = array();
        foreach ($theme['settings']['color']['palette'] ?? array() as $color) $presets[] = '--wp--preset--color--' . $color['slug'] . ':' . $color['color'];
        foreach ($theme['settings']['spacing']['spacingSizes'] ?? array() as $space) $presets[] = '--wp--preset--spacing--' . $space['slug'] . ':' . $space['size'];
        foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) $presets[] = '--wp--preset--font-family--' . $family['slug'] . ':' . $family['fontFamily'];
        foreach ($theme['settings']['typography']['fontSizes'] ?? array() as $size) $presets[] = '--wp--preset--font-size--' . $size['slug'] . ':' . $size['size'];
        return ':root{' . implode(';', $presets) . '}:root :where(.wp-element-button,.wp-block-button__link){' . implode(';', $declarations) . '}';
    }

    private static function value(string $value): string
    {
        return (string) preg_replace('/^var:preset\|([a-z0-9-]+)\|(.+)$/', 'var(--wp--preset--$1--$2)', $value);
    }
}
