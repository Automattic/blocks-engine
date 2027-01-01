<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$source = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Sprite</title><style>
.btn{display:inline-flex;align-items:center;gap:8px;padding:8px 16px;background:#333;color:#fff;text-decoration:none}
.btn svg{width:16px;height:16px;fill:currentColor}
</style></head><body>
<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 40 40" display="none" width="0" height="0"><symbol id="icon-arrow" viewBox="0 0 40 40"><path d="M17 5l13 14-13 14-3-3 11-11-11-11z"></path></symbol></svg>
<main><p><a class="btn" href="#about"><svg><use xlink:href="#icon-arrow"></use></svg><span>About</span></a></p></main>
</body></html>
HTML;
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$clippedSprite = str_replace(
    array('</style>', 'viewBox="0 0 40 40" display="none" width="0" height="0"'),
    array('.icon-library{position:absolute;clip-path:inset(50%)}</style>', 'class="icon-library" aria-hidden="true"'),
    $source
);
foreach (array($source, $clippedSprite, str_replace('xlink:href=', 'href=', $source), str_replace('<symbol ', '<defs><symbol ', str_replace('</symbol>', '</symbol></defs>', $source))) as $html) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $markup = $result['serialized_blocks'];
    $assert(!str_contains($markup, '<!-- wp:html'), 'A materialized symbol sprite must emit zero core/html blocks.');
    $assert(!str_contains($markup, '<!-- wp:custom/svg-artwork'), 'The dead sprite carrier must emit no artwork block.');
    $assert(1 === preg_match('/<a\b[^>]*href="#about"[^>]*>.*?<img\b[^>]*src="([^"]+)"[^>]*>.*?About.*?<\/a>/s', $markup, $match), 'The About button retains its arrow image.');
    $payload = '';
    foreach ($result['assets'] as $asset) {
        if ('svg' === ($asset['kind'] ?? null) || str_contains($asset['content'] ?? '', '<svg')) $payload .= $asset['content'] ?? '';
    }
    $assert(str_contains($payload, 'M17 5l13 14-13 14-3-3 11-11-11-11z'), 'The standalone icon retains the arrow path.');
    $assert(1 === preg_match('/<symbol\b[^>]*id="([^"]+)"[^>]*viewBox="0 0 40 40"/', $payload, $symbol), 'The copied symbol retains its viewport.');
    $assert(str_contains($payload, 'href="#' . $symbol[1] . '"'), 'The icon use resolves to its own copied symbol.');
}
// A use copy does not retire other consumers of the same definition.
foreach (array('<style>.btn{clip-path:url(#icon-arrow)}</style>', '<a href="#icon-arrow">Definition</a>', '<span aria-describedby="icon-arrow">Description</span>') as $consumer) {
    $html = str_replace('</body>', $consumer . '</body>', $source);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $assert(str_contains($result['serialized_blocks'], '<symbol id="icon-arrow"') || str_contains($result['serialized_blocks'], '<symbol id=\\"icon-arrow\\"'), 'Definitions still needed in-page retain their carrier.');
}
$linkedSprite = str_replace('</style>', '.btn{clip-path:url(#icon-arrow)}</style>', $clippedSprite);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $linkedSprite)))->toArray();
$assert(str_contains($result['serialized_blocks'], '/svg-artwork'), 'A clipped sprite with a document-level paint consumer keeps its carrier.');

$responsiveSprite = str_replace('</style>', '@media(min-width:50em){.icon-library{clip-path:none;position:static}}</style>', $clippedSprite);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $responsiveSprite)))->toArray();
$assert(str_contains($result['serialized_blocks'], '/svg-artwork'), 'A sprite that can take up space at another viewport keeps its carrier.');

