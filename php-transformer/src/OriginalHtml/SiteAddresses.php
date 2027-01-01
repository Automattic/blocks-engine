<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;

/**
 * Where every source file ends up, and the rewriting of addresses to match.
 *
 * An address is only changed when it names a file of the site. Everything else,
 * including addresses of missing files, stays as the source wrote it.
 */
final class SiteAddresses
{
    /** Tags with quoted values; possessive so large inline images cannot exhaust the matcher. */
    private const TAG = '~<[a-zA-Z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~';
    private const ADDRESS_ATTRIBUTE = '~(\s(?:href|src|poster|action|formaction|data-[\w-]+|content|xlink:href)=)(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>=<`]++))~';

    /** @var array<string,true> */
    private array $assetIndex;
    /** @var list<array{string,string}>|null */
    private ?array $scriptPatterns = null;

    /**
     * @param array<string,string> $pages     Page file => its address, such as `/about/`.
     * @param list<string>         $assets    Every other file.
     * @param string               $assetBase Address of the folder the assets are written to, with a trailing slash.
     */
    public function __construct(private readonly array $pages, private readonly array $assets, public readonly string $assetBase)
    {
        $this->assetIndex = array_fill_keys($assets, true);
    }

    /**
     * @param string $address As written.
     * @param string $from    The file it is written in.
     * @param bool   $isLink  Whether the value is an address for certain. A `data-` value may be any word, so
     *                        there only the full name of a file counts.
     */
    public function resolve(string $address, string $from, bool $isLink = true): string
    {
        $trimmed = Whitespace::trim($address);
        if ('' === $trimmed || preg_match('~^(?:#|[a-z][a-z0-9+.-]*:|//)~i', $trimmed)) return $address;
        $cut = strcspn($trimmed, '?#');
        $path = substr($trimmed, 0, $cut);
        $rest = substr($trimmed, $cut);
        $decoded = rawurldecode($path);
        if (!mb_check_encoding($decoded, 'UTF-8')) return $address;
        $file = self::normalize((str_starts_with($decoded, '/') ? '' : self::directory($from)) . '/' . $decoded);
        if (null === $file) return $address;
        if (!$isLink) {
            if ('' === $path || '' === $file) return $address;
            if (isset($this->pages[$file])) return $this->pages[$file] . $rest;

            return isset($this->assetIndex[$file]) ? $this->asset($file) . $rest : $address;
        }
        if ('' === $path) $file = $from;
        foreach ('' === $file ? array('index.html', 'index.htm') : array($file, $file . '/index.html', $file . '.html', $file . '/index.htm', $file . '.htm') as $candidate) {
            if (isset($this->pages[$candidate])) return $this->pages[$candidate] . $rest;
        }

        return isset($this->assetIndex[$file]) ? $this->asset($file) . $rest : $address;
    }

    /** Whether an attribute of this name always holds an address. */
    public static function isLink(string $attribute): bool
    {
        return !str_starts_with($attribute, 'data-') && 'content' !== $attribute;
    }

    public function asset(string $file): string
    {
        return $this->assetBase . str_replace('%2F', '/', rawurlencode($file));
    }

    /** The file an address made by asset() stands for, or null for any other address. */
    public function assetFile(string $address): ?string
    {
        if (!str_starts_with($address, $this->assetBase)) return null;
        $file = rawurldecode(substr($address, strlen($this->assetBase), strcspn($address, '?#') - strlen($this->assetBase)));

        return isset($this->assetIndex[$file]) ? $file : null;
    }

    public function srcset(string $value, string $from): string
    {
        return SrcsetParser::rewrite($value, fn(string $url): string => $this->resolve($url, $from));
    }

    /** `url()` values of a style attribute or of a style element. */
    public function css(string $css, string $from): string
    {
        return CssUrlRewriter::rewrite($css, fn(string $address): string => $this->resolve($address, $from));
    }

