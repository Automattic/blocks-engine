<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A search row that draws its magnifier beside the input and never displays
// its submit. The drawn icon becomes core/search's icon button.
$case = $argv[1] ?? '';
$css = 'body{margin:0;font:14px/21px Arial}div{margin:0;padding:0;border:0;outline:0;background:0 0}'
    . '.bar{--submit:none;--dir:' . ('left' === $case ? 'row' : 'row-reverse') . ';--glyph:237,31,107;width:170px;height:25px;margin:20px}'
    . '.bar:hover{--glyph:13,97,119}form{width:100%;height:100%;display:flex;overflow:hidden}'
    . '.row{display:flex;flex-grow:1;align-items:center;overflow:hidden;flex-direction:var(--dir)}'
    . '.gap{width:5px;flex-shrink:0}.icon{color:rgb(var(--glyph));display:flex}.glyph{width:14px;height:14px;flex-shrink:0}.glyph svg{display:block}'
    . '.field{width:100%;height:100%;display:flex;margin-inline-start:5px;margin-inline-end:42px}'
    . '.entry{width:100%;flex:1;margin:0;padding:0;border:0;background:transparent;color:#000;font:inherit;box-sizing:border-box}'
    . '.go{display:' . ('shown' === $case ? 'block' : 'var(--submit)') . ';background:#000;color:#fff}';
$svg = '<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" viewBox="0 0 14 14"><path fill="currentColor" d="M0 0h14v14H0z"/></svg>';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><div class="bar"><form role="search" action="/find"><div class="row">'
    . '<div class="gap"></div><div class="icon"><div class="glyph search-glyph">' . $svg . '</div></div>'
    . '<div class="field"><input class="entry" type="search" name="q" placeholder="Search..." aria-label="Search..."></div>'
    . '<button class="go" type="submit" aria-label="Find it"><div class="glyph search-glyph">' . $svg . '</div></button>'
    . '</div></form></div></body></html>';
if (in_array($case, ['label', 'narrow'], true)) {
    // The submit's own label draws the icon, before the input by `order` only,
    // and page rules paint it. Capture records that the submit never renders.
    $state = static fn (string $type, array $extra): string => ' data-blocks-engine-capture-native-control-state="'
        . htmlspecialchars(json_encode(['version' => 1, 'kind' => 'input', 'type' => $type, 'value' => ''] + $extra, JSON_THROW_ON_ERROR)) . '"';
    $css = 'body{margin:0;font:14px/21px Arial}.bar{width:250px;margin:20px}form{display:flex}.go{display:flex;align-items:center;flex:0 0 auto;height:48px;order:0}'
        . '.go input[type=submit]{display:none}.glyph{box-sizing:content-box;width:24px;height:24px;padding:12px 8px;fill:rgb(237,31,107)}'
        . '.field{flex:1 1 auto;order:1}.entry{box-sizing:border-box;width:100%;height:48px;margin:0;padding:0 8px;border:0;background:none;font:inherit}'
        . ('narrow' === $case ? '@media (max-width:600px){.glyph{fill:rgb(13,97,119)}}' : '');
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><div class="bar"><form action="/find">'
        . '<div class="field"><input class="entry" name="q" placeholder="Search..." aria-label="Search..."' . $state('text', []) . '></div>'
        . '<label class="go"><input type="submit" aria-label="Find it"' . $state('submit', ['rendered' => false]) . '>'
        . '<svg class="glyph search-glyph" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></label>'
        . '</form></div></body></html>';
}
$result = (new ArtifactCompiler())->compile(['files' => [['path' => 'index.html', 'kind' => 'html', 'content' => $html]]])->toArray();
$stylesheet = '';
foreach ($result['assets'] ?? [] as $asset) {
    if (str_ends_with($asset['path'] ?? '', '.css')) $stylesheet .= $asset['content'] . "\n";
}
if (in_array('--json', $argv, true)) {
    echo json_encode(['src' => $html, 'html' => $result['serialized_blocks'], 'css' => $stylesheet], JSON_THROW_ON_ERROR);
    return;
}
$check = static function (bool $ok, string $what) use ($result, $stylesheet): void {
    if (!$ok) throw new RuntimeException($what . "\n" . $result['serialized_blocks'] . "\n" . $stylesheet);
};
$check(1 === preg_match('/<!-- wp:search (.*?) \/-->/s', $result['serialized_blocks'], $match), 'Expected native search');
$attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
$check('button-outside' === $attrs['buttonPosition'], 'Expected a button');
$check(!str_contains($result['serialized_blocks'], 'wp:html'), 'Expected no fallback');
$button = '/wp-block-search__button[^{}]*\{[^{}]*';
if ('shown' === $case) {
    $check(!str_contains($stylesheet, 'mask:url('), 'A displayed submit keeps its own presentation');
} else {
    $check(true === ($attrs['buttonUseIcon'] ?? null) && 'Find it' === $attrs['buttonText'], 'Expected an icon button named by the submit');
    if ('narrow' === $case) {
        $check(1 === preg_match('/@media \(max-width:600px\)\s*\{[^{}]*wp-block-search__button[^{}]*::before\s*\{\s*background:\s*rgb\(13,97,119\)/', $stylesheet), 'A media query recolours the glyph');
    }
    if ('label' === $case) {
        $check(1 === preg_match('/wp-block-search__button[^{}]*::before\s*\{[^{}]*background:\s*url\([^)]*fill[^)]*237/', $stylesheet), 'The page colour is baked into the glyph');
    }
    if (in_array($case, ['label', 'narrow'], true)) {
        echo "Search drawn icon passed.\n";
        return;
    }
    $check(1 === preg_match($button . 'color:\s*rgb\(var\(--glyph\)\)/', $stylesheet), 'The icon colour reaches the button');
    $check(1 !== preg_match($button . 'display:\s*var\(--submit\)/', $stylesheet), 'The hidden submit does not hide the button');
    $check(1 === preg_match('/wp-block-search__button[^{}]*::before\s*\{[^{}]*mask:\s*url\(/', $stylesheet), 'The source glyph paints the button');
}
echo "Search drawn icon passed.\n";
