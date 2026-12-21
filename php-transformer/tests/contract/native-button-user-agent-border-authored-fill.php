<?php
declare(strict_types=1);

/**
 * A source <button> whose author states its fill (and corners) but no border
 * keeps the user-agent border (`2px outset buttonborder`). Measured in
 * Chromium against the source document: the button is 4px wider and taller
 * than its label and padding, so the import must be as large and keep the
 * same border. A border reset keeps the zero border.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0;font:16px/1.5 sans-serif}main{padding:0 24px}'
    . '.flex{display:flex}.gap-2{gap:8px}.px-3{padding-left:10px;padding-right:10px}.py-1{padding-top:4px;padding-bottom:4px}'
    . '.rounded-lg{border-radius:8px}.bg-amber{background-color:#fbbf24}.bg-sand{background-color:#fde68a}.text-dark{color:#022c22}';
$row = '<div class="flex gap-2"><button type="button" class="px-3 py-1 rounded-lg bg-amber text-dark">Sign in</button><button type="button" class="px-3 py-1 bg-sand text-dark">Register</button></div>';
// Rows: name => [source CSS, measured label, source border-top-width].
$cases = array(
    'an authored fill and radius keep the user-agent border' => array($css, 'Sign in', '2px'),
    'an authored fill alone keeps the user-agent border' => array($css, 'Register', '2px'),
    'a border reset keeps the zero border' => array('button{border:0}' . $css, 'Sign in', '0px'),
);

// Core's button rules that reach a native button link.
$coreCss = '.wp-block-button__link{align-content:center;box-sizing:border-box;cursor:pointer;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . ':where(.wp-block-button__link){border-radius:9999px;box-shadow:none;padding:calc(.667em + 2px) calc(1.333em + 2px);text-decoration:none}'
    . ':where(.wp-block-button__link){border-width:0;border-style:none}'
    . '.wp-block-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}';

$frames = array();
foreach ($cases as $name => [$sourceCss, $label]) {
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>' . $row . '</main></body></html>';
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
        'source' => '<!doctype html><html><head><style>' . $sourceCss . '</style></head><body><main>' . $row . '</main></body></html>',
        'label' => $label,
        'import' => '<!doctype html><html><head><style>body{margin:0}</style><style>' . $coreCss . '</style><style>' . $sheets['before-author'] . $sheets['author'] . $sheets['after-author'] . '</style></head><body>' . $markup . '</body></html>',
    );
}

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

$scratch = sys_get_temp_dir() . '/button-ua-border-' . bin2hex(random_bytes(6));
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
        const style = getComputedStyle(control);
        const box = control.getBoundingClientRect();
        return { width: Math.round(box.width), height: Math.round(box.height), border: style.borderTopWidth + ' ' + style.borderTopStyle + ' ' + style.borderTopColor, radius: style.borderTopLeftRadius };
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::command($browser) . ' --window-size=390,800 --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return button measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach ($cases as $name => [, , $borderWidth]) {
        $source = $measurements[$index++];
        $import = $measurements[$index++];
        if (! str_starts_with($source['border'], $borderWidth . ' ')) throw new RuntimeException($name . ': fixture premise: ' . json_encode($source));
        if ($source !== $import) {
            throw new RuntimeException($name . ': ' . json_encode(array('source' => $source, 'import' => $import)));
        }
        echo "PASS: {$name} ({$import['width']}x{$import['height']}, border {$import['border']})\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
