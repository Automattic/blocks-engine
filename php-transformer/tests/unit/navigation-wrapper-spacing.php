<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$html = <<<'HTML'
<!doctype html>
<meta charset="utf-8">
<style>
* { margin: 0; padding: 0; border: 0 solid }
body { font: 20px/23px sans-serif }
header { height: 48px }
.widget { margin:16px 0 }
@media (min-width:1024px) { .PageList { padding-top:8px } }
.overflowable-container { max-height:47.2px; overflow:hidden }
.tabs { margin:0; padding:0 }
.tabs li { display:inline-block }
.tabs a { display:inline-block; padding:12px 8px }
</style>
<header></header>
<nav><div class="clearboth section">
  <div class="widget PageList"><div class="widget-content">
    <div class="overflowable-container"><div class="overflowable-contents"><div class="container">
      <ul class="tabs"><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul>
    </div></div></div>
  </div></div>
</div></nav>
HTML;

$cases = array(
    'spacing' => array($html, array(64, 64, 72)),
    'border' => array(str_replace('</style>', '.overflowable-contents { border-block-start: 3px solid transparent }</style>', $html), array(67, 67, 75)),
);
$rendered = array();
foreach ($cases as $case => [$source, $expected]) {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => $source),
    ))->toArray();
    $markup = $result['serialized_blocks'];
    if (!str_contains($markup, '<!-- wp:navigation ')) {
        throw new RuntimeException('Expected an editable core/navigation block.');
    }
    if (str_contains($markup, 'widget-content')) {
        throw new RuntimeException('A wrapper with only zero resets should still collapse.');
    }
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
    $rendered[$case] = '<!doctype html><meta charset="utf-8"><style>body{margin:0}' . $css . '</style>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup);
}

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    echo 'SKIP: ' . HeadlessChrome::MISSING . "\n";
    exit(0);
}

$measure = <<<'HTML'
<script>
window.onload = () => {
    const frames = Array.from(document.querySelectorAll('iframe'));
    const firstLink = frame => frame.contentDocument.querySelector('nav a[href]');
    const poll = attempt => {
        if (!frames.every(frame => frame.contentWindow.innerWidth === frame.clientWidth
            && firstLink(frame)?.getBoundingClientRect().height > 0)) {
            if (attempt < 250) setTimeout(() => poll(attempt + 1), 20);
            return;
        }
        const report = document.createElement('pre');
        report.id = 'navigation';
        report.textContent = JSON.stringify(frames.map(frame => firstLink(frame).getBoundingClientRect().top));
        document.body.append(report);
    };
    poll(0);
};
</script>
HTML;
$dir = tempnam(HeadlessChrome::tempDirectory(), 'nav-spacing-');
unlink($dir);
mkdir($dir);
try {
    $page = '<!doctype html>';
    $widths = array(390, 768, 1440);
    foreach ($cases as $case => [$source]) {
        file_put_contents($dir . '/' . $case . '-source.html', $source);
        file_put_contents($dir . '/' . $case . '-imported.html', $rendered[$case]);
        foreach ($widths as $width) {
            foreach (array('source', 'imported') as $side) {
                $page .= '<iframe src="' . $case . '-' . $side . '.html" width="' . $width . '" height="300"></iframe>';
            }
        }
    }
    file_put_contents($dir . '/measure.html', $page . $measure);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --timeout=10000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
    if (!preg_match('/<pre id="navigation">(.*?)<\/pre>/', $output, $match)) {
        throw new RuntimeException('Missing browser navigation measurements.');
    }
    $observed = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    if (count($observed) !== count($cases) * count($widths) * 2) {
        throw new RuntimeException('Incomplete browser navigation measurements: ' . $match[1]);
    }
    foreach ($cases as $case => [, $expected]) {
        foreach ($widths as $index => $width) {
            [$source, $imported] = array_splice($observed, 0, 2);
            if (abs($source - $expected[$index]) > 1 || abs($imported - $source) > 1) {
                throw new RuntimeException("First navigation link y differs in {$case} at {$width}px: source {$source}, imported {$imported} (all measurements: {$match[1]}).");
            }
        }
    }
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
echo "PASS: list navigation retains its wrapper spacing\n";
