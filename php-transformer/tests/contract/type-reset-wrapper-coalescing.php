<?php
declare(strict_types=1);

/**
 * #6126: a classless div kept only because a type reset
 * (`div{vertical-align:baseline;background:0 0;border:0;outline:0;margin:0;padding:0}`)
 * reaches it adds a Group level around an icon. The reset states only
 * initial, unpainted values, so the wrapper coalesces into the icon and the
 * nesting depth drops by one. A wrapper whose background paints keeps its
 * Group.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) {
        fwrite(STDERR, "type-reset-wrapper-coalescing: {$message}\n");
        exit(1);
    }
};
$compile = static function (string $css): string {
    $html = '<!doctype html><html><head><link rel="stylesheet" href="s.css"></head><body><main>'
        . '<a class="action" href="/details/"><span class="label">Details</span><div class="icon">'
        . '<div><svg viewBox="0 0 20 20" width="20" height="20"><path d="M0 0h20v20H0Z"/></svg></div>'
        . '</div></a></main></body></html>';
    return (string) (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
            array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        ),
    ))->toArray()['serialized_blocks'];
};
$depth = static function (string $markup): int {
    $depth = 0;
    $max = 0;
    preg_match_all('/<!--\s+(\/)?wp:[a-z0-9\/-]+(?:\s+\{.*?\})?\s*(\/)?-->/s', $markup, $tokens, PREG_SET_ORDER);
    foreach ($tokens as $token) {
        if ('/' === ($token[1] ?? '')) {
            --$depth;
            continue;
        }
        $max = max($max, ++$depth);
        if ('/' === ($token[2] ?? '')) --$depth;
    }
    return $max;
};

$icon = '.icon{display:block;width:20px;height:20px}.icon svg{display:block}';
$reset = 'div{vertical-align:baseline;background:0 0;border:0;outline:0;margin:0;padding:0}';
$withReset = $compile($reset . $icon);
$withoutReset = $compile($icon);
$assert(str_contains($withReset, '<!-- wp:image') && str_contains($withReset, 'inline-svg-'), 'the icon stays a native image of its SVG');
$assert(str_contains($withReset, 'href="/details/"'), 'the link stays editable');
$assert($depth($withReset) === $depth($withoutReset), 'a type reset must not keep a Group level around the icon: ' . $depth($withReset) . ' vs ' . $depth($withoutReset));

$painted = $compile('div{vertical-align:baseline;background:#c00;border:0;outline:0;margin:0;padding:0}' . $icon);
$assert($depth($painted) === $depth($withReset) + 1, 'a wrapper that paints a background keeps its Group');

echo "type-reset-wrapper-coalescing: ok\n";
