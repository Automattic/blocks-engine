<?php
declare(strict_types=1);

// An empty inline element that only a CSS pseudo-element paints does not keep
// a table out of core/table: it stays in its cell, drawn as in the source, in
// a form RichText saves back unchanged.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$css = 'td{padding:4px;font:16px/24px monospace}'
    . '.glyph::before{content:"F";color:#c00;font-size:20px}'
    . '.arrow::after{content:"v";color:#080;margin-left:3px}'
    . '.tile{display:inline-block;width:18px}.tile::before{content:"";display:block;width:18px;height:18px;background:#00c}'
    . '.late:empty::before{content:"E"}';
$joiner = '<mark style="position:absolute" role="none">' . "\u{2060}" . '</mark>';
// Source cell => saved cell, or null when the table keeps its HTML fallback.
$rows = array(
    'icon before the text' => array('<span class="glyph"></span>Guide', '<span class="glyph">' . $joiner . '</span>Guide'),
    'icon after the text' => array('Guide<i class="arrow"></i>', 'Guide<i class="arrow">' . $joiner . '</i>'),
    'icon box inside a link' => array(
        '<a href="/guide.pdf" aria-label="Guide, PDF"><span class="tile" aria-hidden="true"></span>Guide</a>',
        '<a href="/guide.pdf" aria-label="Guide, PDF"><span class="tile" aria-hidden="true">' . $joiner . '</span>Guide</a>',
    ),
    'icon after a dropped sibling' => array(
        '<span class="plain"></span><span class="tile" aria-hidden="true"></span>Guide',
        '<span class="tile" aria-hidden="true">' . $joiner . '</span>Guide',
    ),
    'link that is only an icon' => array('<a class="glyph" href="/guide.pdf" aria-label="Guide"></a>', '<a class="glyph" href="/guide.pdf" aria-label="Guide">' . $joiner . '</a>'),
    'empty span with no paint' => array('<span class="plain"></span>Guide', 'Guide'),
    'icon beside a bare rule' => array('<span class="glyph"></span>Guide<hr>', null),
    'icon an :empty rule paints' => array('<span class="late"></span>Guide', null),
);

$failures = array();
$pages = array('source' => '', 'converted' => '');
foreach ($rows as $name => list($cell, $saved)) {
    $table = '<table><tbody><tr><td>' . $cell . '</td><td>12 May</td></tr></tbody></table>';
    $result = (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'content' => '<style>' . $css . '</style>' . $table))))->toArray();
    $markup = $result['serialized_blocks'];
    // Engine marker classes and attributes are not part of the cell's contract; the drawn result is.
    $authored = preg_replace(array('/ blocks-engine-[\w-]+(?=[ "])/', '/ data-blocks-engine-richtext-marker="[^"]*"/'), '', $markup);
    if (null === $saved) {
        if (! str_contains($markup, '<!-- wp:html') || str_contains($markup, '<!-- wp:table') || ! str_contains($markup, '<td>' . $cell . '</td>')) {
            $failures[] = $name . ': the table must keep its source markup: ' . $markup;
        }
        continue;
    }
    if (! str_contains($markup, '<!-- wp:table') || str_contains($markup, '<!-- wp:html') || ! str_contains($authored, '<td>' . $saved . '</td>')) {
        $failures[] = $name . ': expected core/table with ' . $saved . ', got ' . $markup;
        continue;
    }
    $findings = (new Runtime())->validateBlockSerialization($markup)['findings'] ?? array();
    if (array() !== $findings) {
        $failures[] = $name . ': ' . json_encode($findings);
    }
    $sheets = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    if (str_contains($sheets, '[class*="blocks-engine')) {
        $failures[] = $name . ': generated CSS must not select by class substring.';
    }
    foreach (array('source' => '<style>' . $css . '</style>' . $table, 'converted' => '<style>' . $sheets . '</style>' . $markup) as $page => $content) {
        $pages[$page] .= '<section data-name="' . htmlspecialchars($name) . '"><template shadowrootmode="open">' . $content . '</template></section>';
    }
}

// The icon's box and paint, and the text's place beside it, match the source.
$measure = <<<'JS'
<script>addEventListener("load",()=>{const rows={};for(const section of document.querySelectorAll("section")){
const cell=section.shadowRoot.querySelector("td"),origin=cell.getBoundingClientRect();
const box=r=>[r.x-origin.x,r.y-origin.y,r.width,r.height].map(n=>Math.round(n*10)/10);
const icon=cell.querySelector(".glyph,.arrow,.tile"),row={cell:box(origin)};
if(icon){row.icon=box(icon.getBoundingClientRect());for(const pseudo of ["::before","::after"]){const s=getComputedStyle(icon,pseudo);row[pseudo]=[s.content,s.color,s.backgroundColor,s.fontSize,s.width,s.height]}}
const walk=document.createTreeWalker(cell,NodeFilter.SHOW_TEXT);for(let n;n=walk.nextNode();)if(n.data.includes("Guide")){const range=document.createRange();range.selectNodeContents(n);row.text=box(range.getBoundingClientRect())}
rows[section.dataset.name]=row}
document.body.innerHTML="<pre id=measurement></pre>";document.querySelector("pre").textContent=JSON.stringify(rows)})</script>
JS;
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/table-cell-pseudo-icon-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    $measured = array();
    foreach ($pages as $page => $content) {
        file_put_contents($directory . '/' . $page . '.html', '<!doctype html><meta charset="utf-8"><body>' . $content . $measure);
        $lines = array();
        exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $page . '.html') . ' 2>/dev/null', $lines);
        if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('The browser must measure the ' . $page . ' page.');
        }
        $measured[$page] = json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
foreach ($measured['source'] as $name => $expected) {
    if ($expected !== $measured['converted'][$name]) {
        $failures[] = $name . ': drawn as ' . json_encode($measured['converted'][$name]) . ', source ' . json_encode($expected);
    }
}
if (array() !== $failures) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "Table cell pseudo-element icon passed\n";
