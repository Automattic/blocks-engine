<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Reduced from a storefront footer contact column (issue #7973). An icon SVG in a flex row
// becomes a transparent flex image figure. Support CSS restates the SVG's
// `max-width:none` on its image, so core's `.wp-block-image img{max-width:100%}`
// cannot make it compressible. The author ships one tiny named cascade layer,
// so engine resets join a layer ahead of the author's. A layered rule loses to
// core's unlayered one whatever its specificity: the image takes the percentage,
// contributes no min-content width, and a shrinking column squeezes the icon
// from 24px to 0px.
$source = '<style>
@layer responsive{.no-scrollbar{scrollbar-width:none}}
.cols{display:flex;justify-content:space-between;width:300px}
.col{display:flex;flex-direction:column}
.row{display:flex;align-items:center;gap:12px;width:fit-content}
.r-icon{display:flex;justify-content:center}
.side{width:200px}
</style>
<div class="cols">
  <div class="col">
    <div class="row"><div class="r-icon"><svg class="icon" width="24px" height="24px" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 4h20v16H2z" fill="#888"/></svg></div>someone@example.com</div>
  </div>
  <div class="side">Seguridad</div>
</div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
if (1 !== preg_match('/<figure class="[^"]*\bicon\b[^"]*blocks-engine-synthetic-flex-image-figure/', $markup)) {
    throw new RuntimeException('The icon SVG must become a transparent flex image figure: ' . $markup);
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$dir = sys_get_temp_dir() . '/synthetic-flex-image-author-layers-' . bin2hex(random_bytes(6));
mkdir($dir);
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium'));
if ('' === $chrome) throw new RuntimeException('Browser required for synthetic flex image author-layer contract.');
try {
    // Core's block-library image reset is unlayered.
    file_put_contents($dir . '/test.html', '<!doctype html><style>body{margin:0;font:16px/20px sans-serif}</style><style>' . $css . '</style>'
        . '<style>.wp-block-image img{max-width:100%;height:auto}</style>' . $markup
        . '<script>const i=document.querySelector("figure.icon>img");document.body.dataset.probe=getComputedStyle(i).maxWidth+"|"+i.getBoundingClientRect().width</script>');
    $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
        . ' --headless --no-sandbox --disable-gpu --user-data-dir=' . escapeshellarg($dir . '/profile')
        . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 '
        . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
    if (1 !== preg_match('/data-probe="([^"|]*)\|([^"]*)"/', (string) $output, $match)) {
        throw new RuntimeException('The icon probe did not run.');
    }
    if ('none' !== $match[1] || 24.0 !== round((float) $match[2], 1)) {
        throw new RuntimeException('The icon image must keep max-width:none and its 24px width under author layers, got ' . $match[1] . ' / ' . $match[2] . 'px.');
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "synthetic flex image max-width under author layers: passed\n";