// A hidden sprite may hold id-addressed nested SVG icons beside its symbols,
// with CSS-variable fills an image document cannot inherit. The sprite is
// still definitions-only storage. A used icon is copied like a symbol, its
// var() paint resolved from the custom properties set on the <use>.
$icon = '<svg id="tiktok-icon" width="24" height="24"><path style="fill:var(--icon-fill)" d="M12 2L2 22h20z"></path></svg>';
$sprite = '<svg xmlns="http://www.w3.org/2000/svg" style="display: none"><symbol id="alert" viewBox="0 0 24 24"><path d="M12 2L2 22h20z"></path></symbol>' . $icon . '</svg>';
$unused = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<body>' . $sprite . $sprite . '<main><p>Hi</p></main></body>')))->toArray();
$assert(!str_contains($unused['serialized_blocks'], '<!-- wp:html') && !str_contains($unused['serialized_blocks'], 'tiktok-icon'), "Unreferenced hidden sprites with nested icons emit nothing.");
$used = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<body>' . $sprite . '<main><p><a href="/t"><svg width="24" height="24"><use href="#tiktok-icon" style="--icon-fill: #5a4d49"></use></svg>TikTok</a></p></main></body>')))->toArray();
$usedSvg = implode('', array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), $used['assets']));
$assert(!str_contains($used['serialized_blocks'], '<!-- wp:html') && str_contains($usedSvg, 'id="tiktok-icon"') && str_contains($usedSvg, 'fill:#5a4d49'), "A used nested icon is copied with the <use>'s custom properties resolved.");

// One <defs> can hold every icon of a site. Each icon copies its own symbol and
// what that symbol paints with, however many other icons share the store.
$payloads = static function (int $others) use ($assert): array {
    $defs = '<linearGradient id="tones"><stop offset="0" stop-color="#c00"></stop></linearGradient><linearGradient id="sheen" href="#tones"></linearGradient>'
        . '<symbol id="mail" viewBox="0 0 20 20"><path fill="url(#sheen)" d="M1 1h18v18H1z"></path></symbol><symbol id="call" viewBox="0 0 20 20"><path fill="url(&quot;#sheen&quot;)" d="M2 2h16v16H2z"></path></symbol>';
    for ($index = 0; $index < $others; ++$index) $defs .= '<symbol id="other-' . $index . '" viewBox="0 0 20 20"><path d="M3 3h14v14H3z"></path></symbol>';
    $icon = static fn (string $id): string => '<svg width="20" height="20"><use href="#' . $id . '"></use></svg>';
    $html = '<!doctype html><html><head><title>Icons</title></head><body><svg style="display:none"><defs fill="#123456">' . $defs . '</defs></svg>'
        . '<header><nav><ul><li><a href="/mail">' . $icon('mail') . 'Mail</a></li><li><a href="/call">' . $icon('call') . 'Call</a></li></ul></nav></header>'
        . '<main><p><a href="/write">' . $icon('mail') . 'Write</a></p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = $images = '';
    foreach ($result['assets'] as $asset) {
        if ('css' === ($asset['kind'] ?? null)) $css .= $asset['content'] ?? '';
        elseif (str_contains($asset['content'] ?? '', '<svg')) $images .= $asset['content'];
    }
    preg_match_all('/leading-icon-[a-f0-9]+[^{]*\{[^}]*url\("data:image\/svg\+xml,([^"]*)"\)/', $css, $icons);
    $assert(2 === count($icons[1]) && '' !== $images, 'Both menu icons and the image icon are materialized.');
    return array(...array_map('rawurldecode', $icons[1]), $images);
};
$few = $payloads(2);
foreach (array('mail' => array($few[0], $few[2]), 'call' => array($few[1])) as $id => $icons) foreach ($icons as $payload) {
    $assert(1 === substr_count($payload, '<symbol') && str_contains($payload, '<symbol id="' . $id . '"'), "The {$id} icon copies only its own symbol: {$payload}");
    $assert(str_contains($payload, 'id="sheen"') && str_contains($payload, 'id="tones"') && str_contains($payload, '<defs fill="#123456">'), "The {$id} icon keeps the gradients its symbol reaches: {$payload}");
}
$assert($few === $payloads(20), 'Icons do not grow with the unrelated symbols in their store.');

