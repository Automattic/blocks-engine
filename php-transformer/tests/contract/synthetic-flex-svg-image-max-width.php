<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Reduced from a static-site intro grid (issue #7958). The block-level SVG is
// a flex item whose image sits in a layout-transparent figure. Its source
// max-width is `none` at rest and 12rem only under a media condition. Core's
// `.wp-block-image img{max-width:100%}` must not take the resting value: a
// percentage makes the image compressible, drops its 240px from the first
// grid track's min-content width and changes the `fr` split. Under the
// condition the source's 12rem still wins.
//
// The reset variant (issue #7979) adds the live page's global resets. The
// `img{max-width:100%}` type rule never matches the source <svg>, so it is no
// source max-width; `svg{display:block}` routes the SVG through block-display
// geometry, which must restate the same resting `none`.
//
// The mark is a block-level SVG sized by its wrapper, at rest and on phones. No
// source class reaches its image, so the phone width restated on the image must
// win over the resting one.
$variants = array(
    'plain' => '',
    'reset' => "img{max-width:100%;height:auto;display:block}\nsvg{flex-shrink:0;display:block}\n",
);
foreach ($variants as $variant => $reset) {
$source = '<style>
' . $reset . '.g{display:grid;grid-template-columns:1.05fr 1fr;gap:38px}
.k{display:flex;align-items:center;column-gap:27px}
.e{font-size:12px;letter-spacing:.1em}
.trace{flex:0 15rem;width:15rem;min-width:0;height:auto}
.g>img{width:100%;height:auto;display:block}
@media (max-width:767px){.trace{width:0;max-width:12rem}}
.wrap svg{display:block;width:240px;height:auto}
@media (max-width:767px){.wrap svg{width:120px}}
</style>
<section class="g">
  <div>
    <div class="k"><p class="e">LOCAL ADVERTISING GUIDE</p><svg class="trace" viewBox="0 0 240 29" fill="none" stroke="#000" aria-hidden="true"><path d="M0 14h240"/></svg></div>
    <h1>Where to advertise</h1>
  </div>
  <img src="hero.jpg" alt="Street" width="600" height="450">
</section>
<div class="wrap"><svg class="mark" viewBox="0 0 240 29" fill="none" stroke="#000" aria-hidden="true"><path d="M0 20h240"/></svg></div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
if (1 !== preg_match('/<figure class="[^"]*\btrace\b[^"]*blocks-engine-synthetic-flex-image-figure/', $markup)) {
    throw new RuntimeException('[' . $variant . '] The trace SVG must become a transparent flex image figure: ' . $markup);
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$dir = sys_get_temp_dir() . '/synthetic-flex-svg-max-width-' . bin2hex(random_bytes(6));
mkdir($dir);
$chrome = HeadlessChrome::find(true);
try {
    // Core's block-library image reset loads after theme styles.
    file_put_contents($dir . '/test.html', '<!doctype html><style>' . $css . '</style>'
        . '<style>.wp-block-image img{max-width:100%;height:auto}</style>' . $markup
        . '<script>document.body.dataset.maxWidth=getComputedStyle(document.querySelector("figure.trace>img")).maxWidth;document.body.dataset.markWidth=getComputedStyle(document.querySelector("figure.mark>img")).width</script>');
    foreach (array(1440 => 'none', 768 => 'none', 500 => '192px') as $width => $expected) {
        $output = shell_exec(HeadlessChrome::command($chrome)
            . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
            . ' --window-size=' . $width . ',800 --dump-dom --virtual-time-budget=1000 '
            . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
        if (1 !== preg_match('/data-max-width="([^"]*)"/', (string) $output, $match) || $expected !== $match[1]) {
            throw new RuntimeException('[' . $variant . '] Trace image max-width at ' . $width . 'px must be ' . $expected . ', got ' . ($match[1] ?? 'nothing') . '.');
        }
        $markWidth = 500 === $width ? '120px' : '240px';
        if (1 !== preg_match('/data-mark-width="([^"]*)"/', (string) $output, $match) || $markWidth !== $match[1]) {
            throw new RuntimeException('[' . $variant . '] Block mark image width at ' . $width . 'px must be ' . $markWidth . ', got ' . ($match[1] ?? 'nothing') . '.');
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
}
echo "synthetic flex svg image max-width: passed\n";
