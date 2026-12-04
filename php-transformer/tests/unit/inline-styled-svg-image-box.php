<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An inline <svg> lowered to core/image keeps its inline box the way an
// <img style> does: position, insets, opacity and z-index move to the figure
// and placement (transform, margins) to the image leaf, each SVG keyed by its
// own declarations (#7858).
$source = '<!doctype html><html><head><style>.hero{position:relative;min-height:300px;background:#7cc}</style></head><body>'
    . '<div class="hero">'
    . '<svg style="position:absolute;top:22px;left:5%;opacity:.92;z-index:1" width="150" height="70" viewBox="0 0 150 70" aria-hidden="true"><ellipse cx="75" cy="54" rx="72" ry="26" fill="white"/><ellipse cx="50" cy="40" rx="42" ry="30" fill="white"/></svg>'
    . '<svg style="position:absolute;top:55px;right:8%;opacity:.78;z-index:1" width="108" height="56" viewBox="0 0 108 56" aria-hidden="true"><ellipse cx="54" cy="42" rx="52" ry="18" fill="white"/></svg>'
    . '<svg style="position:absolute;bottom:30px;left:40%;opacity:.5;z-index:2;transform:rotate(-12deg);animation:drift 9s linear infinite" width="90" height="40" viewBox="0 0 90 40"><ellipse cx="45" cy="25" rx="44" ry="14" fill="white"/></svg>'
    . '<h1>Title</h1></div>'
    . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $source),
))->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'] ?? array(), static fn (mixed $asset): bool => is_array($asset) && 'css' === ($asset['kind'] ?? null))));
$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

// Every declaration a generated class gives an element, keyed by class.
$declarationsFor = static function (string $class) use ($css): string {
    preg_match_all('/([^{}]*)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $declarations = '';
    foreach ( $rules as $rule ) {
        if ( preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $rule[1]) ) {
            $declarations .= $rule[1] . '{' . str_replace(' !important', '', $rule[2]) . '}';
        }
    }
    return $declarations;
};

$assert(3 === preg_match_all('/<figure class="wp-block-image([^"]*)"><img\b/', $markup, $figures), 'Each SVG becomes a core/image figure: ' . $markup);
$expected = array(
    array('position:absolute', 'top:22px', 'left:5%', 'opacity:.92', 'z-index:1'),
    array('position:absolute', 'top:55px', 'right:8%', 'opacity:.78', 'z-index:1'),
    array('position:absolute', 'bottom:30px', 'left:40%', 'opacity:.5', 'z-index:2', 'transform:rotate(-12deg)'),
);
$geometry = array();
foreach ( $figures[1] as $index => $classes ) {
    $carried = '';
    foreach ( preg_split('/\s+/', trim($classes)) ?: array() as $class ) {
        if ( str_starts_with($class, 'be-inline-geometry-') ) {
            $carried .= $declarationsFor($class);
        }
    }
    $geometry[] = $carried;
    foreach ( $expected[$index] ?? array() as $declaration ) {
        $assert(str_contains($carried, $declaration), 'SVG ' . $index . ' keeps ' . $declaration . ': ' . $carried);
    }
}
$assert(count(array_unique($geometry)) === count($geometry), 'Each SVG gets its own geometry: ' . json_encode($geometry));
$assert(! str_contains($css, 'animation:drift'), 'The source animation stays dropped.');

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ( '' !== $chrome ) {
    $temporary = tempnam(sys_get_temp_dir(), 'svg-image-box-');
    $file = $temporary . '.html';
    $boxes = array();
    try {
        foreach ( array(array($source, '.hero > svg'), array('<style>' . $css . '</style>' . $markup, '.hero img')) as [$page, $selector] ) {
            $probe = '<script>addEventListener("load",()=>{document.body.dataset.boxes=JSON.stringify([...document.querySelectorAll(' . json_encode($selector) . ')].map(e=>{const r=e.getBoundingClientRect(),c=e.closest(".hero").getBoundingClientRect(),f=e.closest("figure"),o=+getComputedStyle(e).opacity;return [r.x-c.x,r.y-c.y,r.width,r.height,getComputedStyle(f||e).position,f?o*getComputedStyle(f).opacity:o]}))});</script>';
            file_put_contents($file, $page . $probe);
            $output = shell_exec(escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --dump-dom --virtual-time-budget=1000 --window-size=1200,900 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            preg_match('/data-boxes="([^"]+)"/', (string) $output, $match);
            $boxes[] = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        }
        $assert(is_array($boxes[0]) && is_array($boxes[1]) && 3 === count($boxes[0]) && 3 === count($boxes[1]), 'Chrome measures the source and compiled artwork: ' . json_encode($boxes));
        foreach ( $boxes[0] ?? array() as $index => $box ) {
            foreach ( array(0, 1, 2, 3) as $axis ) {
                $assert(isset($boxes[1][$index][$axis]) && abs($box[$axis] - $boxes[1][$index][$axis]) <= 2, 'Artwork ' . $index . ' keeps its source rect: ' . json_encode($boxes));
            }
            $assert('absolute' === ($boxes[1][$index][4] ?? null), 'Artwork ' . $index . ' stays out of flow: ' . json_encode($boxes));
            $assert(isset($boxes[1][$index][5]) && abs($box[5] - $boxes[1][$index][5]) < 0.01, 'Artwork ' . $index . ' keeps its opacity: ' . json_encode($boxes));
        }
    } finally {
        unlink($file);
        unlink($temporary);
    }
}

if ( $failures > 0 ) exit(1);
fwrite(STDOUT, "Inline-styled SVG image box passed.\n");
