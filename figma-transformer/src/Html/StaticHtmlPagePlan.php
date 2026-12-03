<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\FigmaTransformer\Html;

/**
 * Resolves page paths and indexes scenegraph nodes for document and route planning.
 *
 * @internal
 */
final class StaticHtmlPagePlan
{
    public function __construct(private readonly StaticHtmlRenderContext $context)
    {
    }

    /**
     * @param array<string, mixed> $scenegraph
     * @return array<string, array<string, mixed>>
     */
    public function nodeMap(array $scenegraph): array
    {
        $map = array();
        if ( is_array($scenegraph['node_map'] ?? null) ) {
            foreach ( $scenegraph['node_map'] as $id => $node ) {
                if ( is_array($node) ) {
                    $nodeId = (string) ($node['id'] ?? $id);
                    if ( '' !== $nodeId ) {
                        $map[$nodeId] = $node;
                    }
                }
            }
        }

        foreach ( $this->context->nodeInspector()->nodeList($scenegraph) as $node ) {
            if ( is_array($node) ) {
                $this->appendNodeMap($node, $map);
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $map
     */
    private function appendNodeMap(array $node, array &$map): void
    {
        $id = (string) ($node['id'] ?? '');
        if ( '' !== $id ) {
            $map[$id] = $node;
        }

        foreach ( $this->context->nodeInspector()->nodeList($node) as $child ) {
            if ( is_array($child) ) {
                $this->appendNodeMap($child, $map);
            }
        }
    }

    /**
     * @param array<string, mixed> $pagePlan
     * @return array<int, mixed>
     */
    public function plannedPages(array $pagePlan): array
    {
        if ( is_array($pagePlan['pages'] ?? null) ) {
            return array_values($pagePlan['pages']);
        }

        return array_values($pagePlan);
    }

    /**
     * @param array<string, mixed> $page
     */
    public function pagePath(array $page, string $name, int $index): string
    {
        if ( isset($page['path']) && is_scalar($page['path']) && '' !== trim((string) $page['path']) ) {
            $path = trim(str_replace('\\', '/', (string) $page['path']));
            $path = ltrim($path, '/');
            $parts = array_values(array_filter(explode('/', $path), static fn (string $part): bool => '' !== $part && '.' !== $part && '..' !== $part));
            $path = implode('/', $parts);
            if ( '' !== $path && str_ends_with($path, '/') ) {
                $path .= 'index.html';
            }
            if ( '' !== $path ) {
                return str_contains(basename($path), '.') ? $path : rtrim($path, '/') . '/index.html';
            }
        }

        if ( true === ($page['entrypoint'] ?? false) || 0 === $index ) {
            return 'index.html';
        }

        return $this->context->valueFormatter()->slug($name) . '.html';
    }

    /**
     * @param array<int, mixed> $nodes
     */
    public function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ( $nodes as $node ) {
            if ( ! is_array($node) ) {
                continue;
            }

            ++$count;
            $count += $this->countNodes($this->context->nodeInspector()->nodeList($node));
        }

        return $count;
    }
}
