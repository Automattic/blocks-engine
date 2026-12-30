<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\DeclaredContent;

/**
 * Pass the producer's editorial records through the same declared_content
 * compiler input as SSI. SSI owns index intake (including redirects and
 * commerce); the corpus only projects the captured post and term documents.
 *
 * @param list<array<string,mixed>> $files
 * @return list<array<string,mixed>>
 */
function withContentIndex(array $files, string $content, string $prefix = 'website/'): array
{
    $index = json_decode($content, true);
    if (!is_string($index['schema'] ?? null) || !preg_match('~^[a-z0-9][a-z0-9._-]*/content-index/v1$~', $index['schema'])) return $files;
    $positions = array_flip(array_column($files, 'path'));
    $claimed = array();
    foreach (array('posts', 'terms') as $group) {
        foreach (is_array($index[$group] ?? null) ? $index[$group] : array() as $row) {
            if (!is_string($row['path'] ?? null)) continue;
            $position = $positions[$prefix . ltrim($row['path'], '/')] ?? null;
            if (null === $position || isset($claimed[$position])) continue;
            $metadata = array();
            if ('terms' === $group) {
                if ('term-archive' !== ($row['kind'] ?? null)) continue;
                $declared = DeclaredContent::sanitize(array('term_archive' => array('name' => $row['name'] ?? null, 'generated' => $row['generated'] ?? false)));
                if (!isset($declared['term_archive'])) continue;
                $url = $row['sourceUrl'] ?? null;
            } else {
                if (!in_array($row['kind'] ?? null, array('post', 'page'), true)) continue;
                $metadata['post_type'] = $row['kind'];
                $declared = DeclaredContent::sanitize(array_intersect_key($row, array_flip(array('slug', 'title', 'published', 'updated', 'author', 'terms'))));
                $url = $row['permalink'] ?? null;
            }
            $path = is_string($url) ? parse_url($url, PHP_URL_PATH) : null;
            if (is_string($path)) {
                $segments = explode('/', trim((string) preg_replace('/\.html?$/i', '', $path), '/'));
                $segments = array_map(static fn(string $segment): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(rawurldecode($segment))), '-'), $segments);
                if (!in_array('', $segments, true)) $metadata['route_path'] = '/' . implode('/', $segments);
            }
            if (null !== $declared) $metadata['declared_content'] = $declared;
            $files[$position]['metadata'] = $metadata;
            $claimed[$position] = true;
        }
    }
    return array_values(array_filter($files, static fn(array $file): bool => $prefix . 'content-index.json' !== $file['path']));
}
