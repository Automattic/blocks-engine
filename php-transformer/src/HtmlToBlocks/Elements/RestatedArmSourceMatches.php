<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Whether a compound arm restated for one folded wrapper matches anything in
 * the rest of the source document ({@see RestatedWrapperFold}).
 *
 * Peer wrappers share their classes, so every fold asks this of the same
 * document, often of the same arm. The document is read once into a
 * pre-order index of elements and the class and id tokens they carry, each
 * arm is checked only against elements that carry its rarest token or sit
 * below one that does, and an element checked for an arm is never checked
 * for it again.
 *
 * The index holds for one revision of the selector match cache, as the
 * cached matches do, and is rebuilt when elements entered or left the
 * document outside the wrapper asked about.
 */
final class RestatedArmSourceMatches
{
    /** Element and arm pairs handed to the matcher. */
    public int $checks = 0;

    /** Times the document was read into the index. */
    public int $indexBuilds = 0;

    private ?DOMDocument $document = null;
    private int $revision = -1;

    /** @var list<DOMElement> Every element, in document order. Retained, so an object id names one element. */
    private array $elements = array();

    /** @var array<int, int> Object id of an element to its position. */
    private array $positions = array();

    /** @var list<int> Per position, the elements in that subtree, itself included. */
    private array $sizes = array();

    /** @var array<string, array<int, true>> Positions carrying each `.class` and `#id`. */
    private array $holders = array();

    /** @var array<string, int> Per token, the sizes of its holders' subtrees, summed. */
    private array $holderSizes = array();

    /** @var array<string, array{pending: list<array{0: int, 1: int}>, matched: list<int>}> Per arm, the position ranges not checked yet and the positions it matches. */
    private array $arms = array();

    public function __construct(private readonly CssSelectorMatchCache $cache)
    {
    }

    /**
     * Whether `$arm` matches an element outside `$wrapper` that carries one
     * of `$tokens` or sits below an element that does. True as well when
     * those elements number more than `$budget`, counted once per token
     * holder above them.
     *
     * @param array<string, mixed> $parsed The arm's supported parse.
     * @param list<string> $tokens `.class` and `#id` tokens.
     */
    public function matchesOutside(DOMElement $wrapper, string $arm, array $parsed, array $tokens, int $budget): bool
    {
        $document = $wrapper->ownerDocument;
        if (! $document instanceof DOMDocument) return true;
        $this->index($document, $wrapper);
        $from = $this->positions[spl_object_id($wrapper)] ?? 0;
        $until = isset($this->positions[spl_object_id($wrapper)]) ? $from + $this->sizes[$from] : 0;
        if ($this->heldOutside($tokens, $from, $until, $budget) > $budget) return true;

        $scan = $this->arms[$arm] ?? array('pending' => $this->ranges($parsed), 'matched' => array());
        foreach ($scan['matched'] as $position) {
            if (($position < $from || $position >= $until) && $this->isHeld($position, $tokens)) return true;
        }
        $found = false;
        $pending = array();
        foreach ($scan['pending'] as [$start, $end]) {
            // The wrapper's own subtree waits for a fold elsewhere to ask.
            $skipFrom = max($start, min($from, $end));
            $skipUntil = min($end, max($until, $skipFrom));
            if ($skipFrom < $skipUntil) $pending[] = array($skipFrom, $skipUntil);
            foreach (array(array($start, $skipFrom), array($skipUntil, $end)) as [$first, $last]) {
                for ($position = $first; $position < $last && ! $found; ++$position) {
                    ++$this->checks;
                    if (! $this->cache->matches($this->elements[$position], $arm, $parsed, true)['matches']) continue;
                    $scan['matched'][] = $position;
                    $found = $this->isHeld($position, $tokens);
                }
                if ($found && $first < $last && $position < $last) $pending[] = array($position, $last);
            }
        }
        $scan['pending'] = $pending;
        $this->arms[$arm] = $scan;
        return $found;
    }

