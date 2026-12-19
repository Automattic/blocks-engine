<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/** Proves and fills in the self-excluding lists outside captured article bodies. */
final class SelfExcludingChrome
{
    public const MARKER = 'blocksEngineOmitCurrent';

    /**
     * @param array<string,string> $postIdentities Reconciliation identities keyed by plan route.
     * @return array<int,list<array{offset:int,length:int,markup:string}>>
     */
    public static function edits(array $posts, callable $bodyRange, callable $identity, array $postIdentities): array
    {
        $regions = array();
        foreach ($posts as $key => $post) {
            $route = $post['route']['path'] ?? null;
            $markup = $post['canonical_block_markup'];
            // Avoid indexing documents that cannot contain an eligible list.
            if (!is_string($route) || !str_contains($markup, '<a ') || !preg_match('~<!-- wp:list-item\b|<article\b|\brole="(?:feed|list)"~', $markup)) continue;
            $index = new BlockMarkupIndex($markup);
            $roots = PostDeviceDocuments::roots($index) ?: array(array('offset' => 0, 'length' => strlen($markup), 'device' => ''));
            foreach ($roots as $root) {
                $copy = new BlockMarkupIndex(substr($markup, $root['offset'], $root['length']));
                $body = $bodyRange($copy, $post);
                if (null === $body) continue;
                foreach (self::regions($copy, $body, $route, $identity) as $frame => $matches) {
                    // An ambiguous position is not evidence of a shared region.
                    if (1 !== count($matches)) continue;
                    $match = $matches[0];
                    $match['offset'] += $root['offset'];
                    $regions[$root['device'] . "\0" . $frame][$key] = $match + array('route' => $route);
                }
            }
        }
        $edits = array();
        foreach ($regions as $peers) {
            while (count($peers) > 1) {
                [$best, $ordered] = self::largestCohort($peers);
                if (array() === $best) break;
                foreach ($best as $key => $member) {
                    $items = '';
                    foreach ($ordered as $id => $item) {
                        $item = $member['items'][$id] ?? $item;
                        $items .= self::mark($item['markup'], $postIdentities[$item['target']] ?? $item['target']);
                    }
                    $edits[$key][] = array('offset' => $member['offset'], 'length' => $member['length'], 'markup' => $items);
                }
                $peers = array_diff_key($peers, $best);
            }
        }
        // Nested candidates can claim overlapping bytes. Keep the outer list;
        // its unchanged item payloads were the evidence for that projection.
        foreach ($edits as &$replacements) {
            usort($replacements, static fn(array $a, array $b): int => ($a['offset'] <=> $b['offset']) ?: ($b['length'] <=> $a['length']));
            $end = 0;
            foreach ($replacements as $i => $edit) {
                if ($edit['offset'] < $end) unset($replacements[$i]);
                else $end = $edit['offset'] + $edit['length'];
            }
        }
        unset($replacements);
        return $edits;
    }

    public static function isItem(string $block): bool
    {
        $opener = strstr($block, '-->', true);
        return false !== $opener && str_contains($opener, '"' . self::MARKER . '":');
    }

