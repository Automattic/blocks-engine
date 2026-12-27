<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * The source artwork of an accordion heading's icon slot, painted as a
 * background wherever no SVG was rendered into the slot.
 *
 * A generated theme renders the SVG on every page a visitor sees, so there the
 * artwork is only needed in the editor, which shows core's saved slot.
 */
final class RenderedAccordionIcon
{
    /** Follows the heading's toggle in a selector. */
    public const EMPTY_SLOT = '>.wp-block-accordion-heading__toggle-icon:not(:has(>svg))';

    /** The stylesheet with every artwork rule limited to the editor canvas. */
    public static function paintedInEditorOnly(string $css): string
    {
        return (string) preg_replace('/(^|[{},;]\s*)(\.wp-block-accordion-heading\.[\w-]+>\.wp-block-accordion-heading__toggle' . preg_quote(self::EMPTY_SLOT, '/') . ')/', '$1.editor-styles-wrapper $2', $css);
    }
}
