<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$head = <<<'HTML'
<!doctype html>
<meta charset="utf-8">
<style>
body { margin: 0; font: 20px/23px sans-serif }
.overflowable-container { max-height:47.2px; overflow:hidden; position:relative }
.tabs { margin:0; padding:0; text-align:center }
.tabs li { display:inline-block; margin:0 8px }
.tabs a { display:inline-block; padding:12px 8px }
</style>
HTML;
$list = <<<'HTML'
<ul class="tabs">
    <li class="overflowable-item"><a href="/">Home</a></li>
    <li class="overflowable-item"><a href="/about">About</a></li>
    <li class="overflowable-item"><a href="/contact">Contact us</a></li>
    <li class="overflowable-item"><a href="/privacy">Privacy policy</a></li>
    <li class="overflowable-item"><a href="/disclaimer">Disclaimer</a></li>
</ul>
HTML;
$listBox = '<div class="overflowable-contents"><div class="container">' . $list . '</div></div>';
$html = $head . '<nav><div class="overflowable-container">' . $listBox . '</div></nav>';

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $html),
))->toArray();
$markup = $result['serialized_blocks'];
if (!str_contains($markup, '<!-- wp:navigation ')) {
    throw new RuntimeException('Expected an editable core/navigation block.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));

// A retained header can contain both a measuring copy inside the clip and
// a separate hidden popup. Neither copy should interfere with list lowering.
$inContent = $head . <<<HTML
<style>.centered { display:grid }</style>
<div class="page_body"><div class="centered">
  <header><nav><div class="menu-content">
    <div class="overflowable-container">
      {$listBox}
      <div style="position:absolute;visibility:hidden" aria-hidden="true"><div>{$list}</div></div>
    </div>
    <div data-popup style="display:none"><div>{$list}</div></div>
  </div></nav></header>
  <main><h1>Contact</h1><p>Get in touch.</p></main>
</div></div>
HTML;
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<main><h1>Home</h1></main>', 'contact.html' => $inContent),
))->toWordPressSitePlanView()['wordpress_site_plan'];
$contact = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['contact.html'];
if (!preg_match('/<header\b[^>]*>.*?<div\b[^>]*class="[^"]*\boverflowable-container\b[^"]*">\s*<!-- wp:navigation\b.*?<\/header>/s', $contact)) {
    throw new RuntimeException('Expected the clipping group around core/navigation in the route content header.');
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
    const links = frame => Array.from(frame.contentDocument.querySelectorAll('nav a[href]'));
    const painted = anchor => {
        const text = anchor.ownerDocument.createRange();
        text.selectNodeContents(anchor);
        return Array.from(text.getClientRects()).some(rect => anchor.ownerDocument
            .elementsFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2)
            .some(element => anchor.contains(element)));
    };
    const poll = attempt => {
        if (!frames.every(frame => frame.contentWindow.innerWidth === frame.clientWidth
            && links(frame).length === 5 && links(frame).every(link => link.getBoundingClientRect().height > 0))) {
            if (attempt < 250) setTimeout(() => poll(attempt + 1), 20);
            return;
        }
        const report = document.createElement('pre');
        report.id = 'navigation';
        report.textContent = JSON.stringify(frames.map(frame => ({
            wraps: links(frame).at(-1).getBoundingClientRect().top >= links(frame)[0].getBoundingClientRect().bottom,
            painted: links(frame).filter(painted).map(link => link.textContent.trim()).sort(),
        })));
        document.body.append(report);
    };
    poll(0);
};
</script>
HTML;
$dir = tempnam(HeadlessChrome::tempDirectory(), 'nav-clip-');
unlink($dir);
mkdir($dir);
try {
    file_put_contents($dir . '/source.html', $html);
    file_put_contents($dir . '/imported.html', '<!doctype html><meta charset="utf-8"><style>body{margin:0}' . $css . '</style>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup));
    $page = '<!doctype html>';
    foreach (array(390, 768, 1440) as $width) {
        foreach (array('source', 'imported') as $side) {
            $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="300"></iframe>';
        }
    }
    file_put_contents($dir . '/measure.html', $page . $measure);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --timeout=10000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
    if (!preg_match('/<pre id="navigation">(.*?)<\/pre>/', $output, $match)) {
        throw new RuntimeException('Missing browser navigation measurements.');
    }
    $observed = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    $narrow = array('wraps' => true, 'painted' => array('About', 'Contact us', 'Home'));
    $wide = array('wraps' => false, 'painted' => array('About', 'Contact us', 'Disclaimer', 'Home', 'Privacy policy'));
    if ($observed !== array($narrow, $narrow, $wide, $wide, $wide, $wide)) {
        throw new RuntimeException('Source/imported painted navigation differs at 390/768/1440: ' . $match[1]);
    }
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
echo "PASS: wrapped navigation retains its clipping ancestor\n";
