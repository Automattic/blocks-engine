<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/** Locates sibling alternatives, not responsive islands within an article. */
final class PostDeviceDocuments
{
    /** @return list<array{offset:int,length:int}> */
    public static function roots(BlockMarkupIndex $index): array
    {
        $siblings = array();
        foreach ($index->ranges() as $range) {
            $attrs = PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length']));
            $attributes = $attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array();
            $classes = (string) ($attrs['className'] ?? '');
            foreach ($attrs['wrappers'] ?? array() as $wrapper) {
                $attributes += $wrapper['attributes'] ?? array();
                $classes .= ' ' . ($wrapper['attributes']['class'] ?? '');
            }
            $device = $attributes[CaptureEvidence::DEVICE_DOCUMENT] ?? null;
            if (null === $device && array_key_exists(CaptureEvidence::DOCUMENT_SCOPE, $attributes)) {
                foreach (preg_split('/\s+/', trim($classes)) ?: array() as $class) {
                    $device = CaptureEvidence::deviceDocumentProfile($class);
                    if (null !== $device) break;
                }
            }
            if (!is_string($device) || '' === $device) continue;
            $parent = $index->parent($range);
            $siblings[$parent['offset'] ?? -1][] = array('device' => $device, 'range' => $range);
        }
        $bundles = array_values(array_filter($siblings, static fn(array $copies): bool => count($copies) > 1 && count($copies) === count(array_unique(array_column($copies, 'device')))));
        return 1 === count($bundles) ? array_column($bundles[0], 'range') : array();
    }
}
