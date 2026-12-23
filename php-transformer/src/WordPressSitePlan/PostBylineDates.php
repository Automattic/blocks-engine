<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/** Resolves ambiguous day padding from other captures of the same byline. */
final class PostBylineDates
{
    /** @var array<string,array<string,true>> */
    private array $formats = array();

    public function observe(string $slice): void
    {
        $sample = self::sample($slice);
        if (null !== $sample && $sample['decisive']) $this->formats[$sample['key']][$sample['format']] = true;
    }

    public function format(string $slice): ?string
    {
        $sample = self::sample($slice);
        if (null === $sample || $sample['decisive']) return null;
        $formats = $this->formats[$sample['key']] ?? array();
        // Conflicting samples do not prove a format for ambiguous dates.
        return 1 === count($formats) ? array_key_first($formats) : null;
    }

    /** @return array{key:string,format:string,decisive:bool}|null */
    private static function sample(string $slice): ?array
    {
        $text = ListingExcerptProjection::text($slice);
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            $name = (string) ($node['name'] ?? '');
            if (!isset($node['inner_offset']) || ('time' !== $name && !PublicationDate::isVisibleElement($name, $node['attributes'] ?? array()))) continue;
            $visible = HtmlMarkupParser::innerText($slice, $name, $node['inner_offset']);
            if ('time' !== $name && null === PublicationDate::fromVisibleText($visible)) continue;
            $text = $visible;
            break;
        }
        $format = PublicationDate::visibleFormat($text);
        $timestamp = PublicationDate::fromVisibleText($text);
        if (null === $format || null === $timestamp) return null;
        // Match by format shape (not by date or padding), distinguishing escaped
        // literals such as "de" from actual PHP date tokens.
        $hasDay = false;
        $shape = preg_replace_callback('~\\\\.|[dj]~', static function (array $match) use (&$hasDay): string {
            if (strlen($match[0]) > 1) return $match[0];
            $hasDay = true;
            return 'j';
        }, $format);
        if (!$hasDay) return null;
        $classes = preg_split('/\s+/', (string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        $classes = array_filter($classes, static fn(string $class): bool => !str_starts_with($class, 'be-') && !str_starts_with($class, 'blocks-engine-'));
        sort($classes, SORT_STRING);
        return array('key' => PostBlocks::sourceBlockName($slice) . '|' . implode(' ', $classes) . '|' . $shape, 'format' => $format, 'decisive' => (int) substr($timestamp, 8, 2) < 10);
    }
}