// What an icon reaches is followed through every kind of local reference: style
// attributes, masks, filters, symbols nested in symbols, a second store, bare
// symbols, and references that form a cycle.
$copied = static function (string $sprite, string $id) use ($assert): array {
    $html = '<!doctype html><html><head><title>Icon</title><style>:root{--tone:#0a7}</style></head><body><svg style="display:none">' . $sprite . '</svg><main><p><a href="/a"><svg width="20" height="20"><use href="#' . $id . '"></use></svg>Go</a></p></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $svg = implode('', array_filter(array_column($result['assets'], 'content'), static fn ($content): bool => is_string($content) && str_contains($content, '<svg')));
    $assert('' !== $svg && !str_contains($result['serialized_blocks'], '<!-- wp:html'), "The {$id} icon is materialized as an image.");
    preg_match_all('/ id="([^"]+)"/', $svg, $ids);
    sort($ids[1]);
    return array($ids[1], $svg);
};
$shape = '<path d="M1 1h18v18H1z"></path>';
$unrelated = '<symbol id="unrelated" viewBox="0 0 20 20">' . $shape . '</symbol>';
foreach (array(
    'style, mask and filter' => array('<defs><clipPath id="cut">' . $shape . '</clipPath><mask id="veil">' . $shape . '</mask><filter id="soft"><feGaussianBlur stdDeviation="1"></feGaussianBlur></filter><symbol id="a" viewBox="0 0 20 20"><g style="clip-path:url(&quot;#cut&quot;)" mask="url(#veil)" filter="url(#soft)">' . $shape . '</g></symbol>' . $unrelated . '</defs>', array('a', 'cut', 'soft', 'veil')),
    'nested definitions' => array('<defs><symbol id="a" viewBox="0 0 20 20"><defs><linearGradient id="own"><stop stop-color="#c00"></stop></linearGradient></defs><path fill="url(#own)" d="M1 1h18v18H1z"></path></symbol>' . $unrelated . '</defs>', array('a', 'own')),
    'nested target' => array('<defs><symbol id="outer" viewBox="0 0 20 20"><g id="a">' . $shape . '</g></symbol>' . $unrelated . '</defs>', array('a', 'outer')),
    'second store' => array('<defs><symbol id="a" viewBox="0 0 20 20"><path fill="url(#far)" d="M1 1h18v18H1z"></path></symbol></defs><defs><linearGradient id="far"><stop stop-color="#c00"></stop></linearGradient>' . $unrelated . '</defs>', array('a', 'far')),
    'bare symbols' => array('<symbol id="a" viewBox="0 0 20 20"><use href="#base"></use></symbol><symbol id="base" viewBox="0 0 20 20">' . $shape . '</symbol>' . $unrelated, array('a', 'base')),
    'cycle' => array('<defs><symbol id="a" viewBox="0 0 20 20"><use href="#b"></use>' . $shape . '</symbol><symbol id="b" viewBox="0 0 20 20"><use href="#a"></use></symbol>' . $unrelated . '</defs>', array('a', 'b')),
) as $case => [$sprite, $expected]) {
    [$ids, $svg] = $copied($sprite, 'a');
    $assert($expected === $ids, "{$case}: expected " . implode(',', $expected) . " in {$svg}");
}
[, $toned] = $copied('<defs fill="var(--tone)"><symbol id="a" viewBox="0 0 20 20"><path fill="var(--tone)" d="M1 1h18v18H1z"></path></symbol></defs>', 'a');
$assert(str_contains($toned, '<defs fill="#0a7">') && !str_contains($toned, 'var('), "Custom properties resolve on the store and its entries: {$toned}");

echo "Symbol sprite contract passed.\n";
