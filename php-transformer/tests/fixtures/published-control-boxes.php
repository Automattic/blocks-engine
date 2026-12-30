<?php
declare(strict_types=1);

/**
 * Model RuntimeAttributesRuntime on serialized blocks: each core group holding
 * a control box is published as its source element with its source attributes,
 * and with the engine classes the block carries when `$engineClasses` is set.
 */
function published_control_boxes(string $markup, bool $engineClasses = false): string
{
    $tokens = preg_split('/(<!-- \/?wp:.*?-->)/s', $markup, -1, PREG_SPLIT_DELIM_CAPTURE);
    $open = array();
    foreach ($tokens as $index => $token) {
        if (!str_starts_with($token, '<!-- wp:') && !str_starts_with($token, '<!-- /wp:') || str_ends_with($token, '/-->')) continue;
        if (str_starts_with($token, '<!-- wp:')) {
            $open[] = $index;
            continue;
        }
        $start = array_pop($open);
        preg_match('/\{.*\}/s', $tokens[$start], $json);
        $attrs = json_decode($json[0] ?? '{}', true);
        $box = $attrs['metadata']['blocksEngineControlBox'] ?? null;
        if (!is_array($box)) continue;
        $tag = $attrs['metadata']['blocksEngineControlTagName'] ?? $attrs['tagName'] ?? 'div';
        if ($engineClasses) {
            preg_match_all('/(?<=\s|^)(?:blocks-engine-|be-inline-geometry-)\S+/', $attrs['className'] ?? '', $markers);
            $box['class'] = trim(($box['class'] ?? '') . ' ' . implode(' ', $markers[0]));
        }
        $html = '<' . $tag;
        foreach ($box as $name => $value) $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
        $tokens[$start + 1] = preg_replace_callback('/^\s*<\w+[^>]*>/', static fn (): string => $html . '>', $tokens[$start + 1], 1);
        $tokens[$index - 1] = preg_replace('/<\/\w+>\s*$/', '</' . $tag . '>', $tokens[$index - 1], 1);
    }

    return implode('', $tokens);
}
