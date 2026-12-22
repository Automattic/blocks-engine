<?php
declare(strict_types=1);

/**
 * A grid item is block-level whatever its display says: an `inline-flex` link
 * stretches to its grid cell and aligns its label there. Imported as a native
 * button it must do the same, with the display stated in a cascade layer that
 * Core's unlayered button rules beat. Measured against the source.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = '@layer utilities{body{margin:0;font:16px/1.5 sans-serif}.grid{display:grid;gap:12px}.start{justify-items:start}.self-start{justify-self:start}.row{display:flex}.mx-auto{margin-inline:auto}'
    . '.btn{display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;border:1px solid #333;background:#fff;color:#111;padding:12px 16px;text-decoration:none}'
    . '@media (min-width:640px){.two{grid-template-columns:repeat(2,minmax(0,1fr))}.sm-row{display:flex}}}';
$link = '<a class="btn" href="/design/">Design one like this</a>';
// Rows: name => [source body, frame width, whether the source link fills its cell].
$cases = array(
    'fills one column' => array('<div class="grid two"><p>One</p>' . $link . '</div>', 390, true),
    'fills one of two columns' => array('<div class="grid two"><p>One</p>' . $link . '</div>', 800, true),
    'hugs its label when the grid aligns items' => array('<div class="grid start"><p>One</p>' . $link . '</div>', 390, false),
    'hugs its label when it aligns itself' => array('<div class="grid"><p>One</p>' . str_replace('"btn"', '"btn self-start"', $link) . '</div>', 390, false),
    'hugs its label between auto margins' => array('<div class="grid"><p>One</p>' . str_replace('"btn"', '"btn mx-auto"', $link) . '</div>', 390, false),
    'hugs its label where the grid becomes a row' => array('<div class="grid sm-row"><p>One</p>' . $link . '</div>', 800, false),
    'hugs its label in a flex row' => array('<div class="row"><p>One</p>' . $link . '</div>', 390, false),
);
$coreCss = '.wp-block-button__link{align-content:center;box-sizing:border-box;cursor:pointer;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . '.wp-block-buttons>.wp-block-button{display:inline-block;margin:0}.wp-block-buttons .wp-block-button__link{width:100%}'
    . '.wp-block-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}';
$html = '<!doctype html><body style="margin:0">';
foreach ($cases as $name => [$body, $width]) {
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page, 'site.css' => $css)))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    if (! str_contains($markup, 'wp-block-button__link')) throw new RuntimeException($name . ': the link imports as a native button: ' . $markup);
    $sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        $placement = (string) ($asset['stylesheet_placement'] ?? 'author');
        $sheets[isset($sheets[$placement]) ? $placement : 'author'] .= (string) ($asset['content'] ?? '') . "\n";
    }
    $frames = array(
        '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>',
        '<!doctype html><html><head><style>body{margin:0}</style><style>' . $coreCss . '</style><style>' . implode('', $sheets) . '</style></head><body>' . $markup . '</body></html>',
    );
    foreach ($frames as $frame) $html .= '<iframe style="display:block;width:' . $width . 'px;height:160px;border:0" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>';
}
$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('iframe')].map(frame => {
        const link = frame.contentDocument.querySelector('a');
        const range = frame.contentDocument.createRange();
        range.selectNodeContents(link);
        return { width: Math.round(link.getBoundingClientRect().width), textX: Math.round(range.getBoundingClientRect().left) };
    }));
});</script>
HTML;
$file = sys_get_temp_dir() . '/inline-grid-control-' . bin2hex(random_bytes(6)) . '.html';
try {
    file_put_contents($file, $html);
    $dom = shell_exec(HeadlessChrome::command($browser) . ' --window-size=900,2000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return button measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $failures = array();
    foreach (array_keys($cases) as $index => $name) {
        [$source, $import] = array($measurements[2 * $index], $measurements[2 * $index + 1]);
        if ($cases[$name][2] !== ($source['width'] >= 250)) throw new RuntimeException($name . ': fixture premise: ' . json_encode($source));
        if (abs($source['width'] - $import['width']) > 1 || abs($source['textX'] - $import['textX']) > 1) $failures[] = $name . ': ' . json_encode(compact('source', 'import'));
    }
    if (array() !== $failures) throw new RuntimeException(implode(' ; ', $failures));
} finally {
    @unlink($file);
}
echo "inline-control-fills-grid-cell: ok\n";
