<?php
declare(strict_types=1);

/**
 * A rule nested in a style rule (`.stack{& > p{margin-bottom:16px}}`) styles
 * the elements it selects, not the element matching its parent selector. The
 * nested rule's declarations must not become the parent's own: measured in
 * Chromium, the parent box keeps the source's zero margin, so the content
 * after it starts where it does in the source.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$base = 'body{margin:0;font:16px/1.5 sans-serif}'
    . '.card{background:#eee;padding:24px}.next{background:#ccc;margin:0}';
$body = '<main><div class="wrap"><div class="card stack"><p>One</p><p>Two</p></div></div><p class="next">After</p></main>';
// Rows: name => nested rule CSS for `.stack`.
$cases = array(
    'a nested child rule stays off its parent' => '.stack{& > p{margin-top:0;margin-bottom:16px;}}',
    'a declaration after a nested rule still applies to the parent' => '.stack{& > p{margin-bottom:16px}margin-bottom:8px}',
);

$frames = array();
foreach ($cases as $name => $nested) {
    $sourceCss = $base . $nested;
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body>' . $body . '</body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page, 'site.css' => $sourceCss)))->toArray();
    if (! in_array($result['status'] ?? '', array('success', 'success_with_warnings'), true)) throw new RuntimeException($name . ': the fixture compiles: ' . json_encode($result['errors'] ?? null));
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        $placement = (string) ($asset['stylesheet_placement'] ?? 'author');
        $sheets[isset($sheets[$placement]) ? $placement : 'author'] .= (string) ($asset['content'] ?? '') . "\n";
    }
    $frames[$name] = array(
        'source' => '<!doctype html><html><head><style>' . $sourceCss . '</style></head><body>' . $body . '</body></html>',
        'import' => '<!doctype html><html><head><style>body{margin:0}</style><style>' . $sheets['before-author'] . $sheets['author'] . $sheets['after-author'] . '</style></head><body>' . $markup . '</body></html>',
    );
}

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

$scratch = sys_get_temp_dir() . '/nested-child-rule-' . bin2hex(random_bytes(6));
mkdir($scratch);
$page = $scratch . '/page.html';
$html = '<!doctype html><body style="margin:0">';
foreach ($frames as $frame) {
    foreach (array('source', 'import') as $side) {
        $html .= '<iframe style="display:block;width:390px;height:240px;border:0" srcdoc="' . htmlspecialchars($frame[$side], ENT_QUOTES) . '"></iframe>';
    }
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('body > iframe')].map(frame => {
        const doc = frame.contentDocument;
        const card = doc.querySelector('.card');
        const second = [...card.querySelectorAll('p')].find(p => p.textContent.trim() === 'Two');
        const next = [...doc.querySelectorAll('p')].find(p => p.textContent.trim() === 'After');
        return {
            cardHeight: Math.round(card.getBoundingClientRect().height),
            cardMarginBottom: getComputedStyle(card).marginBottom,
            secondTop: Math.round(second.getBoundingClientRect().top),
            nextTop: Math.round(next.getBoundingClientRect().top),
        };
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::command($browser) . ' --window-size=390,900 --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach (array_keys($cases) as $name) {
        $source = $measurements[$index++];
        $import = $measurements[$index++];
        if ($source !== $import) {
            throw new RuntimeException($name . ': ' . json_encode(array('source' => $source, 'import' => $import)));
        }
        echo "PASS: {$name} (card {$import['cardHeight']}px, margin-bottom {$import['cardMarginBottom']}, next at {$import['nextTop']}px)\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
