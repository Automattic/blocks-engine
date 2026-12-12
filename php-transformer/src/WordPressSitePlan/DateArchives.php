<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use InvalidArgumentException;

/** Captured date listings are native archive queries, not materialized pages. */
final class DateArchives
{
    /** @return array<string,int>|null */
    private static function query(string $route): ?array
    {
        if (!preg_match('~/(\d{4})(?:/(0[1-9]|1[0-2])(?:/(0[1-9]|[12][0-9]|3[01]))?)?$~', $route, $parts) || 0 === (int) $parts[1]) return null;
        $query = array('year' => (int) $parts[1]);
        if (isset($parts[2])) $query['monthnum'] = (int) $parts[2];
        if (isset($parts[3])) {
            if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) return null;
            $query['day'] = (int) $parts[3];
        }
        return $query;
    }

    /**
     * Separate date listings from publication and term inference, keeping
     * their documents available to the shared archive presentation pipeline.
     *
     * @param list<array<string,mixed>> $documents
     * @return array{content:list<array<string,mixed>>,captures:array<string,array<string,mixed>>,entities:list<array<string,mixed>>}
     */
    public static function partition(array $documents, string $entryRoot): array
    {
        $content = array();
        $captures = array();
        $entities = array();
        foreach ($documents as $document) {
            $source = $document['source_path'];
            $route = $document['metadata']['route_path'] ?? PageRoute::fromSource($source, $entryRoot);
            $entity = is_string($route) && ContentDecisions::isDateArchive($document) ? self::entity($source, $route) : null;
            if (null === $entity) {
                $content[] = $document;
                continue;
            }
            $document['metadata']['post_type'] = 'page';
            $captures[$source] = $document;
            $entities[] = $entity;
        }
        return array('content' => $content, 'captures' => $captures, 'entities' => $entities);
    }

    /** @return array<string,mixed>|null */
    private static function entity(string $source, string $route): ?array
    {
        $route = '/' . trim($route, '/');
        $query = self::query($route);
        return null === $query ? null : array('kind' => 'date', 'archive' => array('source_path' => $source, 'source_route' => $route, 'query' => $query));
    }

    /** @return list<array{archive:array<string,mixed>}> */
    public static function declarations(array $entities): array
    {
        $declarations = array();
        foreach ($entities as $entity) if ('date' === $entity['kind']) $declarations[] = array('archive' => $entity['archive']);
        return $declarations;
    }

    /** Test the publication's local calendar date, as WordPress's date query does. */
    public static function includesPost(array $query, array $post): bool
    {
        $published = $post['publication_local_time'] ?? $post['publication_timestamp'] ?? null;
        if (!is_string($published) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $published, $date)) return false;
        return (int) $date[1] === $query['year']
            && (!isset($query['monthnum']) || (int) $date[2] === $query['monthnum'])
            && (!isset($query['day']) || (int) $date[3] === $query['day']);
    }

    /** @param mixed $entities */
    public static function assertValid(mixed $entities): void
    {
        if (!is_array($entities) || !array_is_list($entities)) throw new InvalidArgumentException('WordPress site plan date archives must be a list.');
        $sources = array();
        $routes = array();
        foreach ($entities as $entity) {
            $archive = is_array($entity) ? ($entity['archive'] ?? null) : null;
            $route = is_array($archive) ? ($archive['source_route'] ?? null) : null;
            if (!is_array($archive) || !WordPressSitePlan::safePath($archive['source_path'] ?? null) || !is_string($route) || !preg_match('~^/[^?#\s]+$~', $route) || $route !== '/' . trim($route, '/') || null === ($query = self::query($route)) || ($archive['query'] ?? null) !== $query || !ArchiveEntities::validPresentation($archive)) throw new InvalidArgumentException('WordPress site plan date archive is structurally invalid.');
            WordPressSitePlan::unique($sources, $archive['source_path'], 'date archive source');
            WordPressSitePlan::unique($routes, $route, 'date archive route');
        }
    }
}
