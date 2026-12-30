<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Restores native Groups when template extraction has shortened post content. */
final class DepthFoldedGroups
{
    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @return array<int,array<string,mixed>>
     */
    public static function restore(array $pages, array $declarations, array $records): array
    {
        $bindings = null;
        foreach ($pages as &$page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if (!str_contains($markup, RenderMetadataVocabulary::DEPTH_FOLD)) continue;
            $index = new BlockMarkupIndex($markup);
            $stack = array();
            $edits = array();
            foreach ($index->tokens() as $token) {
                if (!$token['closing']) {
                    $depth = count($stack) + 1;
                    if (!$token['self_closing']) {
                        $stack[] = array($token, $depth);
                    } elseif (array() !== $stack) {
                        $parent = array_key_last($stack);
                        $stack[$parent][1] = max($stack[$parent][1], $depth);
                    }
                    continue;
                }
                $entry = array_pop($stack);
                if (null === $entry) continue;
                [$open, $deepest] = $entry;
                $parent = array_key_last($stack);
                if (null !== $parent) $stack[$parent][1] = max($stack[$parent][1], $deepest);
                if ($open['name'] !== $token['name'] || !str_ends_with($open['name'], '/layout-shell')
                    || !str_contains($open['attributes'], RenderMetadataVocabulary::DEPTH_FOLD)) continue;
                $attrs = json_decode($open['attributes'], true);
                $foldedAt = $attrs['metadata'][RenderMetadataVocabulary::DEPTH_FOLD] ?? null;
                if (!is_array($attrs) || array_diff_key($attrs, array('wrappers' => true, 'metadata' => true))
                    || !is_int($foldedAt) || array(RenderMetadataVocabulary::DEPTH_FOLD => $foldedAt) !== $attrs['metadata']
                    || count($stack) + 1 >= $foldedAt) continue;
                $wrappers = $attrs['wrappers'] ?? null;
                if (!is_array($wrappers) || count($wrappers) < 2) continue;
                $extra = count($wrappers) - 1;
                if ($deepest + $extra > EditabilityPolicy::THRESHOLDS['max_nesting_depth']) continue;
                $length = $token['offset'] + strlen($token['token']) - $open['offset'];
                if (null === $bindings) {
                    $bindings = new ShellRuntimeBindings();
                    $bindings->resolveManifestEntities($declarations, $records);
                }
                $found = $bindings->runtimeBindingsInRanges($declarations, $page, array(array('offset' => $open['offset'], 'length' => $length)), true);
                if ($found['blocked'] || array() !== $found['refs']) continue;
                $replacement = self::replacement($markup, $open['offset'] + strlen($open['token']), $token['offset'], $wrappers);
                if (null === $replacement) continue;
                [$starts, $ends, $opening, $closing] = $replacement;
                $edits[] = array($open['offset'], strlen($open['token']) + $starts, $opening);
                $edits[] = array($token['offset'] - $ends, $ends + strlen($token['token']), $closing);
                // Later candidates can be ancestors: charge them for all
                // native levels already restored along this branch.
                if (null !== $parent) $stack[$parent][1] = max($stack[$parent][1], $deepest + $extra);
            }
            if (array() === $edits) continue;
            usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $restored = '';
            $cursor = 0;
            foreach ($edits as [$offset, $length, $replacement]) {
                $restored .= substr($markup, $cursor, $offset - $cursor) . $replacement;
                $cursor = $offset + $length;
            }
            $restored .= substr($markup, $cursor);
            $page['canonical_block_markup'] = $restored;
            $page['content_hash'] = WordPressSitePlan::contentHash($restored);
        }
        unset($page);
        return $pages;
    }

    /** @param array<mixed> $wrappers @return array{int,int,string,string}|null */
    private static function replacement(string $markup, int $start, int $end, array $wrappers): ?array
    {
        $opening = $closing = '';
        $offset = $start;
        foreach ($wrappers as $wrapper) {
            $attributes = $wrapper['attributes'] ?? null;
            if ('div' !== ($wrapper['tagName'] ?? null) || !is_array($attributes)
                || array_diff_key($attributes, array('class' => true, 'id' => true))
                || !is_string($attributes['class'] ?? null)
                || (isset($attributes['id']) && !is_string($attributes['id']))) return null;
            $classes = preg_split('/\s+/', trim($attributes['class']), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            if (!in_array('wp-block-group', $classes, true)) return null;
            $class = implode(' ', array_diff($classes, array('wp-block-group')));
            $attrs = array();
            if (isset($attributes['id'])) $attrs['anchor'] = $attributes['id'];
            if ('' !== $class) $attrs['className'] = $class;
            $tag = '<div' . HtmlSerialization::attributes($attributes) . '>';
            if (substr($markup, $offset, strlen($tag)) !== $tag) return null;
            $offset += strlen($tag);
            $opening .= '<!-- wp:group' . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ' -->' . $tag;
            $closing .= '</div><!-- /wp:group -->';
        }
        $ends = str_repeat('</div>', count($wrappers));
        if ($end - strlen($ends) < $offset || substr($markup, $end - strlen($ends), strlen($ends)) !== $ends) return null;
        return array($offset - $start, strlen($ends), $opening, $closing);
    }
}
