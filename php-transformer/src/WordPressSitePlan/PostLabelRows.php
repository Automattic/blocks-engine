<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;

/** The post footer's tag row, including its empty counterpart. */
final class PostLabelRows
{
    private const ROW = 'post-footer-line-2';

    /** @var array<string,array<string,true>> */
    private array $terms = array();

    /** @param array<int,array<string,mixed>> $entities */
    public function __construct(array $entities)
    {
        foreach ($entities as $entity) {
            if ('post_tag' !== ($entity['taxonomy'] ?? null)) continue;
            foreach ($entity['membership_source_paths'] as $source) $this->terms[$source][$entity['name']] = true;
        }
    }

    /** @param array<string,mixed> $post @return array<int,string> */
    public function slots(BlockMarkupIndex $index, array $post): array
    {
        if ('post' !== ($post['post_type'] ?? null) || array() === $this->terms || !str_contains($index->markup, self::ROW)) return array();
        $terms = $this->terms[$post['source_path']] ?? array();
        $slots = array();
        foreach ($index->ranges() as $range) {
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $attrs = PostBlocks::sourceAttributes($slice);
            $classes = preg_split('/\s+/', trim((string) ($attrs['className'] ?? ''))) ?: array();
            if (!in_array(self::ROW, $classes, true)) continue;
            $names = array();
            $text = ListingExcerptProjection::text($slice);
            if ('' !== $text) {
                if (!str_contains($slice, 'post-labels')) continue;
                foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
                    if ('a' !== ($node['name'] ?? null) || !isset($node['inner_offset'])) continue;
                    $rel = preg_split('/\s+/', strtolower((string) ($node['attributes']['rel'] ?? ''))) ?: array();
                    $name = HtmlMarkupParser::innerText($slice, 'a', $node['inner_offset']);
                    if (!in_array('tag', $rel, true) || !isset($terms[$name])) continue 2;
                    $names[$name] = true;
                }
                if (array() === $names || implode(' ', array_keys($names)) !== $text) continue;
            } elseif (array() !== $terms || preg_match('/<(?:a|button|img|svg|input|video|iframe)\b/i', $slice)) {
                continue;
            }
            if (array_diff_key($terms, $names)) continue;
            $classes = array_diff($classes, array('blocks-engine-empty-visual-group', 'blocks-engine-synthetic-paragraph', 'blocks-engine-source-box-paragraph'));
            $attrs['className'] = implode(' ', $classes);
            unset($attrs['tagName']);
            $htmlAttrs = ' class="wp-block-group ' . htmlspecialchars($attrs['className'], ENT_QUOTES, 'UTF-8') . '"';
            if (isset($attrs['anchor'])) $htmlAttrs .= ' id="' . htmlspecialchars($attrs['anchor'], ENT_QUOTES, 'UTF-8') . '"';
            // WordPress renders no post-terms wrapper for an untagged post.
            // Keep the original outer row and use the source chip selector
            // on the native block's wrapper for all generated term links.
            $slots[$range['offset']] = '<!-- wp:group ' . BlockAttributes::encode($attrs) . ' --><div' . $htmlAttrs . '><!-- wp:post-terms {"term":"post_tag","separator":" ","className":"byline post-labels"} /--></div><!-- /wp:group -->';
        }
        return $slots;
    }
}
