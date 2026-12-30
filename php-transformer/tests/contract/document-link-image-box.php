<?php
declare(strict_types=1);

// A document link that stacks a file icon above its name keeps them as two
// boxes, as the same link to a page does. core/file has one line of rich text
// for both: a name wider than its link then drags the icon to its left edge.
// An icon in the line of the name, or no icon, still makes a core/file block.

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$chrome = HeadlessChrome::find(true);
$icon = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2280%22 height=%22113%22/%3E';
$convert = static function (string $link, string $css): array {
    $result = (new HtmlTransformer())->transform('<main><section><div class="grid"><div class="doc">' . $link . '</div></div></section></main>', array('static_css' => $css))->toArray();
    $sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    return array($result['serialized_blocks'], $sheet);
};
$measure = static function (string $css, string $markup) use ($chrome): string {
    $file = HeadlessChrome::tempDirectory() . '/document-link-' . getmypid() . '.html';
    file_put_contents($file, '<!doctype html><style>' . $css . '</style>' . $markup . '<script>onload=()=>{const i=document.querySelector("img"),r=document.createRange(),w=document.createTreeWalker(document.querySelector(".grid"),4);'
        . 'let t=w.nextNode();while(!t.data.trim())t=w.nextNode();r.selectNodeContents(t);const f=b=>[b.x,b.y,b.width,b.height].map(Math.round).join(",");'
        . 'const m="icon "+f(i.getBoundingClientRect())+" name "+f(r.getBoundingClientRect());document.body.innerHTML="<pre id=measurement>"+m+"</pre>"}</script>');
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measurement', array('--window-size=1200,900'));
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};

$css = 'body{margin:0}.grid{display:grid;grid-template-columns:100%}.doc{width:90px;height:140px;margin-left:110px}'
    . '.framed{display:block}.link{display:flex;flex-direction:column;align-items:center;height:100%}.icon{box-sizing:border-box;flex-grow:1;width:100%;height:calc(100% - 5px);padding:0 5px}'
    . '.name{font:16px/1.4 sans-serif;white-space:nowrap;position:relative;top:-5px}';
$image = '<img src="' . $icon . '" alt="" style="width:80px;height:113px">';
$failures = array();
foreach (array(
    'a boxed icon' => '<div class="icon">' . $image . '</div><span class="name">a-long-application-form.pdf</span>',
    'an icon in a block span' => '<span class="icon framed">' . $image . '</span><span class="name">a-long-application-form.pdf</span>',
) as $name => $content) {
    foreach (array('', ' target="_blank"', ' download') as $attributes) {
        $link = '<a class="link" href="/files/form.pdf"' . $attributes . '>' . $content . '</a>';
        [$markup, $sheet] = $convert($link, $css);
        if (str_contains($markup, 'wp:file') || str_contains($markup, 'wp:custom')) $failures[] = "$name$attributes: the link must become core blocks that keep both boxes: $markup";
        if ('a boxed icon' === $name && ! str_contains($markup, 'wp:image')) $failures[] = "$name$attributes: the icon must be an image block: $markup";
        if ('' !== $attributes && ! str_contains($markup, trim($attributes))) $failures[] = "$name: the link keeps$attributes: $markup";
        $source = $measure($css, '<main><section><div class="grid"><div class="doc">' . $link . '</div></div></section></main>');
        $converted = $measure($sheet . 'figure{margin:0}', $markup);
        if ($source !== $converted) $failures[] = "$name$attributes: expected $source, got $converted";
    }
}
foreach (array(
    'an icon in the line of the name' => '<img src="' . $icon . '" alt="" style="width:16px;height:16px"> Form',
    'an icon in a row with the name' => '<span class="row">' . $image . '<span>Form</span></span>',
    'a boxed name' => '<div class="icon"><span>Form</span></div>',
) as $name => $content) {
    [$markup] = $convert('<a href="/files/form.pdf">' . $content . '</a>', '.row{display:inline-flex}');
    if (! str_contains($markup, 'wp:file')) $failures[] = "$name stays a core/file block: $markup";
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "Document link image box passed\n";
