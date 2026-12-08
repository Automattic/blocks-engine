<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// #7989: the reduced page. Each FAQ summary lowers to core/accordion-heading.
// Below 768px the source narrows the summary's gap to 17px, and its `<h3>`
// type rule tracks only the real heading: the summary was never an `<h3>`.
// At 390px the copy must carry the conditioned gap on the toggle and keep
// `h3{letter-spacing}` off the synthesized heading, so the first question's
// text box has the source's lines, width and height (font-independent).
$fixture = <<<'HTML'
<style>
body{font:16px/1.65 Arial,sans-serif}
h2,h3{margin:0}
h3{letter-spacing:-.025em}
.faq details{border-bottom:1px solid #ccd7c9}
.faq summary{cursor:pointer;justify-content:space-between;align-items:center;gap:20px;padding:22px 0;font-weight:550;line-height:1.5;list-style:none;display:flex}
.faq summary::-webkit-details-marker{display:none}
.toggle{width:26px;height:26px;border:1px solid #9cb5a7;border-radius:50%;flex:none}
@media (max-width:767px){.faq summary{gap:17px;padding-block:20px}}
</style>
<main><h2>Questions</h2><h3>A real heading</h3>
<div class="faq">
  <details><summary>Where can my advertisement appear?<span class="toggle" aria-hidden="true"></span></summary><p>In local venues.</p></details>
  <details><summary>How much does it cost?<span class="toggle" aria-hidden="true"></span></summary><p>It depends.</p></details>
</div></main>
HTML;

// Core's accordion-heading frontend stylesheet (block-library), which the
// copy renders under: its toggle inherits letter-spacing from the heading.
$coreCss = '.wp-block-accordion-heading__toggle{align-items:center;background:none;border:none;color:inherit;cursor:pointer;display:flex;font-family:inherit;font-size:inherit;font-style:inherit;font-weight:inherit;letter-spacing:inherit;line-height:inherit;overflow:hidden;padding:var(--wp--preset--spacing--20,1em) 0;text-align:inherit;text-decoration:inherit;text-transform:inherit;width:100%;word-spacing:inherit}'
    . '.wp-block-accordion-heading__toggle-title{flex:1}'
    . '.wp-block-accordion-heading__toggle-icon{align-items:center;display:flex;height:1.2em;justify-content:center;width:1.2em}'
    . '.wp-block-accordion-panel[hidden]{border:none!important;box-shadow:none!important;margin-block-start:0;padding:0!important}';

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $fixture)))->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    $result['assets'] ?? array()
));
if (2 !== substr_count($markup, '<!-- wp:accordion-heading ') || !str_contains($markup, '<h3 class="wp-block-heading">A real heading</h3>')) {
    throw new RuntimeException('Both summaries lower to core accordion headings beside the real heading.');
}

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium'));
if ('' === $chrome) throw new RuntimeException('Browser required for the accordion summary rendered contract.');
$dir = sys_get_temp_dir() . '/accordion-summary-gap-' . bin2hex(random_bytes(6));
mkdir($dir);
// Label: the text box of the first question. Toggle: the summary or core's
// toggle button. Each reports its line count, width, tracking and gap.
$script = 'const label=document.querySelector(L),toggle=document.querySelector(T),text=[...label.childNodes].find(n=>3===n.nodeType&&n.textContent.trim()),'
    . 'range=document.createRange();range.selectNodeContents(text);const box=range.getBoundingClientRect(),lh=parseFloat(getComputedStyle(label).lineHeight);'
    . 'document.body.dataset.probe=JSON.stringify({lines:Math.round(box.height/lh),height:Math.round(box.height),width:Math.round(box.width),'
    . 'tracking:getComputedStyle(label).letterSpacing,gap:getComputedStyle(toggle).columnGap,heading:getComputedStyle(document.querySelector("main>h3")).letterSpacing})';
$probe = static function (string $html, string $label, string $toggle, string $name) use ($chrome, $dir, $script): array {
    file_put_contents($dir . '/' . $name . '.html', '<!doctype html><html><head><meta name="viewport" content="width=device-width"></head><body>' . $html
        . '<script>const L=' . json_encode($label) . ',T=' . json_encode($toggle) . ';' . $script . '</script></body></html>');
    $output = (string) shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
        . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --user-data-dir=' . escapeshellarg($dir . '/profile-' . $name)
        . ' --window-size=390,900 --dump-dom --virtual-time-budget=1000 '
        . escapeshellarg('file://' . $dir . '/' . $name . '.html') . ' 2>/dev/null');
    $probe = preg_match('/data-probe="([^"]*)"/', $output, $match) ? json_decode(html_entity_decode($match[1]), true) : null;
    if (!is_array($probe)) throw new RuntimeException($name . ' did not render: ' . substr($output, 0, 300));
    return $probe;
};

try {
    $source = $probe($fixture, '.faq summary', '.faq summary', 'source');
    $copy = $probe('<style>' . $coreCss . "\n" . $css . '</style>' . $markup, '.wp-block-accordion-heading__toggle-title', '.wp-block-accordion-heading__toggle', 'copy');
    if ('17px' !== $source['gap'] || 'normal' !== $source['tracking'] || 'normal' === $source['heading']) {
        throw new RuntimeException('The reduced source no longer reproduces the issue at 390px: ' . json_encode($source));
    }
    if ('17px' !== $copy['gap']) {
        throw new RuntimeException('The toggle carries the summary gap the source conditions below 768px: ' . json_encode($copy));
    }
    if ('normal' !== $copy['tracking'] || $source['heading'] !== $copy['heading']) {
        throw new RuntimeException('Only the real h3 keeps the source h3 tracking; the lowered summary keeps its own: ' . json_encode($copy));
    }
    foreach (array('lines', 'height', 'width') as $metric) {
        if ($source[$metric] !== $copy[$metric]) {
            throw new RuntimeException('The first question wraps as in the source (' . $metric . '): ' . json_encode(array('source' => $source, 'copy' => $copy)));
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "accordion-summary-conditioned-gap-synthetic-heading: ok\n";
