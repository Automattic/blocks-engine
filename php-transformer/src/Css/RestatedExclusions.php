<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;

/**
 * Carries the exceptions of folded elements to every projection of a stylesheet.
 *
 * When a wrapper folds into the element inside it, a rule about the wrapper
 * (`.list li{line-height:inherit}`) must not override what the inner element
 * states, so its projection leaves that element out through a marker. A page
 * and a shared shell are projected apart, and only the one that holds the fold
 * knows the marker. The delivered stylesheet joins them all: a copy of the rule
 * without the exception would reach the folded element again.
 */
final class RestatedExclusions
{
    private const GUARD = '/:where\(:not\(((?:\.blocks-engine-attribute-[\w-]+,?)+)\)\)$/';

    /**
     * @param list<array<string, mixed>> ...$lists Projections, each with a stylesheet's `path` and `content`.
     * @return list<list<array<string, mixed>>>
     */
    public static function share(array ...$lists): array
    {
        $transformer = new CssStylesheetTransformer();
        $markers = array();
        $seen = array();
        foreach ($lists as $projections) foreach ($projections as $projection) {
            $css = $projection['content'] ?? null;
            $path = $projection['path'] ?? null;
            if (!is_string($css) || !is_string($path) || isset($seen[$path][$css]) || !str_contains($css, ':where(:not(.blocks-engine-attribute-')) continue;
            $seen[$path][$css] = true;
            $transformer->transformStyleRules($css, static function (string $prelude, string $body) use (&$markers, $path): string {
                foreach (str_contains($prelude, ':where(:not(.blocks-engine-attribute-') ? CssStylesheetTransformer::splitSelectorList($prelude) ?? array() : array() as $arm) {
                    if (1 !== preg_match(self::GUARD, trim($arm), $guard)) continue;
                    foreach (self::declarations($body) as $declaration) {
                        foreach (explode(',', $guard[1]) as $marker) if ('' !== $marker) $markers[$path][self::unguarded($arm)][$declaration][ltrim($marker, '.')] = true;
                    }
                }

                return $prelude . '{' . $body . '}';
            });
        }
        if (array() === $markers) return $lists;

        $shared = array();
        foreach ($lists as &$projections) foreach ($projections as &$projection) {
            $css = $projection['content'] ?? null;
            $known = $markers[$projection['path'] ?? ''] ?? array();
            if (!is_string($css) || array() === $known) continue;
            $projection['content'] = $shared[$projection['path']][$css] ??= self::withExceptions($css, $known, $transformer);
        }

        return $lists;
    }

    /** @param array<string, array<string, array<string, true>>> $known Selector to declaration to the markers it leaves out. */
    private static function withExceptions(string $css, array $known, CssStylesheetTransformer $transformer): string
    {
        return $transformer->transformStyleRules($css, static function (string $prelude, string $body) use ($known): string {
            $groups = array();
            $changed = false;
            $declarations = null;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $base = self::unguarded($arm);
                if (!isset($known[$base])) {
                    $groups[$body][] = $arm;
                    continue;
                }
                $split = array();
                foreach ($declarations ??= self::declarations($body) as $stated) foreach (self::longhands($stated, $known[$base]) as $declaration) {
                    $split[AuthorSelectorProjectionState::restatedExclusionGuard(array_keys($known[$base][$declaration] ?? array()))][] = $declaration;
                }
                foreach ($split as $guard => $stated) {
                    $changed = $changed || $base . $guard !== trim($arm);
                    $groups[implode(';', $stated)][] = $base . $guard;
                }
            }
            if (!$changed) return $prelude . '{' . $body . '}';

            return implode('', array_map(static fn (string $stated, array $arms): string => implode(',', $arms) . '{' . $stated . '}', array_keys($groups), $groups));
        });
    }

    private static function unguarded(string $arm): string
    {
        return (string) preg_replace(self::GUARD, '', trim($arm));
    }

    /**
     * The projection that knows the exception split a shorthand to spare one of its parts.
     *
     * @param array<string, array<string, true>> $known
     * @return list<string>
     */
    private static function longhands(string $declaration, array $known): array
    {
        if (isset($known[$declaration])) return array($declaration);
        $parsed = SourceDeclarations::parse($declaration);
        $longhands = array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($parsed), array_values($parsed));

        return 1 < count($longhands) && array() !== array_intersect_key(array_flip($longhands), $known) ? $longhands : array($declaration);
    }

    /** @return list<string> */
    private static function declarations(string $body): array
    {
        return array_values(array_filter(array_map(trim(...), CssValueSplitter::splitTopLevel($body, array( ';' ))), static fn (string $declaration): bool => '' !== $declaration));
    }
}
