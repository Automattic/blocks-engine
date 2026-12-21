<?php
declare(strict_types=1);

/**
 * A source button that fills its column must fill it in the import, with its
 * centred label where the source put it (#7950). Measured in Chromium against
 * the source document.
 *
 * - A native <button> a column flex container stretches across its cross axis
 *   (auto width, `align-items: normal|stretch`) imports with both save
 *   wrappers flattened, so the link is the flex item. It must not take the
 *   layout-neutral `width:fit-content` reset. A control the column aligns to
 *   a keyword position keeps hugging its label.
 * - A `w-full` button whose block wrapper participates gets its width on that
 *   wrapper from the projected author rule. When the same rule also reaches a
 *   flattened control's link, the wrapper's inner carriers must still fill.
 *   The width is stated under complementary media conditions, as a whole-site
 *   capture splits a viewport-toggled class, so no resting width attribute
 *   sizes the button on its own.
 * - A `display:flex` button in a `flex-col sm:flex-row` row is stretched on
 *   phones only. It must fill the column there and hug its label above the
 *   breakpoint, where the row lays it out (#8496).
 * - A `display:flex` button in a column that becomes a grid on phones is a
 *   grid item there and fills its track (#8698).
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0;font:16px/1.5 sans-serif}main{padding:0 24px}'
    . '.flex{display:flex}.flex-col{flex-direction:column}.gap-4{gap:16px}.items-center{align-items:center}.justify-center{justify-content:center}.self-start{align-self:flex-start}'
    . '.flex-shrink-0{flex-shrink:0}.rounded-full{border-radius:9999px}.border-black{border:1px solid #000}.bg-white{background:#fff}'
    . '.px-6{padding-left:24px;padding-right:24px}.py-2{padding-top:8px;padding-bottom:8px}ul{margin:0}'
    . '.card{width:300px}.cart{height:34px;padding:0;border:1px solid #e32a99;background:#e32a99;color:#fff}'
    . '.btn{padding:16px 28px;border:0;background:#333;color:#fff}@media (min-width:640px){.sm\\:flex-row{flex-direction:row}}@media (max-width:640px){.max-sm\\:grid{display:grid}}'
    . '@media (max-width:640px){.w-full{width:100%}}@media not all and (max-width:640px){.w-full{width:100%}}';
$responsiveRow = '<div class="flex flex-col sm:flex-row gap-4"><button class="btn flex items-center justify-center"><span>Primero</span><i>&gt;</i></button><button class="btn flex items-center justify-center"><span>Segundo</span></button></div>';
$button = '<button class="flex-shrink-0 rounded-full border-black bg-white px-6 py-2">Cancelar</button>';
// Rows: name => [source body, measured label, whether the source button fills its column, frame width].
$cases = array(
    'column flex stretches an auto-width button' => array('<div class="flex flex-col gap-4"><ul><li>Uno</li></ul>' . $button . '</div>', 'Cancelar', true),
    'column flex centres its items' => array('<div class="flex flex-col items-center gap-4"><ul><li>Uno</li></ul>' . $button . '</div>', 'Cancelar', false),
    'button opts out with align-self' => array('<div class="flex flex-col gap-4"><ul><li>Uno</li></ul>' . str_replace('flex-shrink-0', 'flex-shrink-0 self-start', $button) . '</div>', 'Cancelar', false),
    'flex button fills a column that is one only on phones' => array($responsiveRow, 'Primero', true),
    'flex button hugs its label in the same row on wide screens' => array($responsiveRow, 'Primero', false, 800),
    'flex button fills the grid track its column becomes on phones' => array(str_replace('flex-col sm:flex-row', 'flex-col max-sm:grid', $responsiveRow), 'Primero', true),
    'full-width wrapper fill survives a shared link arm' => array(
        '<div class="card flex flex-col"><div class="w-full"><button class="cart flex w-full items-center justify-center rounded-full"><span>Añadir</span></button></div></div>'
            . '<div class="flex"><button class="w-full">Otro</button></div>',
        'Añadir',
        true,
    ),
);

// Core's button rules that reach a flattened native button link.
$coreCss = '.wp-block-button__link{align-content:center;box-sizing:border-box;cursor:pointer;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . ':where(.wp-block-button__link){border-radius:9999px;box-shadow:none;padding:calc(.667em + 2px) calc(1.333em + 2px);text-decoration:none}'
    . '.wp-block-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}';

$frames = array();
foreach ($cases as $name => $case) {
    [$body, $label] = $case;
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page, 'site.css' => $css)))->toArray();
    if (! in_array($result['status'] ?? '', array('success', 'success_with_warnings'), true)) throw new RuntimeException($name . ': the fixture compiles: ' . json_encode($result['errors'] ?? null));
    $markup = (string) ($result['serialized_blocks'] ?? '');
    if (! str_contains($markup, 'blocks-engine-layout-child-button') || ! str_contains($markup, 'wp-block-button__link')) throw new RuntimeException($name . ': the button imports as a flattened native core/button: ' . $markup);
    $sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        $placement = (string) ($asset['stylesheet_placement'] ?? 'author');
        $sheets[isset($sheets[$placement]) ? $placement : 'author'] .= (string) ($asset['content'] ?? '') . "\n";
    }
    if (! str_contains($markup, $label)) throw new RuntimeException($name . ': the label survives: ' . $markup);
    $frames[$name] = array(
        'source' => '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>',
        'label' => $label,
        'width' => $case[3] ?? 390,
        'import' => '<!doctype html><html><head><style>body{margin:0}</style><style>' . $coreCss . '</style><style>' . $sheets['before-author'] . $sheets['author'] . $sheets['after-author'] . '</style></head><body>' . $markup . '</body></html>',
    );
}

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

$scratch = sys_get_temp_dir() . '/column-flex-button-' . bin2hex(random_bytes(6));
mkdir($scratch);
$page = $scratch . '/page.html';
$html = '<!doctype html><body style="margin:0">';
foreach ($frames as $frame) {
    foreach (array('source', 'import') as $side) {
        $html .= '<iframe data-label="' . htmlspecialchars($frame['label'], ENT_QUOTES) . '" style="display:block;width:' . $frame['width'] . 'px;height:160px;border:0" srcdoc="' . htmlspecialchars($frame[$side], ENT_QUOTES) . '"></iframe>';
    }
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('body > iframe')].map(frame => {
        const doc = frame.contentDocument;
        const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
        let text = null;
        while (walker.nextNode()) if (walker.currentNode.textContent.trim() === frame.dataset.label) { text = walker.currentNode; break; }
        const control = text.parentElement.closest('button');
        const range = doc.createRange();
        range.selectNodeContents(text);
        return { width: Math.round(control.getBoundingClientRect().width), textX: Math.round(range.getBoundingClientRect().left) };
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::command($browser) . ' --window-size=800,2000 --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return button measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach ($cases as $name => [, , $stretches]) {
        $source = $measurements[$index++];
        $import = $measurements[$index++];
        if ($stretches !== ($source['width'] >= 250)) throw new RuntimeException($name . ': fixture premise: ' . json_encode($source));
        if (abs($source['width'] - $import['width']) > 1 || abs($source['textX'] - $import['textX']) > 1) {
            throw new RuntimeException($name . ': ' . json_encode(array('source' => $source, 'import' => $import)));
        }
        echo "PASS: {$name} (width {$import['width']}, text x {$import['textX']})\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
