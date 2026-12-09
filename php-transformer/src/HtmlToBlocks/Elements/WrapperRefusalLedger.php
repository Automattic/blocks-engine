<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use SplObjectStorage;

/**
 * Why each single-child wrapper was kept (#8239).
 *
 * {@see WrapperDecision} records every refusal here once, where it refuses:
 * per wrapper element and decision path (`single_child_coalescing`,
 * `restated_wrapper_fold`, ...), the refusing guard, its stage and its
 * detail. A later evaluation of the same path on the same wrapper replaces
 * the earlier one, so a wrapper carries at most one refusal per path.
 *
 * Refusals are recorded before the outcome is known: another path may still
 * fold the wrapper. {@see self::keptWrappers()} therefore reads the ledger
 * against the emitted blocks, so only a wrapper that is still a block of its
 * own is reported, and a folded or coalesced one never is.
 */
final class WrapperRefusalLedger
{
    /** @var SplObjectStorage<DOMElement, array<string, array{reason: string, stage?: string, detail?: string}>> */
    private SplObjectStorage $refusals;

    public function __construct()
    {
        $this->refusals = new SplObjectStorage();
    }

    /** Forget every refusal; a new transform starts with an empty ledger. */
    public function reset(): void
    {
        $this->refusals = new SplObjectStorage();
    }

    public function record(DOMElement $wrapper, string $path, WrapperDisposition $refusal): void
    {
        $entries = $this->refusals->contains($wrapper) ? $this->refusals[$wrapper] : array();
        $entries[$path] = array_filter(
            array('reason' => $refusal->reason, 'stage' => $refusal->stage, 'detail' => $refusal->detail),
            static fn (?string $value): bool => null !== $value && '' !== $value
        );
        $this->refusals[$wrapper] = $entries;
    }

    /**
     * The refusals recorded for `$wrapper`, keyed by decision path.
     *
     * @return array<string, array{reason: string, stage?: string, detail?: string}>
     */
    public function refusalsOf(DOMElement $wrapper): array
    {
        return $this->refusals->contains($wrapper) ? $this->refusals[$wrapper] : array();
    }

    /**
     * Every single-child block in `$blocks` materialized from a wrapper the
     * decision layer refused to fold, in document order. Reads the internal
     * provenance ids, so call it before
     * {@see TransformationProvenanceState::resolveBlockPaths()} consumes them.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return list<array{block_path: string, block_name: string, source_selector: string, refusals: list<array{path: string, reason: string, stage?: string, detail?: string}>}>
     */
    public function keptWrappers(array $blocks, TransformationProvenanceState $provenance): array
    {
        if (0 === $this->refusals->count()) return array();
        $kept = array();
        $this->collect($blocks, array(), $provenance, $kept);
        return $kept;
    }

    /**
     * @param array<int, mixed> $blocks
     * @param list<int|string> $path
     * @param list<array{block_path: string, block_name: string, source_selector: string, refusals: list<array{path: string, reason: string, stage?: string, detail?: string}>}> $kept
     */
    private function collect(array $blocks, array $path, TransformationProvenanceState $provenance, array &$kept): void
    {
        foreach ($blocks as $index => $block) {
            if (! is_array($block)) continue;
            $blockPath = array_merge($path, array($index));
            $innerBlocks = is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array();
            $id = $block['_source_provenance_id'] ?? null;
            $wrapper = is_int($id) && 1 === count($innerBlocks) ? $provenance->sourceElement($id) : null;
            if ($wrapper instanceof DOMElement && $this->refusals->contains($wrapper)) {
                $refusals = array();
                foreach ($this->refusals[$wrapper] as $decisionPath => $refusal) {
                    $refusals[] = array('path' => $decisionPath) + $refusal;
                }
                $kept[] = array(
                    'block_path' => implode('.', $blockPath),
                    'block_name' => (string) ($block['blockName'] ?? ''),
                    'source_selector' => SourceDom::elementSelector($wrapper),
                    'refusals' => $refusals,
                );
            }
            $this->collect($innerBlocks, $blockPath, $provenance, $kept);
        }
    }
}
