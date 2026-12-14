<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * The source tab triggers' look, restated for core/tab-list.
 *
 * core/tab-list saves bare `<button role="tab">` elements, so the source
 * trigger classes are dropped and every author rule addressing them is left
 * with nothing to match. The look is carried as CSS keyed on a class the tab
 * list carries: the unselected trigger's paint on every button and only the
 * selected trigger's differences on the selected one.
 */
final class TabTriggerPresentation
{
    /**
     * Properties that size a trigger as a row item and keep its label on one
     * line. The presentation cascade leaves them out as structural, but a tab
     * button that loses them shrinks and wraps inside a scrolling row.
     */
    private const TRIGGER_ITEM_SIZING_PROPERTIES = array(
        'white-space',
        'white-space-collapse',
        'text-wrap',
        'text-wrap-mode',
        'flex',
        'flex-grow',
        'flex-shrink',
        'flex-basis',
        'min-width',
    );

    public function __construct(
        private readonly ElementPresentationResolver $presentation,
        private readonly HtmlTransformerSession $session
    ) {
    }

    /**
     * Registers the trigger look plus `$listRule` (declarations for the tab
     * list itself, and `$conditionalWrap` its per-query `flex-wrap`) and
     * returns the class the tab list carries, or '' when nothing is carried.
     *
     * `$restingIndex` names the trigger of the member visible at rest, for a
     * source that marks selection only with classes; null when the triggers
     * do not map one to one onto the members.
     *
     * @param list<DOMElement> $triggers
     * @param array<string, string> $listRule
     * @param array<string, string> $conditionalWrap
     */
    public function className(array $triggers, ?int $restingIndex, array $listRule = array(), array $conditionalWrap = array()): string
    {
        if (array() === $triggers) {
            return '';
        }
        // The source marks the selected trigger with state attributes its own CSS
        // keys on (aria-selected, data-state). Carry the unselected look to every
        // button and only the selected trigger's differences to the active one.
        $active = null;
        foreach ($triggers as $trigger) {
            if ('true' === strtolower(trim(SourceDom::attr($trigger, 'aria-selected')))
                || 'active' === strtolower(trim(SourceDom::attr($trigger, 'data-state')))) {
                $active ??= $trigger;
            }
        }
        // A source that marks selection only with classes (a JS toggle of
        // `.on`) leaves no state attribute. The captured set still knows which
        // member was visible at rest, so that member's trigger is the selected one.
        if (null === $active && null !== $restingIndex) {
            $active = $triggers[$restingIndex] ?? null;
        }
        $base = $triggers[0];
        foreach ($triggers as $trigger) {
            if (null === $active || ! $trigger->isSameNode($active)) {
                $base = $trigger;
                break;
            }
        }
        $declarations = self::safeDeclarations($this->triggerDeclarations($base));
        $activeDeclarations = array();
        if ($active instanceof DOMElement && ! $active->isSameNode($base)) {
            $activeDeclarations = array_diff_assoc(
                self::safeDeclarations($this->triggerDeclarations($active)),
                $declarations
            );
        }
        // core/tab-list sets `flex-grow` and `flex-basis` on its buttons to
        // `inherit !important`, so a source trigger that stretches (flex: 1) can
        // only do so through the tab list element itself.
        [$declarations, $listFlex] = $this->splitInheritedFlex($declarations);
        $listRule = array_merge($listRule, $listFlex);
        if (array() === $listRule && array() === $declarations && array() === $activeDeclarations) {
            return '';
        }
        // Core marks the selected tab with a `::before` underline the source's
        // selected trigger never drew; a carried trigger look replaces it.
        $hideUnderline = $active instanceof DOMElement && ! $this->drawsUnderline($active);
        $body = static fn (array $rules): string => implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($rules), $rules));
        $className = 'blocks-engine-tab-list-' . substr(md5($body($listRule) . '|' . serialize($conditionalWrap) . '|' . $body($declarations) . '|' . $body($activeDeclarations) . '|' . ($hideUnderline ? 'u' : '')), 0, 10);
        $css = array();
        if (array() !== $listRule) {
            $css[] = '.wp-block-tab-list.' . $className . '{' . $body($listRule) . '}';
        }
        foreach ($conditionalWrap as $condition => $value) {
            $css[] = $condition . '{.wp-block-tab-list.' . $className . '{flex-wrap:' . $value . '}' . str_repeat('}', substr_count($condition, '{') + 1);
        }
        if (array() !== $declarations) {
            $css[] = '.wp-block-tab-list.' . $className . ' button{' . $body($declarations) . '}';
        }
        if (array() !== $activeDeclarations) {
            $css[] = '.wp-block-tab-list.' . $className . ' button[aria-selected="true"]{' . $body($activeDeclarations) . '}';
        }
        if ($hideUnderline) {
            $css[] = '.wp-block-tab-list.' . $className . ' button[aria-selected="true"]::before{display:none}';
        }
        $this->session->layoutGeometryState()->registerRule($className, implode("\n", $css));

        return $className;
    }

    /**
     * Declarations safe to restate inside a generated rule.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public static function safeDeclarations(array $declarations): array
    {
        $safe = array();
        foreach ($declarations as $property => $value) {
            $property = strtolower(trim((string) $property));
            $value = trim((string) $value);
            if (1 !== preg_match('/^[a-z-]+$/', $property) || '' === $value || 1 === preg_match('/[{};<>\\\\]|url\(|expression\(|@import/i', $value)) {
                continue;
            }
            $safe[$property] = $value;
        }

        return $safe;
    }

    /**
     * The trigger's paint plus its source item sizing and text wrapping. The
     * presentation value wins where both carry a property.
     *
     * @return array<string, string>
     */
    private function triggerDeclarations(DOMElement $trigger): array
    {
        $declarations = $this->presentation->presentationDeclarations($trigger);
        $sizing = array_intersect_key(
            $this->presentation->authorStructuralDeclarations($trigger),
            array_flip(self::TRIGGER_ITEM_SIZING_PROPERTIES)
        );
        foreach ($sizing as $property => $value) {
            $declarations[$property] ??= (string) $value;
        }

        return $declarations;
    }

    /** Does the source's selected trigger draw its own underline marker? */
    private function drawsUnderline(DOMElement $trigger): bool
    {
        $declarations = $this->presentation->presentationDeclarations($trigger);
        foreach (array('text-decoration', 'text-decoration-line') as $property) {
            if (str_contains(strtolower((string) ($declarations[$property] ?? '')), 'underline')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split the flex sizing core/tab-list takes from its own element
     * (`flex-grow`, `flex-basis`) from the declarations that stay on a button.
     *
     * @param array<string, string> $declarations
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function splitInheritedFlex(array $declarations): array
    {
        $list = array();
        if (isset($declarations['flex'])) {
            $tokens = preg_split('/\s+/', strtolower(trim($declarations['flex']))) ?: array();
            $grow = null;
            $shrink = null;
            $basis = null;
            if (array('none') === $tokens) {
                $grow = '0';
                $shrink = '0';
                $basis = 'auto';
            } elseif (array('auto') === $tokens) {
                $grow = '1';
                $shrink = '1';
                $basis = 'auto';
            } elseif (isset($tokens[0]) && 1 === preg_match('/^[0-9.]+$/', $tokens[0])) {
                $grow = $tokens[0];
                $rest = array_slice($tokens, 1);
                if (isset($rest[0]) && 1 === preg_match('/^[0-9.]+$/', $rest[0])) {
                    $shrink = array_shift($rest);
                }
                $basis = array() === $rest ? '0%' : implode(' ', $rest);
            }
            if (null !== $grow) {
                $list['flex-grow'] = $grow;
                $list['flex-basis'] = $basis;
                if (null !== $shrink) {
                    $declarations['flex-shrink'] = $shrink;
                }
            }
            unset($declarations['flex']);
        }
        foreach (array('flex-grow', 'flex-basis') as $property) {
            if (isset($declarations[$property])) {
                $list[$property] = $declarations[$property];
                unset($declarations[$property]);
            }
        }

        return array($declarations, $list);
    }
}