    private function index(DOMDocument $document, DOMElement $wrapper): void
    {
        $position = $this->positions[spl_object_id($wrapper)] ?? null;
        if ($document === $this->document && $this->revision === $this->cache->revision()) {
            // Folds already applied inside the wrapper may have detached elements there.
            $outside = $document->getElementsByTagName('*')->length - (null === $position ? 0 : 1 + $wrapper->getElementsByTagName('*')->length);
            if ($outside === count($this->elements) - (null === $position ? 0 : $this->sizes[$position])) return;
        }
        ++$this->indexBuilds;
        $this->document = $document;
        $this->revision = $this->cache->revision();
        $this->elements = $this->positions = $this->sizes = $this->holders = $this->holderSizes = $this->arms = array();
        /** @var list<int> $open Positions of the ancestors of the element being read. */
        $open = array();
        foreach ((new DOMXPath($document))->query('//*') ?: array() as $element) {
            if (! $element instanceof DOMElement) continue;
            $position = count($this->elements);
            while (array() !== $open && $this->elements[$open[array_key_last($open)]] !== $element->parentNode) array_pop($open);
            foreach ($open as $ancestor) ++$this->sizes[$ancestor];
            $open[] = $position;
            $this->elements[] = $element;
            $this->positions[spl_object_id($element)] = $position;
            $this->sizes[] = 1;
            foreach (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $this->holders['.' . $class][$position] = true;
            if ($element->hasAttribute('id')) $this->holders['#' . $element->getAttribute('id')][$position] = true;
        }
    }

    /**
     * Elements outside the wrapper at or below a holder of each token,
     * counted once per holder. The total bounds it, and answers when it is
     * within the budget.
     *
     * @param list<string> $tokens
     */
    private function heldOutside(array $tokens, int $from, int $until, int $budget): int
    {
        $total = 0;
        foreach ($tokens as $token) $total += $this->holderSize($token);
        if ($total <= $budget) return $total;
        $held = 0;
        foreach ($tokens as $token) {
            foreach ($this->holders[$token] ?? array() as $position => $_) {
                if ($position >= $from && $position < $until) continue;
                $held += $this->sizes[$position];
                if ($position < $from && $position + $this->sizes[$position] >= $until) $held -= $until - $from;
            }
        }
        return $held;
    }

    private function holderSize(string $token): int
    {
        return $this->holderSizes[$token] ??= array_sum(array_map(fn (int $position): int => $this->sizes[$position], array_keys($this->holders[$token] ?? array())));
    }

    /** @param list<string> $tokens */
    private function isHeld(int $position, array $tokens): bool
    {
        for ($node = $this->elements[$position]; $node instanceof DOMElement; $node = $node->parentNode) {
            $at = $this->positions[spl_object_id($node)] ?? null;
            foreach ($tokens as $token) {
                if (null !== $at && isset($this->holders[$token][$at])) return true;
            }
        }
        return false;
    }

    /**
     * The disjoint position ranges the arm's subject can be in. Read from
     * the subject leftward, each compound joined by descendant and child
     * combinators names the subject or an ancestor of it, so the subject is
     * at or below a holder of every class and id those compounds require.
     *
     * @param array<string, mixed> $parsed
     * @return list<array{0: int, 1: int}>
     */
    private function ranges(array $parsed): array
    {
        $rarest = null;
        $size = count($this->elements);
        $compounds = $parsed['compounds'] ?? array();
        $combinators = $parsed['combinators'] ?? array();
        for ($index = count($compounds) - 1; $index >= 0; --$index) {
            $isSubject = $index === count($compounds) - 1;
            if (! $isSubject && ! in_array($combinators[$index], array(' ', '>'), true)) break;
            foreach (CssSelectorMatcher::requiredTokens($compounds[$index]) as $alternatives) {
                // Only classes and ids are indexed.
                if (array() !== array_filter($alternatives, static fn (string $token): bool => ! in_array($token[0], array('.', '#'), true))) continue;
                $holders = array();
                $held = 0;
                foreach ($alternatives as $token) {
                    $holders += $this->holders[$token] ?? array();
                    $held += $isSubject ? count($this->holders[$token] ?? array()) : $this->holderSize($token);
                }
                if ($held > $size || ($held === $size && null !== $rarest)) continue;
                $size = $held;
                $rarest = array($holders, $isSubject);
            }
        }
        if (null === $rarest) return array() === $this->elements ? array() : array(array(0, count($this->elements)));
        [$holders, $isSubject] = $rarest;
        ksort($holders);
        $ranges = array();
        foreach ($holders as $position => $_) {
            $end = $position + ($isSubject ? 1 : $this->sizes[$position]);
            $last = array_key_last($ranges);
            if (null !== $last && $position <= $ranges[$last][1]) $ranges[$last][1] = max($ranges[$last][1], $end);
            else $ranges[] = array($position, $end);
        }
        return $ranges;
    }
}
