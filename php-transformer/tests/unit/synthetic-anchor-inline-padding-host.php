<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A column of classless block links whose padding is written in their style
// attributes is lowered into synthetic paragraph hosts. RichText keeps the
// link's padding and display on the saved link through a generated class
// rule, so the host must not restate that padding: a second copy on the host
// spaced each link 12px further apart than in the source.
$link = static fn (string $href, string $text): string => '<a href="' . $href . '" style="line-height:1.5 !important;color:#fff !important;text-decoration:none !important;padding:6px 0 !important;display:block !important;font-size: 15px">' . $text . '</a>';
$html = '<footer><div style="display:flex !important;flex-wrap:wrap !important;gap:32px 48px !important">'
    . '<nav aria-label="Footer links" style="flex:1 1 160px !important">'
    . '<div style="font-weight:800 !important;margin:0 0 12px !important;font-size: 12px">Explore</div>'
    . $link('/', 'Home') . $link('/post-a/', 'Post A') . $link('/post-b/', 'Post B')
    . '</nav></div></footer>';
$author = 'body{margin:0;font:16px/1.4 Arial;background:#123}';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css">' . $html,
    'style.css' => $author,
)))->toArray();
$site = $result['source_reports']['compiled_site'];
$markup = $site['pages'][0]['block_markup'];
$css = '';
foreach ($site['assets'] as $asset) {
    if ('css' === $asset['kind']) $css .= $asset['content'] . "\n";
}
if (!preg_match('/<p class="[^"]*blocks-engine-synthetic-paragraph[^"]*"([^>]*)><a href="\/post-a\/" class="([^"]+)"/', $markup, $host)) {
    throw new RuntimeException('The link must keep its synthetic paragraph host: ' . $markup);
}
if (str_contains($host[1], 'padding')) {
    throw new RuntimeException('The host must not restate padding the link keeps on its own box: ' . $host[0]);
}
if (!preg_match('/a\.' . preg_quote($host[2], '/') . '\{[^}]*padding:6px 0/', $css)) {
    throw new RuntimeException('The saved link must keep its padding: ' . $host[0]);
}

$chrome = getenv('CHROME_BIN') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium || command -v chromium-browser'));
if ('' !== $chrome) {
    $measure = <<<'JS'
<script>
window.onload = () => {
    const tops = ['/', '/post-a/', '/post-b/'].map((href) => document.querySelector('a[href="' + href + '"]').getBoundingClientRect().top);
    const result = document.createElement('pre');
    result.id = 'measurement';
    result.textContent = JSON.stringify(tops.slice(1).map((top, index) => Math.round((top - tops[index]) * 10) / 10));
    document.body.append(result);
};
</script>
JS;
    $measureIn = static function (string $page) use ($chrome): array {
        $file = tempnam(sys_get_temp_dir(), 'inline-padding-host-');
        rename($file, $file . '.html');
        $file .= '.html';
        try {
            file_put_contents($file, $page);
            $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --virtual-time-budget=2000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            if (!preg_match('/<pre id="measurement">(.*?)<\/pre>/s', (string) $output, $match)) throw new RuntimeException('Browser did not report geometry.');
            return json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            unlink($file);
        }
    };
    $source = $measureIn('<!doctype html><style>' . $author . '</style>' . $html . $measure);
    $converted = $measureIn('<!doctype html><style>' . $css . '</style>' . $markup . $measure);
    if ($source !== $converted) {
        throw new RuntimeException('Converted link pitch differs from source: ' . json_encode(array('source' => $source, 'converted' => $converted)));
    }
    echo 'Browser: ' . json_encode($converted) . "\n";
}
echo "Synthetic anchor inline padding host passed\n";
