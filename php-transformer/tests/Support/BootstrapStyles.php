<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

/** Inspect emitted sequence data, exposing route calls to older cascade assertions. */
final class BootstrapStyles
{
    /** The table's rows by field name or position, however compactly it is emitted. */
    public static function registry(string $bootstrap, string $name): array
    {
        if ('blocks_engine_presentation_styles' === $name) {
            return array_map(static fn(array $file): array => array('target_path' => $file[0], 'content_hash' => $file[1], 'author_css' => (bool) ($file[2] & 1), 'editor_only' => (bool) ($file[2] & 2)), self::literal($bootstrap, 'blocks_engine_presentation_files'));
        }
        if ('blocks_engine_presentation_replay' === $name) {
            // A run is one emitted entry; expose one entry per file and scope.
            $slugs = self::literal($bootstrap, 'blocks_engine_presentation_slugs');
            $entries = array();
            foreach (self::literal($bootstrap, $name) as [$styles, $scopes, $slugSet, $media, $fallback]) {
                foreach (array_chunk($styles, 2) as [$file, $handle]) foreach ((array) $scopes as $scope) $entries[] = array($file, $scope, 'blocks-engine-' . $handle, $media, $fallback, $slugs[$slugSet]);
            }
            return $entries;
        }
        if ('blocks_engine_style_sequences' === $name) {
            $files = self::literal($bootstrap, 'blocks_engine_style_files');
            return array_map(static fn(array $sequence): array => array_map(static fn(int|array $style): array => is_array($style) ? array($files[$style[0]], $style[1]) : array($files[$style], 'all'), $sequence), self::literal($bootstrap, $name));
        }
        $value = self::literal($bootstrap, $name);
        if (preg_match('/\\$' . $name . '_rows = /', $bootstrap)) {
            $rows = self::literal($bootstrap, $name . '_rows');
            foreach (self::literal($bootstrap, $name . '_references') as $key => $index) $value[$key] = $rows[$index];
        }
        return $value;
    }

    /**
     * Each route's styles by route condition, in order, as path, media and the link attributes the
     * loader tag filter gives that handle.
     *
     * @return array<string,list<array{0:string,1:string,2:array<string,mixed>}>>
     */
    public static function routes(string $bootstrap): array
    {
        $attributes = array();
        if (preg_match('/^\$blocks_engine_stylesheet_attribute_bodies = (.*?\n\));\n\$blocks_engine_stylesheet_attributes = (.*?\n\));$/ms', $bootstrap, $match)) {
            $bodies = eval('return ' . $match[1] . ';');
            $attributes = array_map(static fn(int $index): array => $bodies[$index], eval('return ' . $match[2] . ';'));
        }
        $sequences = self::registry($bootstrap, 'blocks_engine_style_sequences');
        $routes = array();
        preg_match_all('/^    if \( (.+) \) \$blocks_engine_style_routes\[\] = (\[[^\n]+\]);$/m', $bootstrap, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $condition, $route]) {
            [$index, $handles] = eval('return ' . $route . ';');
            $handles = explode(' ', $handles);
            $styles = array();
            foreach ($sequences[$index] as $position => $style) $styles[] = array($style[0], $style[1], $attributes['blocks-engine-instance-' . $handles[$position]] ?? array());
            $routes[$condition] = $styles;
        }
        return $routes;
    }

    private static function literal(string $bootstrap, string $name): array
    {
        if (!preg_match('/\\$' . $name . ' = (\\[[^\\n]*\\]);/', $bootstrap, $match)) throw new \RuntimeException('Missing bootstrap registry: ' . $name);
        return eval('return ' . $match[1] . ';');
    }

    public static function expand(string $bootstrap): string
    {
        if (!str_contains($bootstrap, '$blocks_engine_style_sequences = ')) return $bootstrap;
        $sequences = self::registry($bootstrap, 'blocks_engine_style_sequences');
        // Route selection runs ahead of every enqueue; each selected route's
        // calls load where the enqueue loop stands in the cascade.
        $blocks = array();
        $bootstrap = preg_replace_callback('/^    if \( (.+) \) \$blocks_engine_style_routes\[\] = (\[[^\n]+\]);\n/m', static function (array $match) use ($sequences, &$blocks): string {
            [$index, $handles] = eval('return ' . $match[2] . ';');
            $handles = explode(' ', $handles);
            $lines = array('    if ( ' . $match[1] . ' ) {', '        $blocks_engine_route_styles = true;');
            foreach ($sequences[$index] as $position => $style) $lines[] = '        wp_enqueue_style( ' . var_export('blocks-engine-instance-' . $handles[$position], true) . ', get_theme_file_uri( ' . var_export($style[0], true) . ' ), array(), null, ' . var_export($style[1], true) . ' );';
            $lines[] = '    }';
            $blocks[] = implode("\n", $lines);
            return '';
        }, $bootstrap) ?? $bootstrap;
        $loop = '/^    foreach \( \$blocks_engine_style_routes as \[\$sequence, \$handles\] \) \{\n(?:        [^\n]*\n)+    \}$/m';
        return preg_replace_callback($loop, static fn(): string => implode("\n", $blocks), $bootstrap, 1) ?? $bootstrap;
    }
}
