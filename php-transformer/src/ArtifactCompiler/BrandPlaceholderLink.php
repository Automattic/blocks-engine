<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * Sends the brand link of a one-page source (`<a class="logo" href="#">`) home.
 *
 * On its own page the bare `#` works as a link to the top. The header and
 * footer also render on every route the site gains later, where it goes
 * nowhere. Other placeholders stay as they are, so a link is the brand only
 * when its own class is a whole brand name and its label is a name in the
 * document title: `hover:text-brand` is a color, and `logo` alone also marks a
 * partner or a social network.
 */
final class BrandPlaceholderLink
{
    private const BRAND_NAME = '/^(?:(?:site|nav|navbar|header|footer)[-_]+)*(?:brand|logo|wordmark|site-title)(?:[-_]+link)?$/i';
    /** Any other attribute can mean that the link opens something; a captured dialog finds its opener by id. */
    private const PLAIN_ATTRIBUTES = array('class', 'href', 'style', 'title', 'aria-label');
    /** The `href` attribute itself, never the same text inside another attribute's value. */
    private const BARE_HREF = '/(?:"[^"]*"|\'[^\']*\')(*SKIP)(*FAIL)|(\shref\s*=\s*(["\']))#(?=\2)/i';

    /**
     * @param array<int,array<string,mixed>> $files
     * @return array<int,array<string,mixed>>
     */
    public static function project(array $files): array
    {
        $pages = array_filter($files, static fn (array $file): bool => 'html' === ($file['kind'] ?? null) && ! HtmlFragmentIncludes::isTemplatePartFile($file));
        $index = array_key_first($pages);
        if (1 !== count($pages) || ! is_string($pages[$index]['content'] ?? null)) return $files;
        $html = $pages[$index]['content'];
        // A capture can hold a copy of the page per device. The copies are compared later, so a link changed in only one would make them differ.
        if (str_contains($html, CaptureEvidence::ATTRIBUTE_PREFIX)) return $files;
        // An inline SVG in the body can have a title too.
        $title = html_entity_decode(array_column(HtmlTagScanner::scan($html, 'title'), 'content', 'placement')['head'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $names = array_filter(array_map(self::letters(...), preg_split(DocumentTitles::DOCUMENT_TITLE_SEPARATOR, $title) ?: array()));
        // The page's own content stays on its page.
        $main = HtmlTagScanner::scan($html, 'main')[0]['offset'] ?? strlen($html);
        $mainEnd = strripos($html, '</main>') ?: strlen($html);
        foreach (HtmlTagScanner::scan($html, 'a') as $link) {
            if ($link['inert'] || ($link['offset'] > $main && $link['offset'] < $mainEnd)) continue;
            $name = self::brandName($link, $html, $names);
            if (null === $name) continue;
            // A site has one name. The rest of the title can be a partner's.
            $names = array($name);
            if (array_diff(array_keys(HtmlTagScanner::attributes($link['tag'])), self::PLAIN_ATTRIBUTES)) continue;
            // One character for another, so the later offsets stay valid.
            $html = substr_replace($html, preg_replace(self::BARE_HREF, '$1/', $link['tag'], 1) ?? $link['tag'], $link['offset'], strlen($link['tag']));
        }
        if ($html !== $pages[$index]['content']) $files[$index] = ArtifactNormalizer::withTextPayload($files[$index], $html);
        return $files;
    }

    /** @param array<string,mixed> $link @param array<int,string> $names @return string|null The site name on the link, or null when it is not the brand. */
    private static function brandName(array $link, string $html, array $names): ?string
    {
        $attributes = HtmlTagScanner::attributes($link['tag']);
        if (! preg_grep(self::BRAND_NAME, preg_split('/\s+/', $attributes['class'] ?? '') ?: array())) return null;
        $end = stripos($html, '</a>', $link['end_offset']);
        $content = false === $end ? '' : substr($html, $link['end_offset'], $end - $link['end_offset']);
        $label = self::letters($attributes['aria-label'] ?? '') ?: self::letters($content) ?: self::letters(HtmlTagScanner::attribute(HtmlTagScanner::scan($content, 'img')[0]['tag'] ?? '', 'alt'));
        return array_values(array_intersect(array($label, preg_replace('/(?:logo|home)$/', '', $label)), $names))[0] ?? null;
    }

    /** Only the letters and digits a reader sees, in lower case. */
    private static function letters(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text, 'UTF-8')) ?? '';
    }
}
