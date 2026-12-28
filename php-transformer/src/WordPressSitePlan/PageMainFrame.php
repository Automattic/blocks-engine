<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/** Split a single main group without changing the DOM around its sections. */
final class PageMainFrame
{
    /** @return array{opening:string,content:string,closing:string,ranges:list<array{offset:int,length:int}>}|null */
    public static function split(string $markup): ?array
    {
        if (!str_starts_with(ltrim($markup), '<!-- wp:group ') && !str_starts_with(ltrim($markup), '<!-- wp:core/group ')) return null;
        if (!str_contains($markup, '<main')) return null;
        $index = new BlockMarkupIndex($markup);
        $roots = $index->topLevel();
        if (1 !== count($roots)) return null;
        $root = $roots[0];
        $children = $index->children($root);
        if (array() === $children || '' !== trim(substr($markup, 0, $root['offset'])) || '' !== trim(substr($markup, $root['offset'] + $root['length']))) return null;
        // A page-wide section container is different from a prose column,
        // app view, or a main whose own chrome still lives in post content.
        $tokens = $index->tokens();
        $sectionStarts = array_fill_keys(array_column($children, 'offset'), true);
        foreach ($tokens as $child) {
            if (!isset($sectionStarts[$child['offset']])) continue;
            $section = json_decode($child['attributes'], true);
            if (!in_array($child['name'], array('group', 'core/group', 'cover', 'core/cover'), true) || 'section' !== ($section['tagName'] ?? null)) return null;
        }
        $start = $children[0]['offset'];
        $last = $children[count($children) - 1];
        $end = $last['offset'] + $last['length'];
        $opening = substr($markup, 0, $start);
        $closing = substr($markup, $end);
        $content = substr($markup, $start, $end - $start);
        $token = $tokens[0];
        $attributes = json_decode($token['attributes'], true);
        if (!in_array($token['name'], array('group', 'core/group'), true) || 'main' !== ($attributes['tagName'] ?? null)) return null;
        if (1 !== preg_match('~^\s*<main(?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?>\s*$~iD', substr($opening, $root['offset'] + strlen($token['token'])))
            || 1 !== preg_match('~^\s*</main>\s*<!--\s*/wp:(?:core/)?group\s*-->\s*$~iD', $closing)
            || ShellCandidateDiscovery::containsMainLandmark($content)) return null;
        $ranges = array(array('offset' => 0, 'length' => $start), array('offset' => $end, 'length' => strlen($closing)));
        $lock = $attributes[ContentOnlySectionProjection::ATTRIBUTE] ?? null;
        if (ContentOnlySectionProjection::VALUE === $lock) {
            unset($attributes[ContentOnlySectionProjection::ATTRIBUTE]);
            $opening = substr_replace($opening, BlockAttributes::encode($attributes), $root['offset'] + (int) strpos($token['token'], $token['attributes']), strlen($token['attributes']));
        }
        if (ContentOnlySectionProjection::VALUE === $lock || (null === $lock && ContentOnlySectionProjection::wouldLockRoot($markup))) {
            [$content, $sectionOpenings] = ContentOnlySectionProjection::inherit($content);
            foreach ($sectionOpenings as $range) $ranges[] = array('offset' => $start + $range['offset'], 'length' => $range['length']);
        }
        return array('opening' => $opening, 'content' => $content, 'closing' => $closing, 'ranges' => $ranges);
    }
}
