<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Keep the captured resting document when the gallery evidence covers only part of its controls. */
final class CapturedGalleryRestingLayout
{
    public static function restoreIfUnbound(DOMElement $root, DOMElement $stage): bool
    {
        // This capture protocol binds relative steps, not a pressed-state pager.
        // Promoting that pager to generic dots loses its initial paint and its
        // authored state selector. Keep its buttons and the original stage.
        if (!$root->hasAttribute(CaptureEvidence::GALLERY) || $stage->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)) return false;
        $pager = self::unboundPager($root, $stage);
        if (array() === $pager) return false;
        foreach ($pager as $button) $button->setAttribute(CaptureEvidence::RESTING_GALLERY_PAGER, '');

        foreach ($stage->childNodes as $frame) {
            if (!$frame instanceof DOMElement || !$frame->hasAttribute(CaptureEvidence::GALLERY_FRAME)) continue;
            self::releaseFrameDisplay($frame);
        }

        // Removing the consumed evidence prevents a later recognizer from
        // making the very same promotion from the synthetic track or frames.
        foreach (array_merge(array($root), iterator_to_array($root->getElementsByTagName('*'))) as $element) {
            if (!$element instanceof DOMElement || !self::belongsTo($element, $root)) continue;
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (str_starts_with($attribute->name, CaptureEvidence::GALLERY . '-')) $element->removeAttribute($attribute->name);
            }
        }
        $root->removeAttribute(CaptureEvidence::GALLERY);
        $root->setAttribute(CaptureEvidence::RESTING_GALLERY, '');
        return true;
    }

    private static function releaseFrameDisplay(DOMElement $frame): void
    {
        // The active frame must take its display from the author cascade.
        // Leave the inactive frames' lock in place: authored display can
        // override the browser's default presentation of the hidden attribute.
        if ($frame->hasAttribute('hidden')) return;
        $display = $frame->getAttribute(CaptureEvidence::GALLERY_DISPLAY);
        if ('' === $display) return;
        $declarations = CssRuleAnalyzer::declarationList($frame->getAttribute('style'));
        $lock = null;
        foreach ($declarations as $index => ['name' => $name, 'value' => $value]) {
            if ('display' === $name && CssValueInspector::isImportant($value)
                && $display === CssValueInspector::withoutImportant($value)) $lock = $index;
        }
        if (null === $lock) return;
        unset($declarations[$lock]);
        $style = '';
        foreach ($declarations as ['name' => $name, 'value' => $value]) {
            if ('transform' !== $name || 'none' !== $value) $style .= $name . ':' . $value . ';';
        }
        if ('' === $style) $frame->removeAttribute('style');
        else $frame->setAttribute('style', $style);
    }

    /** @return list<DOMElement> */
    private static function unboundPager(DOMElement $root, DOMElement $stage): array
    {
        $pager = array();
        foreach ($root->getElementsByTagName('button') as $button) {
            if (!self::belongsTo($button, $root) || SourceDom::elementContains($stage, $button)
                || !$button->hasAttribute('aria-pressed') || $button->hasAttribute(CaptureEvidence::GALLERY_DIRECTION)) continue;
            foreach ($button->attributes as $attribute) {
                if (preg_match('/^data-(?:[a-z]+-)*slide(?:-[a-z]+)*$/D', $attribute->name)
                    && ctype_digit(trim($attribute->value))) {
                    $pager[] = $button;
                    break;
                }
            }
        }
        return $pager;
    }

    private static function belongsTo(DOMElement $element, DOMElement $root): bool
    {
        for ($node = $element; $node instanceof DOMElement && !$node->isSameNode($root); $node = $node->parentNode) {
            if ($node->hasAttribute(CaptureEvidence::GALLERY)) return false;
        }
        return true;
    }
}
