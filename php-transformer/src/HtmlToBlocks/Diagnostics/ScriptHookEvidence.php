<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeScriptEvidenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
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

    public function __construct(DOMElement $body, string $script)
    {
        $this->elements = new SplObjectStorage();
        $this->owners = new SplObjectStorage();
        $this->inlineParents = new SplObjectStorage();
        ['names' => $names, 'tags' => $tags, 'dataset' => $dataset] = (new RuntimeScriptEvidenceAnalyzer())->hookVocabulary($script);
        $scoped = new SplObjectStorage();
        $templates = new SplObjectStorage();
        foreach (array_merge(array($body), SourceDom::descendantElements($body)) as $element) {
            $tag = strtolower($element->tagName);
            $id = $element->getAttribute('id');
            $classes = SourceDom::classNames($element);
            $target = isset($names[$id]);
            foreach ($classes as $class) $target = $target || isset($names[$class]);
            $attributes = array();
            foreach ($element->attributes as $attribute) {
                $name = $attribute->nodeName;
                if (str_starts_with($name, 'data-')) {
                    $property = preg_replace_callback('/-([a-z])/', static fn(array $part): string => strtoupper($part[1]), substr($name, 5));
                    $target = $target || isset($names[$name]) || isset($dataset[$property]);
                } elseif (!str_starts_with($name, 'aria-') && !in_array($name, array('role', 'hidden', 'type', 'value', 'name'), true)) {
                    continue;
                }
                if (count($attributes) < 48) $attributes[$name] = mb_strcut($attribute->nodeValue ?? '', 0, 512, 'UTF-8');
            }
            $parent = $element->parentNode;
            $inTemplate = 'template' === $tag || ($parent instanceof DOMElement && $templates->contains($parent));
            if ($inTemplate) $templates->attach($element);
            $inside = $parent instanceof DOMElement && $scoped->contains($parent);
            if ($inside || $target) $scoped->attach($element);
            if (!$target && !($inside && isset($tags[$tag]))) continue;
            $text = self::text($element->textContent);
            $container = RichTextInlineTags::isAllowed($tag) && $parent instanceof DOMElement ? self::textContainer($parent) : null;
            if (null !== $container) $this->inlineParents[$element] = $container;
            // Resting state is not evidence of removal. Only use the dialog
            // reason for the shell itself if projection finds no carrier.
            $reason = match (true) {
                $inTemplate => 'template',
                'dialog' === $tag && !$element->hasAttribute('open') => 'closed_dialog',
                '' === $text && ($element->hasAttribute('aria-live') || in_array($attributes['role'] ?? '', array('status', 'alert', 'log'), true)) => 'inert_live_region_scaffolding',
                null !== $container => 'flattened_inline_text',
                default => 'no_retained_element',
            };
            $this->elements[$element] = count($this->rows);
            $this->rows[] = array('tag' => $tag, 'id' => mb_strcut($id, 0, 512, 'UTF-8'), 'classes' => array_slice($classes, 0, 48), 'attributes' => $attributes, 'text' => $text, 'reason' => $reason);
            if (count($this->rows) >= self::MAX_ELEMENTS) break;
        }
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
