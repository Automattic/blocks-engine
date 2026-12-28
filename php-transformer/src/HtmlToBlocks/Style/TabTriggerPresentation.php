<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

/**
 * The source tab triggers' look, restated for core/tab-list.
 *
 * core/tab-list saves bare `<button role="tab">` elements, so the source
 * trigger classes are dropped and every author rule addressing them is left
 * with nothing to match. The look is carried as CSS keyed on a class the tab
 * list carries: the unselected trigger's paint on every button and only the
 * selected trigger's differences on the selected one. The unselected text
 * colour is the block's own: core/tab-list saves its text colour on every
 * button, so its colour control edits the tabs.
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

    /** Properties a source hides a panel with, and the value that shows it. */
    private const HIDING_PROPERTIES = array(
        'display' => 'block',
        'visibility' => 'visible',
        'opacity' => '1',
    );

    private static ?DOMElement $bareTabButton = null;

    public function __construct(
        private readonly ElementPresentationResolver $presentation,
        private readonly HtmlTransformerSession $session,
        private readonly AuthorViewportDeclarations $authorViewport
    ) {
    }

    /**
     * Registers the trigger look plus `$listRule` (declarations for the tab
     * list itself, and `$conditionalWrap` its per-query `flex-wrap`) and
     * returns `$attributes`, the tab list's, with the class and the text
     * colour that carry the look.
     *
     * `$restingIndex` names the trigger of the member visible at rest, for a
     * source that marks selection only with classes; null when the triggers
     * do not map one to one onto the members.
     *
     * @param list<DOMElement> $triggers
     * @param array<string, string> $listRule
     * @param array<string, string> $conditionalWrap
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function withLook(array $attributes, array $triggers, ?int $restingIndex, array $listRule = array(), array $conditionalWrap = array()): array
    {
        if (array() === $triggers) {
            return $attributes;
        }
        if (null !== $restingIndex) {
            $entrances = array_map($this->entranceAttributes(...), $triggers);
            if (array() !== array_filter($entrances)) {
                $attributes['metadata'][RenderMetadataVocabulary::TAB_ATTRIBUTES] = $entrances;
            }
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
        $declarations = $this->withoutElementRuleRestatements($base, $declarations);
        $declarations = self::withoutUndrawnBorderPaint($declarations, $activeDeclarations);
        $width = $this->cellWidth($base);
        if ('' !== $width) {
            $declarations['width'] = $width;
        }
        $declarations = self::withBoxShorthands($declarations);
        $activeDeclarations = self::withBoxShorthands($activeDeclarations);
        // core/tab-list sets `flex-grow` and `flex-basis` on its buttons to
        // `inherit !important`, so a source trigger that stretches (flex: 1) can
        // only do so through the tab list element itself.
        [$declarations, $listFlex] = $this->splitInheritedFlex($declarations);
        $listRule = array_merge($listRule, $listFlex);
        if (isset($declarations['color']) && ! CssValueInspector::isImportant($declarations['color'])) {
            $attributes['style'] = array_replace_recursive(ArrayField::array($attributes, 'style'), array('color' => array('text' => $declarations['color'])));
            unset($declarations['color']);
            // The colour is inline on every button, the selected one too.
            if (isset($activeDeclarations['color']) && ! CssValueInspector::isImportant($activeDeclarations['color'])) {
                $activeDeclarations['color'] .= ' !important';
            }
        }
        if (array() === $listRule && array() === $declarations && array() === $activeDeclarations) {
            return $attributes;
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
        $attributes['className'] = trim((string) ($attributes['className'] ?? '') . ' ' . $className);

        return $attributes;
    }

    /**
     * The look of a tablist's own triggers, {@see withLook()}, with the row's
     * wrapping. Core's tab list is a wrapping flex row, so a source row that is
     * flex at some width must bring its own `flex-wrap`. A row that is a block
     * at another width wraps its triggers as text there, as core's does.
     *
     * @param array<string, mixed> $attributes
     * @param list<DOMElement> $triggers
     * @return array<string, mixed>
     */
    public function withTabListLook(array $attributes, array $triggers, int $activeIndex, DOMElement $row): array
    {
        $declarations = $this->presentation->presentationDeclarations($row);
        $display = $this->presentation->conditionalStyle()->declaredPresentation($row, 'display');
        $values = array_map(CssValueInspector::comparable(...), array_merge(
            array('' !== $display->base() ? $display->base() : (string) ($declarations['display'] ?? '')),
            array_values($display->conditional())
        ));
        $flex = array_filter($values, static fn (string $value): bool => str_contains($value, 'flex'));
        if (array() === $flex || array() !== array_filter($values, static fn (string $value): bool => 1 !== preg_match('/flex|grid|^none$/', $value))) {
            return $this->withLook($attributes, $triggers, $activeIndex);
        }
        [$wrap, $conditionalWrap] = $this->rowFlexWrap($row, $declarations);

        return $this->withLook($attributes, $triggers, $activeIndex, array('flex-wrap' => $wrap), $conditionalWrap);
    }

    /**
     * The source row's `flex-wrap`: its resting value plus every viewport
     * query that changes it. An inline declaration wins over all of them.
     *
     * @param array<string, string> $rowDeclarations
     * @return array{0: string, 1: array<string, string>}
     */
    public function rowFlexWrap(DOMElement $row, array $rowDeclarations): array
    {
        if (array() !== CssRuleAnalyzer::declarations(SourceDom::attr($row, 'style'), array('flex-wrap', 'flex-flow'))) {
            return array($this->wrapToken((string) ($rowDeclarations['flex-wrap'] ?? ''), (string) ($rowDeclarations['flex-flow'] ?? '')), array());
        }
        $wrap = $this->presentation->conditionalStyle()->declaredPresentation($row, 'flex-wrap');
        $flow = $this->presentation->conditionalStyle()->declaredPresentation($row, 'flex-flow');
        if ($wrap->isEmpty() && $flow->isEmpty()) {
            $base = $this->wrapToken((string) ($rowDeclarations['flex-wrap'] ?? ''), (string) ($rowDeclarations['flex-flow'] ?? ''));
        } else {
            $base = $this->wrapToken($wrap->base(), $flow->base());
        }
        $conditional = array();
        foreach ($flow->conditional() as $condition => $value) {
            $conditional[$condition] = $this->wrapToken('', $value);
        }
        foreach ($wrap->conditional() as $condition => $value) {
            $conditional[$condition] = $this->wrapToken($value, '');
        }
        $conditional = array_filter(
            $conditional,
            static fn (string $value, string $condition): bool => 1 === preg_match('/^@(?:media|supports|container)\b[^;<>}]*$/i', $condition),
            ARRAY_FILTER_USE_BOTH
        );

        return array($base, $conditional);
    }

    /** Resolve `flex-wrap` (or the `flex-flow` shorthand) to its keyword; unset is `nowrap`. */
    private function wrapToken(string $wrap, string $flow): string
    {
        foreach (array($wrap, $flow) as $value) {
            foreach (preg_split('/\s+/', CssValueInspector::comparable($value)) ?: array() as $token) {
                if (in_array($token, array('nowrap', 'wrap', 'wrap-reverse'), true)) {
                    return $token;
                }
            }
        }

        return 'nowrap';
    }

    /**
     * Class for a panel whose own rules hide it at rest.
     *
     * core/tab-panel hides the unselected panels with the `hidden` attribute.
     * A source that hides them by class (`.pane{display:none}`) would keep a
     * panel hidden after it is selected, so while the attribute is absent the
     * panel takes the values the source gives its shown panel, at every
     * viewport query that changes them.
     */
    public function shownPanelClass(DOMElement $panel, DOMElement $shown): string
    {
        $style = $this->presentation->conditionalStyle();
        $base = array();
        $conditional = array();
        foreach (self::HIDING_PROPERTIES as $property => $initial) {
            $rest = $style->declaredPresentation($panel, $property);
            $hides = static fn (string $value): bool => match ($property) {
                'display' => 'none' === CssValueInspector::comparable($value),
                'visibility' => in_array(CssValueInspector::comparable($value), array('hidden', 'collapse'), true),
                default => is_numeric(CssValueInspector::comparable($value)) && 0.0 === (float) CssValueInspector::comparable($value),
            };
            if (array() === array_filter(array_merge(array($rest->base()), array_values($rest->conditional())), $hides)) {
                continue;
            }
            $declared = $style->declaredPresentation($shown, $property);
            $base[$property] = '' !== $declared->base() ? $declared->base() : $initial;
            foreach ($declared->conditional() as $condition => $value) {
                $conditional[$condition][$property] = $value;
            }
        }
        $base = self::safeDeclarations($base);
        if (array() === $base) {
            return '';
        }
        $body = static fn (array $rules): string => implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($rules), $rules));
        $className = 'blocks-engine-tab-panel-' . substr(md5($body($base) . '|' . serialize($conditional)), 0, 10);
        $selector = '.wp-block-tab-panel.' . $className . ':not([hidden])';
        $css = array($selector . '{' . $body($base) . '}');
        foreach ($conditional as $condition => $rules) {
            $rules = self::safeDeclarations($rules);
            if (array() !== $rules) {
                $css[] = $condition . '{' . $selector . '{' . $body($rules) . '}' . str_repeat('}', substr_count($condition, '{') + 1);
            }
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

    /**
     * Declarations the bare core buttons already get from the author's own
     * element rules (`button{…}`, `[type=button]{…}`), which still match them
     * and beat core's zero-specificity button reset. A property is dropped
     * only when every matching rule that sets it agrees on the value.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function withoutElementRuleRestatements(DOMElement $trigger, array $declarations): array
    {
        $inline = SourceDeclarations::inline($trigger);
        $seen = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($trigger, 'static') as $rule) {
            $bare = self::matchesBareTabButton((string) ($rule['selector'] ?? ''));
            foreach ((array) ($rule['declarations'] ?? array()) as $property => $value) {
                $property = strtolower((string) $property);
                $seen[$property]['values'][CssValueInspector::comparable(trim((string) $value))] = true;
                $seen[$property]['bare'] = ($seen[$property]['bare'] ?? false) || $bare;
            }
        }
        foreach ($declarations as $property => $value) {
            $rules = $seen[$property] ?? null;
            if (null !== $rules && $rules['bare'] && ! isset($inline[$property])
                && array(CssValueInspector::comparable($value)) === array_map('strval', array_keys($rules['values']))) {
                unset($declarations[$property]);
            }
        }

        return $declarations;
    }

    /**
     * Does one arm of `$selector` match core's saved `<button type="button"
     * role="tab">` on its own, whatever its ancestors, and outrank core's
     * zero-specificity button reset?
     */
    private static function matchesBareTabButton(string $selector): bool
    {
        if (null === self::$bareTabButton) {
            $document = new \DOMDocument();
            self::$bareTabButton = $document->createElement('button');
            self::$bareTabButton->setAttribute('type', 'button');
            self::$bareTabButton->setAttribute('role', 'tab');
            $document->appendChild(self::$bareTabButton);
        }
        foreach (CssValueSplitter::splitTopLevel($selector, array(',')) as $arm) {
            $parsed = CssSelectorMatcher::parse(trim($arm));
            if (CssSelectorMatcher::dependsOnlyOnSubject($parsed)
                && CssSelectorMatcher::specificity($parsed) > 0
                && CssSelectorMatcher::matches(self::$bareTabButton, $parsed)['matches']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Border style and color paint nothing while every carried border width
     * is zero, on the unselected and the selected button alike.
     *
     * @param array<string, string> $declarations
     * @param array<string, string> $activeDeclarations
     * @return array<string, string>
     */
    private static function withoutUndrawnBorderPaint(array $declarations, array $activeDeclarations): array
    {
        $side = '(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?';
        $widths = array();
        foreach (array($declarations, $activeDeclarations) as $rule) {
            foreach ($rule as $property => $value) {
                if (1 === preg_match('/^border' . $side . '$/', $property)) {
                    return $declarations;
                }
                if (1 === preg_match('/^border' . $side . '-width$/', $property)) {
                    $widths[] = $value;
                }
            }
        }
        if (! isset($declarations['border-width'])) {
            return $declarations;
        }
        foreach ($widths as $width) {
            foreach (CssValueSplitter::splitTopLevelWhitespace(trim($width)) as $token) {
                if (1 !== preg_match('/^0(?:\.0+)?(?:[a-z]+)?$/i', $token)) {
                    return $declarations;
                }
            }
        }

        return array_filter(
            $declarations,
            static fn (string $property): bool => 1 !== preg_match('/^border' . $side . '-(?:style|color)$/', $property),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Four single-token padding or margin sides restated as their shorthand.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function withBoxShorthands(array $declarations): array
    {
        foreach (array('padding', 'margin') as $box) {
            $sides = array();
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $value = $declarations[$box . '-' . $side] ?? '';
                if ('' === $value || 1 !== count(CssValueSplitter::splitTopLevelWhitespace($value))) {
                    continue 2;
                }
                $sides[] = $value;
            }
            if (isset($declarations[$box])) {
                continue;
            }
            [$top, $right, $bottom, $left] = $sides;
            $shorthand = $right !== $left ? "{$top} {$right} {$bottom} {$left}"
                : ($top !== $bottom ? "{$top} {$right} {$bottom}" : ($top !== $right ? "{$top} {$right}" : $top));
            $compacted = array();
            foreach ($declarations as $property => $value) {
                if (in_array($property, array($box . '-top', $box . '-right', $box . '-bottom', $box . '-left'), true)) {
                    $compacted[$box] ??= $shorthand;
                    continue;
                }
                $compacted[$property] = $value;
            }
            $declarations = $compacted;
        }

        return $declarations;
    }

    /**
     * The width a trigger takes as an item of its source tab list. core sizes
     * its tab buttons `max-content`; a source grid item stretches to its cell
     * unless the author sized or aligned it.
     */
    private function cellWidth(DOMElement $trigger): string
    {
        $authored = trim((string) ($this->presentation->authorStructuralDeclarations($trigger)['width'] ?? ''));
        if ('' !== $authored) {
            return CssValueInspector::carriableDeclarationValue($authored);
        }
        $list = $trigger->parentNode;
        if (! $list instanceof DOMElement) {
            return '';
        }
        $listDeclarations = $this->presentation->structuralPresentationDeclarations($list);
        $itemDeclarations = $this->presentation->structuralPresentationDeclarations($trigger);
        $stretches = static fn (string $value, array $stretching): bool => in_array(CssValueInspector::comparable($value), $stretching, true);
        if (! in_array(CssValueInspector::declared($listDeclarations, 'display'), array('grid', 'inline-grid'), true)
            || ! $stretches((string) ($listDeclarations['justify-items'] ?? ''), array('', 'normal', 'stretch', 'legacy'))
            || ! $stretches((string) ($itemDeclarations['justify-self'] ?? ''), array('', 'auto', 'normal', 'stretch'))) {
            return '';
        }

        return 'auto';
    }

    /**
     * The trigger's captured viewport entrance, for the bare button core saves
     * in its place. The poses the capture replays (class tokens, attributes)
     * select author rules that no longer match there, so they are restated as
     * the declarations they change. The button rests in the tab list's own
     * look, so the after pose only names the transition that leads to it.
     *
     * @return array<string, string>
     */
    private function entranceAttributes(DOMElement $trigger): array
    {
        $entrance = json_decode(SourceDom::attr($trigger, CaptureEvidence::VIEWPORT_ENTRANCE), true);
        // A keyframe entrance is bound to the animation its own rules declare.
        if (! is_array($entrance) || ! is_array($entrance['attributes'] ?? null) || isset($entrance['cssAnimations'])) {
            return array();
        }
        $before = $this->poseDeclarations($trigger, $entrance['attributes'], 'before');
        $after = $this->poseDeclarations($trigger, $entrance['attributes'], 'after');
        $pending = array_diff_assoc($before, $after);
        if (array() === $pending) {
            return array();
        }
        $transition = array_filter($after, static fn (string $property): bool => str_starts_with($property, 'transition'), ARRAY_FILTER_USE_KEY);
        $style = static fn (array $declarations): string => implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declarations), $declarations));
        $entrance['attributes'] = array('style' => array('before' => $style($pending), 'after' => $style($transition)));

        return array(CaptureEvidence::VIEWPORT_ENTRANCE => json_encode($entrance, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Everything the author declares on the trigger in one pose of its entrance.
     *
     * @param array<string, mixed> $poses
     * @return array<string, string>
     */
    private function poseDeclarations(DOMElement $trigger, array $poses, string $pose): array
    {
        $posed = $trigger->cloneNode(true);
        $parent = $trigger->parentNode;
        if (! $posed instanceof DOMElement || ! $parent instanceof \DOMNode) {
            return array();
        }
        foreach ($poses as $name => $values) {
            $value = is_array($values) ? $values[$pose] ?? null : null;
            if (is_string($value)) {
                $posed->setAttribute((string) $name, $value);
            } else {
                $posed->removeAttribute((string) $name);
            }
        }
        // Matching reads ancestors and siblings, so the pose stands in the source tree.
        $parent->replaceChild($posed, $trigger);
        try {
            $properties = array_keys($this->presentation->conditionalStyle()->authorDeclaredValuesAtAnyViewport($posed, null));

            return self::safeDeclarations($this->authorViewport->reference($posed, $properties));
        } finally {
            $parent->replaceChild($trigger, $posed);
        }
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
