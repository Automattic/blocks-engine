<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Issue #8450: the link's negative margins leave the parent strut taller
// than its margin box. Flex loses the strut and can collapse those margins.
$head = '<!doctype html><html><head><meta charset="utf-8">';
$body = '<main><div class="pager"><a class="action" href="/next">More posts</a></div>'
    . '<div class="pager"><a class="action" style="margin:-6px -4px -8px" href="/last">Last page</a></div></main>';
$css = 'body{margin:0;font:16px/19px Arial,sans-serif}main{padding-top:40px}'
    . '.pager{margin:32px 0;text-align:center}'
    . '.action{display:inline-block;font-size:14px;line-height:normal;margin:-8px;padding:8px;cursor:pointer;font-weight:700;border-radius:2px;text-transform:uppercase;text-decoration:none}'
    . '@media (min-width:768px){.pager{line-height:24px}}';
$source = $head . '<link rel="stylesheet" href="/source.css"></head><body>' . $body . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $source, 'source.css' => $css),
))->toArray();
$markup = $result['serialized_blocks'];
if (2 !== substr_count($markup, '<!-- wp:buttons ') || 2 !== substr_count($markup, '<!-- wp:button ')) {
    throw new RuntimeException('The reduction must lower to native button blocks: ' . $markup);
}

$coreCss = 'body .is-layout-flex{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}body .is-layout-flex>*{margin:0}'
    . '.wp-block-buttons.is-content-justification-center{justify-content:center}'
    . '.wp-block-buttons .wp-block-button__link{width:100%}'
    . '.wp-block-button__link{display:inline-block;height:100%;box-sizing:border-box;text-align:center;word-break:break-word}';
// Approximate Core's render-time justification class in the saved markup.
$markup = preg_replace('/(<!-- wp:buttons [^>]*"justifyContent":"center"[^>]* -->\s*<div class="wp-block-buttons)/', '$1 is-content-justification-center', $markup);
$sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
foreach ($result['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? '')) {
        $sheets[$asset['stylesheet_placement'] ?? 'author'] .= $asset['content'] . "\n";
    }
}
$rootClass = $result['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['root_attributes']['class'] ?? '';
$import = '<!doctype html><html class="' . htmlspecialchars($rootClass, ENT_QUOTES) . '"><head><meta charset="utf-8">'
    . '<style>' . $coreCss . implode("\n", $sheets) . '</style></head><body>' . $markup . '</body></html>';
$source = str_replace('<link rel="stylesheet" href="/source.css">', '<style>' . $css . '</style>', $source);

$chrome = HeadlessChrome::find(true);
$page = HeadlessChrome::tempDirectory() . '/inline-button-line-' . bin2hex(random_bytes(6)) . '.html';
try {
    $frames = '';
    foreach (array(390, 768, 1440) as $width) {
        foreach (array($source, $import) as $document) {
            $frames .= '<iframe style="display:block;border:0;width:' . $width . 'px;height:200px" srcdoc="' . htmlspecialchars($document, ENT_QUOTES) . '"></iframe>';
        }
    }
    file_put_contents($page, '<!doctype html><body>' . $frames . <<<'HTML'
<script>
addEventListener('load', () => {
    document.body.dataset.geometry = JSON.stringify([...document.querySelectorAll('iframe')].map(frame => {
        const doc = frame.contentDocument;
        return [...doc.querySelectorAll('.pager')].map(pager => {
            const link = pager.querySelector('a').getBoundingClientRect();
            return {height: pager.getBoundingClientRect().height, linkY: link.y, linkX: link.x};
        });
    }));
});
</script>
HTML);
    $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-geometry="([^"]+)"/', $dom, $match)) {
        throw new RuntimeException('Chrome did not return line-box geometry.');
    }
    $geometry = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    foreach (array(390, 768, 1440) as $i => $width) {
        [$expected, $actual] = array_slice($geometry, 2 * $i, 2);
        if (2 !== count($expected) || 2 !== count($actual)) {
            throw new RuntimeException('Expected two measured pagers in each document.');
        }
        foreach ($expected as $index => $pager) {
            foreach ($pager as $metric => $value) {
                if (abs($value - $actual[$index][$metric]) > 1) {
                    throw new RuntimeException($width . 'px line-box mismatch: ' . json_encode(array('source' => $expected, 'import' => $actual)));
                }
            }
        }
    }
} finally {
    unlink($page);
}
echo "Lone inline-block button link keeps its line-box geometry.\n";
