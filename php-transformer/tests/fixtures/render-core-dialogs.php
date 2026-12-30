<?php
/** Inspect the first dialog Group while preserving serialized editable children. */
function core_dialog_match(string $markup): array
{
    $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
    $find = static function (array $blocks) use (&$find, $runtime): array {
        foreach ($blocks as $block) {
            $shell = $block['attrs']['metadata']['blocksEngineDialog'] ?? null;
            if (is_array($shell)) {
                $attrs = $shell['attributes'];
                $binding = array('dialogId' => $attrs['id'] ?? '', 'triggerIds' => explode(' ', $attrs['data-blocks-engine-triggers'] ?? ''), 'closerIds' => explode(' ', $attrs['data-blocks-engine-closers'] ?? ''));
                $html = render_core_dialogs($runtime->serializeBlocks(array($block)));
                preg_match('/^(<[^>]*>)/', $html, $tag);
                return array($html, 'core/group', json_encode($binding), $tag[1] ?? '', $runtime->serializeBlocks($block['innerBlocks'] ?? array()));
            }
            if (array() !== ($found = $find($block['innerBlocks'] ?? array()))) return $found;
        }
        return array();
    };
    return $find($runtime->parseBlocks($markup));
}

/** Render Group shells and control boxes for render-free browser fixtures. */
function render_core_dialogs(string $markup): string
{
    $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
    $render = static function (array $blocks) use (&$render): string {
        $html = '';
        foreach ($blocks as $block) {
            $content = ''; $index = 0;
            foreach ($block['innerContent'] ?? array($block['innerHTML'] ?? '') as $chunk) {
                $content .= null === $chunk ? $render(array($block['innerBlocks'][$index++])) : $chunk;
            }
            $shell = $block['attrs']['metadata']['blocksEngineDialog'] ?? null;
            if (is_array($shell) && !empty($shell['adopt'])) {
                // An adopted panel is the dialog: its bindings join its own tag.
                if (empty($shell['self'])) $content = preg_replace('/^<div\b[^>]*>\s*(.*)<\/div>$/s', '$1', $content) ?? $content;
                $content = preg_replace_callback('/^<([a-z][a-z0-9-]*)\b([^>]*?)>(.*)$/s', static function (array $match) use ($shell): string {
                    $added = '';
                    foreach ($shell['attributes'] as $name => $value) if (1 !== preg_match('/\s' . preg_quote($name, '/') . '\s*=/i', $match[2])) $added .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                    return '<' . $match[1] . $match[2] . $added . '>' . $match[3];
                }, $content) ?? $content;
            } elseif (is_array($shell)) {
                $opening = '<' . $shell['tagName'];
                foreach ($shell['attributes'] as $name => $value) $opening .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                $opening .= '>';
                if (!empty($shell['addCloseButton'])) $opening .= '<button type="button" data-blocks-engine-dialog-close="added" aria-label="Close">&times;</button>';
                $content = preg_replace('/^<div\b[^>]*>(.*)<\/div>$/s', $opening . '$1</' . $shell['tagName'] . '>', $content);
            }
            $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? null;
            if (is_array($box)) {
                // A control box publishes as its source element, keeping the
                // engine classes its group saved.
                $tag = $block['attrs']['metadata']['blocksEngineControlTagName'] ?? 'div';
                preg_match_all('/\b(?:blocks-engine|be-inline-geometry)-[\w-]+/', (string) ($block['attrs']['className'] ?? ''), $markers);
                $box['class'] = trim(implode(' ', array_merge(array($box['class'] ?? ''), $markers[0])));
                $opening = '<' . $tag;
                foreach ($box as $name => $value) $opening .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                $content = preg_replace_callback('/^<div\b[^>]*>(.*)<\/div>$/s', static fn (array $match): string => $opening . '>' . $match[1] . '</' . $tag . '>', $content) ?? $content;
            }
            // The runtime attributes filter publishes a Core Button's
            // dialog target on its outer wrapper, independently of its id.
            $target = $block['attrs']['metadata']['blocksEngineRuntimeAttributes']['aria-controls'] ?? null;
            if ('core/button' === ($block['blockName'] ?? '') && is_string($target)) {
                $content = preg_replace_callback('/^<div\b/', static fn(array $match): string => $match[0] . ' aria-controls="' . htmlspecialchars($target, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"', $content) ?? $content;
            }
            $html .= $content;
        }
        return $html;
    };
    return $render($runtime->parseBlocks($markup));
}
