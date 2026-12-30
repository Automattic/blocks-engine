<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Issue #8487: the empty label does not emit an inner block, but the
// whitespace between the remaining inline-block links still has to render.
$head = '<!doctype html><html><head><meta charset="utf-8">';
$body = <<<'HTML'
<div class="footer"><span class="labels"><span class="label-prefix"></span>
<a href="/ai" rel="tag">AI</a>
<a href="/images" rel="tag">AI Image Generation</a>
<a href="/blog" rel="tag">Blog</a>
</span></div>
HTML;
$css = 'body{margin:0;font:16px/20px Arial,sans-serif}.footer{padding:0 12px;max-width:55vw}'
    . '.labels{display:inline-block}'
    . '.labels a{display:inline-block;background:#000;color:#fff;border:1px solid #000;border-radius:15px;margin:4px 4px 4px 0;padding:3px 8px}';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $head . '<link rel="stylesheet" href="/source.css"></head><body>' . $body . '</body></html>', 'source.css' => $css),
))->toArray();
$source = $head . '<style>' . $css . '</style></head><body>' . $body . '</body></html>';
$sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
foreach ($result['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? '')) {
        $sheets[$asset['stylesheet_placement'] ?? 'author'] .= $asset['content'] . "\n";
    }
}
$coreCss = 'body .is-layout-flex{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}body .is-layout-flex>*{margin:0}'
    . '.wp-block-buttons .wp-block-button__link{width:100%}'
    . '.wp-block-button__link{display:inline-block;height:100%;box-sizing:border-box;text-align:center;word-break:break-word}';
$rootClass = $result['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['root_attributes']['class'] ?? '';
$import = '<!doctype html><html class="' . htmlspecialchars($rootClass, ENT_QUOTES) . '"><head><meta charset="utf-8">'
    . '<style>' . $coreCss . implode("\n", $sheets) . '</style></head><body>' . $result['serialized_blocks'] . '</body></html>';

$chrome = HeadlessChrome::find(true);
$page = HeadlessChrome::tempDirectory() . '/inline-link-spaces-' . bin2hex(random_bytes(6)) . '.html';
$widths = array(390, 768, 1440);
try {
    $frames = '';
    foreach ($widths as $width) {
        foreach (array($source, $import) as $document) {
            $frames .= '<iframe style="display:block;border:0;width:' . $width . 'px;height:240px" srcdoc="' . htmlspecialchars($document, ENT_QUOTES) . '"></iframe>';
        }
    }
    file_put_contents($page, '<!doctype html><body>' . $frames . <<<'HTML'
<script>
addEventListener('load', () => {
    document.body.dataset.geometry = JSON.stringify([...document.querySelectorAll('iframe')].map(frame => {
        const doc = frame.contentDocument;
        return {
            text: doc.body.innerText.replace(/\s+/g, ' ').trim(),
            links: [...doc.querySelectorAll('a')].map(link => [link.getAttribute('href'), link.getBoundingClientRect().x]),
        };
    }));
});
</script>
HTML);
    $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-geometry="([^"]+)"/', $dom, $match)) {
        throw new RuntimeException('Chrome did not return inline-link measurements.');
    }
    $geometry = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    foreach ($widths as $i => $width) {
        [$expected, $actual] = array_slice($geometry, 2 * $i, 2);
        if ('AI AI Image Generation Blog' !== $expected['text'] || $expected['text'] !== $actual['text']
            || 3 !== count($expected['links']) || count($expected['links']) !== count($actual['links'])) {
            throw new RuntimeException($width . 'px inline-link text or count mismatch: ' . json_encode(array('source' => $expected, 'import' => $actual)));
        }
        foreach ($expected['links'] as $index => [$href, $x]) {
            [$actualHref, $actualX] = $actual['links'][$index];
            if ($href !== $actualHref || abs($x - $actualX) > 1) {
                throw new RuntimeException($width . 'px inline-link x mismatch for ' . $href . ': ' . $x . ' vs ' . $actualX);
            }
        }
    }
} finally {
    unlink($page);
}
echo "Inline-block links keep their visible separators and x positions.\n";
