<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** An element snapshot for matching many rule subjects against the same DOM. */
final class CssElementCandidateIndex
{
    /** @var array<string, list<DOMElement>> */
    private array $ids = array();
    /** @var array<string, list<DOMElement>> */
    private array $classes = array();
    /** @var array<string, list<DOMElement>> */
    private array $tags = array();
    /** @var list<DOMElement> */
    private array $elements = array();
    /** @var array<int, int> */
    private array $order = array();

    public readonly CssSelectorMatchCache $cache;

    /** @param iterable<DOMElement> $elements */
    public function __construct(iterable $elements)
    {
        $this->cache = $cache = new CssSelectorMatchCache();
        foreach ($elements as $element) {
            $key = spl_object_id($element);
            if (isset($this->order[$key])) continue;
            $this->order[$key] = count($this->elements);
            $this->elements[] = $element;
            // The snapshot retains each wrapper. Avoid deriving sibling-based
            // DOM paths while walking a wide document to build its index.
            $cache->bindElementKey($element, 'candidate:' . $key);
            $this->tags[strtolower($element->tagName)][] = $element;
            $id = $cache->attribute($element, 'id');
            if (null !== $id) $this->ids[$id][] = $element;
            foreach (array_unique($cache->classTokens($element)) as $class) {
                $this->classes[$class][] = $element;
                $anchor = EngineMarker::editorAnchorId($class);
                if (null !== $anchor && $anchor !== $id) $this->ids[$anchor][] = $element;
            }
        }
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function candidates(array $parsed): array
    {
        return $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array())) ?? $this->elements;
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function matching(array $parsed, bool $accountForPseudoStateSuffix = false): array
    {
        return CssSelectorMatcher::filterMatching($this->candidates($parsed), $parsed, $accountForPseudoStateSuffix, $this->cache);
    }

    /** @param array<string, mixed> $compound @return list<DOMElement>|null */
    private function compoundCandidates(array $compound): ?array
    {
        $buckets = array();
        foreach ($compound['ids'] ?? array() as $id) $buckets[] = $this->ids[$id] ?? array();
        foreach ($compound['classes'] ?? array() as $class) $buckets[] = $this->classes[$class] ?? array();
        if (is_string($compound['type'] ?? null) && '' !== $compound['type']) $buckets[] = $this->tags[strtolower($compound['type'])] ?? array();
        $smallest = null;
        foreach ($buckets as $bucket) {
            if (null === $smallest || count($bucket) < count($smallest)) $smallest = $bucket;
        }
        if (null !== $smallest) return $smallest;

        // Bare-class :is()/:where() lists are also safe to narrow. A
        // complex alternative can exhaust the matcher's step budget even
        // on a nonmatch, so leave those lists to the full matcher.
        $positions = $compound['any'][0]['classPositions'] ?? null;
        if (null === $positions || array() !== ($compound['not'] ?? array())) return null;
        $union = array();
        foreach (array_keys($positions) as $class) {
            foreach ($this->classes[$class] ?? array() as $element) $union[$this->order[spl_object_id($element)]] = $element;
        }
        ksort($union);
        return array_values($union);
    }
}