    /**
     * A stylesheet file keeps its place among the assets, so only addresses from
     * the site's root need changing.
     */
    public function stylesheetFile(string $css, string $from): string
    {
        $css = CssUrlRewriter::rewrite($css, fn(string $address): string => preg_match('~^/(?!/)~', $address) ? $this->resolve($address, $from) : $address);

        return (string) (preg_replace_callback('~(@import\s+)([\'"])(/(?!/)[^\'"]+)\2~', fn(array $match): string => $match[1] . $match[2] . $this->resolve($match[3], $from) . $match[2], $css) ?? $css);
    }

    /** Every address inside the tags of a piece of markup; the text between them is left alone. */
    public function markup(string $html, string $from): string
    {
        return (string) (preg_replace_callback(self::TAG, function (array $match) use ($from): string {
            $tag = (string) preg_replace_callback(self::ADDRESS_ATTRIBUTE, function (array $attribute) use ($from): string {
                $isLink = self::isLink(substr(Whitespace::trim($attribute[1]), 0, -1));
                if (isset($attribute[4])) {
                    $resolved = $this->resolve($attribute[4], $from, $isLink);

                    return $attribute[1] . ($resolved === $attribute[4] ? $resolved : '"' . $resolved . '"');
                }
                $quote = isset($attribute[3]) ? "'" : '"';

                return $attribute[1] . $quote . $this->resolve($attribute[3] ?? $attribute[2], $from, $isLink) . $quote;
            }, $match[0], -1, $count, PREG_UNMATCHED_AS_NULL);
            $tag = (string) preg_replace_callback('~(\s(?:srcset|imagesrcset)=)(?:"([^"]*+)"|\'([^\']*+)\')~', function (array $attribute) use ($from): string {
                $quote = isset($attribute[3]) ? "'" : '"';

                return $attribute[1] . $quote . $this->srcset($attribute[3] ?? $attribute[2], $from) . $quote;
            }, $tag, -1, $count, PREG_UNMATCHED_AS_NULL);

            return str_contains($tag, 'url(') ? $this->css($tag, $from) : $tag;
        }, $html) ?? $html);
    }

    /** Addresses a script writes as whole strings, such as `"images/a.webp"` or `'about.html#map'`. */
    public function script(string $script): string
    {
        foreach ($this->scriptPatterns() as list($pattern, $replacement)) $script = preg_replace($pattern, $replacement, $script) ?? $script;

        return $script;
    }

    /** @return list<array{string,string}> */
    private function scriptPatterns(): array
    {
        if (null !== $this->scriptPatterns) return $this->scriptPatterns;
        $up = '(?:/|(?:\.{1,2}/)+)?';
        $patterns = array();
        $folders = array();
        foreach ($this->assets as $file) {
            $folder = self::directory($file);
            if ('' !== $folder) $folders[$folder] = true;
            // A script file next to the pages could be a sibling module, which stays relative.
            elseif (!preg_match('/\.m?js$/i', $file)) $patterns[] = array('~(["\'`])' . $up . preg_quote($file, '~') . '(?=[?#"\'`])~', '$1' . self::replacement($this->asset($file)));
        }
        // A folder may hold pages as well, which are not files of the theme.
        foreach (array_keys($folders) as $folder) $patterns[] = array('~(["\'`(])' . $up . preg_quote((string) $folder, '~') . '/(?![^"\'`?#]*\.(?i:html?)["\'`?#])~', '$1' . self::replacement($this->assetBase . $folder . '/'));
        foreach ($this->pages as $file => $address) $patterns[] = array('~(["\'`])' . $up . preg_quote($file, '~') . '(?=[?#"\'`])~', '$1' . self::replacement($address));

        return $this->scriptPatterns = $patterns;
    }

    private static function replacement(string $text): string
    {
        return strtr($text, array('\\' => '\\\\', '$' => '\\$'));
    }

    private static function directory(string $file): string
    {
        $slash = strrpos($file, '/');

        return false === $slash ? '' : substr($file, 0, $slash);
    }

    /** The path inside the site, or null when it leaves the site. */
    private static function normalize(string $path): ?string
    {
        $segments = array();
        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment) continue;
            if ('..' === $segment) {
                // A browser does not go above the root either.
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return str_contains($path, "\0") ? null : implode('/', $segments);
    }
}
