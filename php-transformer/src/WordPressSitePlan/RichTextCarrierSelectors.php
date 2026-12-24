<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * The delivered spelling of rich-text carrier selectors.
 *
 * RichTextMarkerSelector names a `<mark>` twice, once per place its marker can
 * end in the style attribute (before a `;` or at the end), so that `…-1` never
 * selects `…-10`. Once every marker of the site is known, a marker no other
 * one extends needs no such boundary: one `mark[style*="<marker>"]` selects
 * the same elements. Only a pair inside one `:where()` list is folded, so
 * specificity is unchanged. Run it after the passes that read carriers in
 * their compiled form (CssSelectorListCompactor::RICHTEXT_CARRIER).
 */
final class RichTextCarrierSelectors
{
    private const MARKER = 'blocks-engine-richtext-[a-f0-9]{12}-[0-9]+';

    private const MARK = '/^mark\[style([*$])="--blocks-engine-richtext-marker:(' . self::MARKER . ');?"\]$/D';

    /**
     * @param list<array<string,mixed>> $assets
     * @param string $emitted Every markup, declaration and record that can carry a marker.
     * @return list<array<string,mixed>>
     */
    public static function fold(array $assets, string $emitted): array
    {
        $extended = self::extended($emitted);
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference']) || !str_contains($asset['content'], 'mark[style$="--blocks-engine-richtext-marker:')) continue;
            $content = (new CssStylesheetTransformer())->transform($asset['content'], static fn (string $prelude): string => self::foldPrelude($prelude, $extended));
            if ($content !== $asset['content']) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        return $assets;
    }

    /** @param array<string,true> $extended */
    private static function foldPrelude(string $prelude, array $extended): string
    {
        $carrier = CssSelectorListCompactor::RICHTEXT_CARRIER;
        return preg_replace_callback('/(?<=:where\()' . $carrier . '(?:,' . $carrier . ')+(?=\))/', static function (array $list) use ($extended): string {
            $carriers = explode(',', $list[0]);
            $forms = array();
            foreach ($carriers as $carrier) if (preg_match(self::MARK, $carrier, $mark)) $forms[$mark[2]][$mark[1]] = true;
            $folded = array();
            foreach ($carriers as $carrier) {
                if (preg_match(self::MARK, $carrier, $mark) && 2 === count($forms[$mark[2]]) && !isset($extended[$mark[2]])) $carrier = 'mark[style*="' . $mark[2] . '"]';
                $folded[$carrier] = true;
            }
            return implode(',', array_keys($folded));
        }, $prelude) ?? $prelude;
    }

    /**
     * Markers that are the beginning of another emitted marker.
     *
     * @return array<string,true>
     */
    private static function extended(string $emitted): array
    {
        preg_match_all('/' . self::MARKER . '/', $emitted, $matches);
        $extended = array();
        foreach (array_unique($matches[0]) as $marker) {
            for ($prefix = substr($marker, 0, -1); ctype_digit(substr($prefix, -1)) && 1 === preg_match('/^' . self::MARKER . '$/D', $prefix); $prefix = substr($prefix, 0, -1)) $extended[$prefix] = true;
        }
        return $extended;
    }
}
