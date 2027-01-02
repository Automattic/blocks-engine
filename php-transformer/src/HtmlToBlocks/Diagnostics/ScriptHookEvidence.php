<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeScriptEvidenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use SplObjectStorage;

/** A side table, never an attribute on the DOM that CSS and converters inspect. */
final class ScriptHookEvidence
{
    private const MAX_ELEMENTS = 2048;

    /** @var SplObjectStorage<DOMElement, int> */
    private SplObjectStorage $elements;
    /** @var list<array<string,mixed>> */
    private array $rows = array();
    private int $blockOrdinal = 0;
    /** @var SplObjectStorage<DOMElement, array<string,mixed>> */
    private SplObjectStorage $owners;
    /** @var SplObjectStorage<DOMElement, DOMElement> */
    private SplObjectStorage $inlineParents;

    /** @var SplObjectStorage<DOMElement, true> */
    private SplObjectStorage $addressed;

    public function __construct(DOMElement $body, string $script, string $css = '', private readonly bool $preserveDialogContent = false)
    {
        $this->elements = new SplObjectStorage();
        $this->owners = new SplObjectStorage();
        $this->inlineParents = new SplObjectStorage();
        $analyzer = new RuntimeScriptEvidenceAnalyzer();
        ['names' => $names, 'tags' => $tags, 'dataset' => $dataset] = $analyzer->hookVocabulary($script);
        $root = $body->ownerDocument?->documentElement ?? $body;
        $elements = array_merge(array($root), SourceDom::descendantElements($root));
        $this->addressed = self::addressedElements($elements, $analyzer->hookLookups($script));
        $styleAttributes = self::styleAttributes($css);
        $scoped = new SplObjectStorage();
        $templates = new SplObjectStorage();
        foreach ($elements as $element) {
            $tag = strtolower($element->tagName);
            $id = $element->getAttribute('id');
            $classes = SourceDom::classNames($element);
            $target = isset($names[$id]) || $this->addressed->contains($element);
            foreach ($classes as $class) $target = $target || isset($names[$class]);
            $attributes = $selected = array();
            foreach ($element->attributes as $attribute) {
                $name = $attribute->nodeName;
                if ($element !== $body && isset($styleAttributes[$name])) $selected[$name] = true;
                if (str_starts_with($name, 'data-')) {
                    $property = preg_replace_callback('/-([a-z])/', static fn(array $part): string => strtoupper($part[1]), substr($name, 5));
                    $target = $target || isset($names[$name]) || isset($dataset[$property]);
                } elseif (!str_starts_with($name, 'aria-') && !in_array($name, array('role', 'hidden', 'open', 'type', 'value', 'name'), true)) {
                    continue;
                }
                if (count($attributes) < 48) $attributes[$name] = mb_strcut($attribute->nodeValue ?? '', 0, 512, 'UTF-8');
            }
            $parent = $element->parentNode;
            $inTemplate = 'template' === $tag || ($parent instanceof DOMElement && $templates->contains($parent));
            if ($inTemplate) $templates->attach($element);
            $inside = $parent instanceof DOMElement && $scoped->contains($parent);
            if ($inside || $target) $scoped->attach($element);
            $scriptTarget = $target || ($inside && isset($tags[$tag]));
            if (!$scriptTarget && array() === $selected) continue;
            if (count($this->rows) >= self::MAX_ELEMENTS && !$this->addressed->contains($element)) continue;
            if (!$scriptTarget) $attributes = array_intersect_key($attributes, $selected);
            $text = self::text($element->textContent);
            $container = RichTextInlineTags::isAllowed($tag) && $parent instanceof DOMElement ? self::textContainer($parent) : null;
            if (null !== $container) $this->inlineParents[$element] = $container;
            // Resting state is not evidence of removal. Only use the dialog
            // reason for the shell itself if projection finds no carrier.
            $reason = match (true) {
                $inTemplate => 'template',
                'dialog' === $tag && !$element->hasAttribute('open') => 'closed_dialog',
                '' === $text && !$this->addressed->contains($element) && self::isLiveRegion($element) => 'inert_live_region_scaffolding',
                null !== $container => 'flattened_inline_text',
                default => 'no_retained_element',
            };
            $this->elements[$element] = count($this->rows);
            $row = array('tag' => $tag, 'id' => mb_strcut($id, 0, 512, 'UTF-8'), 'classes' => array_slice($classes, 0, 48), 'attributes' => $attributes, 'text' => $text, 'reason' => $reason);
            if (!$scriptTarget) $row['stylesheet_only'] = true;
            if ($this->addressed->contains($element) && !$inTemplate) {
                if ('svg' === $tag) {
                    $row['svg'] = array();
                    foreach (array('viewBox', 'preserveAspectRatio', 'width', 'height') as $name) {
                        foreach ($element->attributes as $attribute) {
                            if (0 === strcasecmp($name, $attribute->nodeName)) $row['svg'][$name] = mb_strcut($attribute->nodeValue ?? '', 0, 512, 'UTF-8');
                        }
                    }
                }
                if ('no_retained_element' === $reason && self::isStandaloneField($element)) $row['reason'] = 'unsupported_field';
            }
            $this->rows[] = $row;
        }
    }