    /** Identify native lists and feeds of sibling linked article blocks. */
    private static function regions(BlockMarkupIndex $index, array $body, string $route, callable $identity): array
    {
        $regions = array();
        // Lists inside the post's own article (related posts) belong to the
        // post and its related-query recognition, not to shared site chrome.
        $article = $body;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] > $body['offset'] || $range['offset'] + $range['length'] < $body['offset'] + $body['length']) continue;
            // Layout shells flatten wrappers, so read the rendered opener HTML.
            $children = $index->children($range);
            $openerEnd = array() === $children ? $range['offset'] + $range['length'] : $children[0]['offset'];
            if (!preg_match('/<article\b/i', substr($index->markup, $range['offset'], $openerEnd - $range['offset']))) continue;
            if ($article === $body || $range['length'] < $article['length']) $article = $range;
        }
        foreach ($index->ranges() as $owner) {
            if ($owner['offset'] < $article['offset'] + $article['length'] && $owner['offset'] + $owner['length'] > $article['offset']) continue;
            $children = $index->children($owner);
            if (array() === $children) continue;
            $ownerMarkup = substr($index->markup, $owner['offset'], $children[0]['offset'] - $owner['offset']);
            $ownerAttrs = PostBlocks::sourceAttributes($ownerMarkup);
            $listLike = in_array($ownerAttrs['tagName'] ?? null, array('ol', 'ul'), true)
                || preg_match('/\brole="(?:feed|list)"/', $ownerMarkup);
            $items = array();
            $duplicates = array();
            $end = null;
            $start = null;
            foreach ($children as $child) {
                $markup = substr($index->markup, $child['offset'], $child['length']);
                if (!$listLike && 'list-item' !== PostBlocks::sourceBlockName($markup)
                    && (!str_contains($markup, '<article') || 'article' !== (PostBlocks::sourceAttributes($markup)['tagName'] ?? null))) continue;
                // No unrelated blocks or freeform HTML may be interleaved.
                if (null !== $end && '' !== trim(substr($index->markup, $end, $child['offset'] - $end))) continue 2;
                $start ??= $child['offset'];
                $end = $child['offset'] + $child['length'];
                $target = self::target($markup);
                if (null === $target || $target === $route) continue 2;
                $id = $identity($markup);
                $occurrence = $duplicates[$id] = ($duplicates[$id] ?? 0) + 1;
                $items[$id . ':' . $occurrence] = array('target' => $target, 'markup' => $markup);
            }
            if (null === $start) continue;
            $ownerEnd = $owner['offset'] + $owner['length'];
            $frame = substr($index->markup, $owner['offset'], $start - $owner['offset']) . '<!-- omit-current-list -->' . substr($index->markup, $end, $ownerEnd - $end);
            // Include the parent's opener to distinguish identically styled
            // lists in different regions without depending on sibling ordinals.
            $parent = $index->parent($owner);
            if (null !== $parent) {
                $prefix = substr($index->markup, $parent['offset'], $index->children($parent)[0]['offset'] - $parent['offset']);
                $frame = $prefix . $frame;
            }
            $regions[$identity($frame)][] = array('offset' => $start, 'length' => $end - $start, 'items' => $items);
        }
        return $regions;
    }

    private static function target(string $markup): ?string
    {
        $target = null;
        foreach (HtmlTagScanner::scan($markup, 'a') as $anchor) {
            $href = HtmlTagScanner::attribute($anchor['tag'], 'href');
            if ('' === $href) continue;
            // RouteLinks has already mapped imported links to root-relative
            // WordPress routes. Never equate an external URL by path alone.
            if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
                $destination = PageRoute::utf8LinkPath(rtrim(explode('#', $href, 2)[0], '/') ?: '/');
            } elseif (preg_match('~^(?:https?:)?//~i', $href)) {
                $destination = $href;
            } else {
                return null;
            }
            if (null !== $target && $destination !== $target) return null;
            $target = $destination;
        }
        return $target;
    }

    private static function largestCohort(array $peers): array
    {
        $sets = $seen = $best = $ordered = array();
        $key = static function (array $items): string {
            $ids = array_keys($items);
            sort($ids, SORT_STRING);
            return implode(' ', $ids);
        };
        foreach ($peers as $peer) $sets[$key($peer['items'])] = $peer;
        // Any two routes in a cohort omit disjoint items. Their union must
        // contain the entire list, even if no capture shows all of it.
        foreach ($sets as $leftKey => $left) foreach ($sets as $rightKey => $right) {
            if (strcmp($leftKey, $rightKey) >= 0) continue;
            $items = $left['items'] + $right['items'];
            $candidate = $key($items);
            if (isset($seen[$candidate])) continue;
            $seen[$candidate] = true;
            $members = array_filter($peers, static function (array $peer) use ($items): bool {
                $expected = array_filter($items, static fn(array $item): bool => $item['target'] !== $peer['route']);
                return count($expected) === count($peer['items']) && array() === array_diff_key($expected, $peer['items']);
            });
            if (count($members) <= max(1, count($best))) continue;
            $orders = array();
            foreach ($members as $member) {
                if (count($member['items']) === count($items)) $orders[implode(' ', array_keys($member['items']))] = $member['items'];
            }
            if (array() === $orders) {
                $inferred = self::sourceOrder($members, $items);
                if (null !== $inferred) $orders[] = $inferred;
            }
            foreach ($orders as $union) {
                $cohort = array_filter($members, static fn(array $member): bool => array_keys($member['items']) === array_keys(array_intersect_key($union, $member['items'])));
                if (count($cohort) <= max(1, count($best)) || !array_filter($cohort, static fn(array $member): bool => count($member['items']) < count($union))) continue;
                $best = $cohort;
                $ordered = $union;
            }
        }
        return array($best, $ordered);
    }

    /** A unique topological order is required to recover source order, not guess it. */
    private static function sourceOrder(array $peers, array $items): ?array
    {
        $next = array();
        $incoming = array();
        foreach ($peers as $peer) {
            $previous = null;
            foreach ($peer['items'] as $id => $item) {
                $incoming[$id] ??= 0;
                if (null !== $previous && !isset($next[$previous][$id])) {
                    $next[$previous][$id] = true;
                    ++$incoming[$id];
                }
                $previous = $id;
            }
        }
        $ready = array_keys(array_filter($incoming, static fn(int $count): bool => 0 === $count));
        $ordered = array();
        while ($ready) {
            if (count($ready) > 1) return null;
            $id = array_pop($ready);
            $ordered[$id] = $items[$id];
            foreach ($next[$id] ?? array() as $successor => $_) if (0 === --$incoming[$successor]) $ready[] = $successor;
        }
        return count($ordered) === count($items) ? $ordered : null;
    }

    private static function mark(string $markup, string $target): string
    {
        return preg_replace_callback('/^<!-- wp:([^\s]+)(?:\s+(\{.*?\}))?\s*-->/s', static function (array $match) use ($target): string {
            $attrs = PostBlocks::sourceAttributes($match[0]);
            $attrs['metadata'][self::MARKER] = $target;
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' -->';
        }, $markup, 1) ?? $markup;
    }

    public static function bootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $content, array $block ): string {
    $target = $block['attrs']['metadata']['blocksEngineOmitCurrent'] ?? null;
    if ( ! is_string( $target ) || ! is_singular() ) return $content;
    // Use the queried post's import identity even when its served URL differs
    // from the plan route. Nested queries must not change that identity.
    $id = get_queried_object_id();
    if ( preg_match( '/\A[a-f0-9]{64}\z/', $target ) ) {
        return $target === get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) ? '' : $content;
    }
    if ( ! str_starts_with( $target, '/' ) || str_starts_with( $target, '//' ) ) return $content;
    $permalink = get_permalink( $id );
    if ( ! is_string( $permalink ) ) return $content;
    if ( wp_parse_url( $permalink, PHP_URL_QUERY ) ) return $content;
    $path = wp_parse_url( $permalink, PHP_URL_PATH );
    $base = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
    if ( ! is_string( $path ) ) return $content;
    $path = rtrim( $path, '/' ) ?: '/';
    if ( is_string( $base ) && str_starts_with( $path, $base ) ) $path = '/' . substr( $path, strlen( $base ) );
    return rawurldecode( $target ) === rawurldecode( $path ) ? '' : $content;
}, 10, 2 );
PHP;
    }
}
