<?php
declare(strict_types=1);

/**
 * A source <button> whose author states only some padding sides keeps the
 * user-agent padding (`1px 6px`) on the others. Measured in Chromium against
 * the source document: a `py-*`-only button in a flex row hugs its label plus
 * 6px on each side, so the import must be as wide. A button whose author states
 * no padding at all (a flex nav of plain buttons) keeps `1px 6px` on every side
 * instead of taking the theme's button padding. A reset that zeroes the padding
 * keeps the zero, and padding stated only under a media query keeps its rule.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0;font:16px/1.5 sans-serif}main{padding:0 24px}'
    . '.flex{display:flex}.gap-3{gap:12px}.py-3{padding-top:14px;padding-bottom:14px}.rounded{border-radius:12px}';
$row = '<div class="flex gap-3"><button type="button" class="py-3 rounded">Registrar</button><button type="button" class="py-3 rounded">Empezar</button></div>';
$navCss = 'body{margin:0;font:16px/1.5 sans-serif}.flex{display:flex}.gap-5{gap:20px}.text-xs{font-size:12px}.hover\\:text-green:hover{color:green}';
$nav = '<nav class="flex gap-5 text-xs"><button class="hover:text-green">Programs</button><button class="hover:text-green">News</button><button class="hover:text-green">Gallery</button></nav>';
// Rows: name => [source CSS, source body, measured label, source inline padding].
$cases = array(
    'unstated sides keep the user-agent padding' => array($css, $row, 'Empezar', '6px'),
    'a padding reset keeps the unstated sides at zero' => array('button{padding:0}' . $css, $row, 'Empezar', '0px'),
    'a button with no authored padding keeps the user-agent padding' => array($navCss, $nav, 'News', '6px'),
    'padding stated only under a media query keeps its rule' => array($navCss . '@media (max-width:600px){.hover\\:text-green{padding:4px 20px}}', $nav, 'News', '20px'),
);

// Core's button rules that reach a native button link.
$coreCss = '.wp-block-button__link{align-content:center;box-sizing:border-box;cursor:pointer;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . ':where(.wp-block-button__link){border-radius:9999px;box-shadow:none;padding:calc(.667em + 2px) calc(1.333em + 2px);text-decoration:none}'
    . '.wp-block-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}';

$frames = array();
foreach ($cases as $name => [$sourceCss, $body, $label]) {
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page, 'site.css' => $sourceCss)))->toArray();
    if (! in_array($result['status'] ?? '', array('success', 'success_with_warnings'), true)) throw new RuntimeException($name . ': the fixture compiles: ' . json_encode($result['errors'] ?? null));
    $markup = (string) ($result['serialized_blocks'] ?? '');
    if (! str_contains($markup, 'wp-block-button__link') || ! str_contains($markup, $label)) throw new RuntimeException($name . ': the button imports as a native core/button: ' . $markup);
    $sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        $placement = (string) ($asset['stylesheet_placement'] ?? 'author');
        $sheets[isset($sheets[$placement]) ? $placement : 'author'] .= (string) ($asset['content'] ?? '') . "\n";
    }
    $frames[$name] = array(
        'source' => '<!doctype html><html><head><style>' . $sourceCss . '</style></head><body><main>' . $body . '</main></body></html>',
        'label' => $label,
        'import' => '<!doctype html><html><head><style>body{margin:0}</style><style>' . $coreCss . '</style><style>' . $sheets['before-author'] . $sheets['author'] . $sheets['after-author'] . '</style></head><body>' . $markup . '</body></html>',
    );
}

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

$scratch = sys_get_temp_dir() . '/button-ua-padding-' . bin2hex(random_bytes(6));
mkdir($scratch);
$page = $scratch . '/page.html';
$html = '<!doctype html><body style="margin:0">';
foreach ($frames as $frame) {
    foreach (array('source', 'import') as $side) {
        $html .= '<iframe data-label="' . htmlspecialchars($frame['label'], ENT_QUOTES) . '" style="display:block;width:390px;height:120px;border:0" srcdoc="' . htmlspecialchars($frame[$side], ENT_QUOTES) . '"></iframe>';
    }
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('body > iframe')].map(frame => {
        const doc = frame.contentDocument;
        const control = [...doc.querySelectorAll('button')].find(button => button.textContent.trim() === frame.dataset.label);
        return { width: Math.round(control.getBoundingClientRect().width), paddingLeft: getComputedStyle(control).paddingLeft, paddingRight: getComputedStyle(control).paddingRight };
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::command($browser) . ' --window-size=390,800 --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return button measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach ($cases as $name => [, , , $padding]) {
        $source = $measurements[$index++];
        $import = $measurements[$index++];
        if ($padding !== $source['paddingLeft']) throw new RuntimeException($name . ': fixture premise: ' . json_encode($source));
        if ($source !== $import) {
            throw new RuntimeException($name . ': ' . json_encode(array('source' => $source, 'import' => $import)));
        }
        echo "PASS: {$name} (width {$import['width']}, padding {$import['paddingLeft']})\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