    /** @return array<string,true> */
    private static function styleAttributes(string $css): array
    {
        $names = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector) use (&$names): void {
            // Read attribute tests even in a functional pseudo or an unmatched
            // state. The name, not the captured value, makes a node addressable.
            preg_match_all('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|\/\*.*?\*\/|\[\s*((?:data-|aria-)[\w-]+|hidden|open)(?=\s|[~|^$*=\]])/is', $selector, $matches);
            foreach ($matches[1] as $name) if ('' !== $name) $names[strtolower($name)] = true;
        });
        return $names;
    }

    /** @param list<DOMElement> $elements @param list<array{string,string,string}> $lookups @return SplObjectStorage<DOMElement,true> */
    private static function addressedElements(array $elements, array $lookups): SplObjectStorage
    {
        $addressed = new SplObjectStorage();
        $matches = array();
        $collect = static function (string $selector) use ($elements, &$matches): SplObjectStorage {
            if (isset($matches[$selector])) return $matches[$selector];
            $found = new SplObjectStorage();
            $parsed = array();
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                $rule = CssSelectorMatcher::parse($arm);
                if (!$rule['supported'] || null !== $rule['pseudo_state_suffix_span']) return $matches[$selector] = $found;
                $parsed[] = $rule;
            }
            foreach ($parsed as $rule) {
                foreach (CssSelectorMatcher::filterMatching($elements, $rule) as $element) $found[$element] = true;
            }
            return $matches[$selector] = $found;
        };
        foreach ($lookups as [$selector, $root, $method]) {
            $found = $collect($selector);
            if ('' === $root) {
                $addressed->addAll($found);
                continue;
            }
            $scope = $collect($root);
            if ('matches' === $method) {
                foreach ($scope as $element) if ($found->contains($element)) $addressed[$element] = true;
            } elseif ('closest' === $method) {
                foreach ($scope as $element) {
                    for ($ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                        if (!$found->contains($ancestor)) continue;
                        $addressed[$ancestor] = true;
                        break;
                    }
                }
            } else {
                foreach ($found as $element) {
                    for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                        if (!$scope->contains($ancestor)) continue;
                        $addressed[$element] = true;
                        break;
                    }
                }
            }
        }
        return $addressed;
    }

    public static function isLiveRegion(DOMElement $element): bool
    {
        return $element->hasAttribute('aria-live') || in_array(SourceDom::role($element), array('status', 'alert', 'log'), true);
    }

    public function inlineSlot(DOMElement $element): ?int
    {
        return in_array(strtolower($element->tagName), array('span', 'strong'), true) && $this->retains($element)
            ? $this->elements[$element] : null;
    }

    public static function isStandaloneField(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('input', 'select', 'textarea', 'output'), true)
            && null === SourceDom::ancestorElement($element, 'form') && !$element->hasAttribute('form');
    }

    public function retains(DOMElement $element): bool
    {
        if (!$this->addressed->contains($element) || !$this->elements->contains($element)) return false;
        return 'template' !== $this->rows[$this->elements[$element]]['reason']
            && (!$this->preserveDialogContent || null === SourceDom::ancestorElement($element, 'dialog'));
    }

    private static function textContainer(DOMElement $parent): ?DOMElement
    {
        do {
            $tag = strtolower($parent->tagName);
            if (in_array($tag, array('p', 'button', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'td', 'th', 'label'), true)) return $parent;
            if (!RichTextInlineTags::isAllowed($tag)) return null;
            $parent = $parent->parentNode;
        } while ($parent instanceof DOMElement);
        return null;
    }

    /** @return array<int,array<string,mixed>> */
    public function inlineOwners(): array
    {
        $owners = array();
        foreach ($this->inlineParents as $inline) {
            $parent = $this->inlineParents[$inline];
            if (isset($this->owners[$parent])) $owners[$this->elements[$inline]] = $this->owners[$parent];
        }
        return $owners;
    }

    public static function text(string $text): string
    {
        return mb_strcut(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 0, 512, 'UTF-8');
    }

    /** @param list<string> $superseded @return list<array<string,mixed>> */
    public function rows(array $superseded): array
    {
        $rows = $this->rows;
        $selectors = array_fill_keys($superseded, true);
        foreach ($this->elements as $element) {
            if (!in_array(strtolower($element->tagName), array('button', 'a', 'input'), true)) continue;
            if ('template' === $rows[$this->elements[$element]]['reason']) continue;
            $id = $element->getAttribute('id');
            if (isset($selectors['#' . $id]) || array_intersect_key($selectors, array_fill_keys(array_map(static fn(string $class): string => '.' . $class, SourceDom::classNames($element)), true))) {
                $rows[$this->elements[$element]]['reason'] = 'superseded_navigation_toggle';
            }
        }
        return $rows;
    }

    /** @param array<int,array<string,mixed>> $blocks @param array<int,array<string,mixed>> $anchors */
    public function collect(array $blocks, TransformationProvenanceState $provenance, array &$anchors): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            $attributes = $block['attrs'] ?? array();
            $ordinal = ++$this->blockOrdinal;
            foreach ($block['_source_provenance_ids'] ?? array($block['_source_provenance_id'] ?? null) as $id) {
                $element = is_int($id) ? $provenance->sourceElement($id) : null;
                if (!$element instanceof DOMElement) continue;
                $anchor = array(
                    'name' => $name,
                    'ordinal' => $ordinal,
                    'anchor' => (string) ($attributes['anchor'] ?? ''),
                    'classes' => array_values(array_filter(SourceDom::tokens((string) ($attributes['className'] ?? '')))),
                    'text' => self::text(html_entity_decode(strip_tags(implode('', array_filter($block['innerContent'] ?? array(), 'is_string'))), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                );
                if (self::textContainer($element) === $element && (!isset($this->owners[$element]) || 'core/button' === $name)) {
                    $this->owners[$element] = $anchor + array('tag' => strtolower($element->tagName));
                }
                if ($this->elements->contains($element)) {
                    $index = $this->elements[$element];
                    if (!isset($anchors[$index]) || !empty($anchors[$index]['folded']) || 'core/button' === $name) $anchors[$index] = $anchor;
                }
                // A single-child wrapper may be folded without a separate provenance ID.
                for ($parent = $element->parentNode; $parent instanceof DOMElement && 1 === $parent->childElementCount; $parent = $parent->parentNode) {
                    if ($this->elements->contains($parent) && self::text($parent->textContent) === self::text($element->textContent)) {
                        $index = $this->elements[$parent];
                        if (!isset($anchors[$index]) || (!empty($anchors[$index]['folded']) && 'core/button' === $name)) $anchors[$index] = $anchor + array('folded' => true);
                    }
                }
            }
            $this->collect($block['innerBlocks'] ?? array(), $provenance, $anchors);
        }
    }
}
