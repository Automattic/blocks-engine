<?php
declare(strict_types=1);

// A link laid out as a box around an image in a captured image host (an icon
// that opens a document) is a group around a linked image: the link's box, the
// boxes inside it and the image stay where the source draws them, and the
// owner edits the picture and its destination in core/image.

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$chrome = HeadlessChrome::find(true);
$convert = static function (string $body, string $css): array {
    $result = (new HtmlTransformer())->transform($body, array('static_css' => $css))->toArray();
    $sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    return array($result['serialized_blocks'], $sheet);
};
$measure = static function (string $css, string $markup) use ($chrome): string {
    $file = HeadlessChrome::tempDirectory() . '/linked-image-host-' . getmypid() . '.html';
    file_put_contents($file, '<!doctype html><style>' . $css . '</style>' . $markup . '<script>onload=()=>{const m=[".link",".icon","media-frame,.host","img"].map(s=>{const b=document.querySelector(s).getBoundingClientRect();return s+" "+[b.x,b.y,b.width,b.height].map(Math.round).join(",")}).join(" ");'
        . 'document.body.innerHTML="<pre id=measurement>"+m+"</pre>"}</script>');
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measurement', array('--window-size=1200,900'));
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};

$icon = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2280%22 height=%22113%22/%3E';
$css = 'body{margin:0}.grid{display:grid;grid-template-columns:100%}.doc{width:224px;height:140px;margin-left:110px}'
    . '.link{display:flex;flex-direction:column;align-items:center;height:100%}.link .icon{box-sizing:border-box;flex-grow:1;width:100%;height:calc(100% - 5px);padding:0 5px}'
    . '.host{display:block;width:100%;height:100%}.link .icon .fit{height:calc(100% - 5px)}';
$page = static fn (string $link): string => '<main><section><div class="grid"><div class="doc">' . $link . '</div></div></section></main>';
$link = static fn (string $attributes, string $alt = 'form.pdf'): string => '<a class="link" href="/files/form.pdf" ' . $attributes . '><div class="icon" aria-hidden="true">'
    . '<media-frame class="host fit" data-image-info="{}"><img src="' . $icon . '" alt="' . $alt . '" style="object-fit:contain;width:214px;height:135px"></media-frame></div></a>';

$failures = array();
foreach (array(
    'a named image' => array($link('target="_blank" aria-label="form.pdf" title="form.pdf" data-testid="linkElement"'), 'alt="form.pdf"'),
    'an unnamed image' => array($link('aria-label="Enrolment form"', ''), 'alt="Enrolment form"'),
) as $name => [$source, $alt]) {
    [$markup, $sheet] = $convert($page($source), $css);
    if (str_contains($markup, 'wp:custom') || str_contains($markup, 'wp:html')) $failures[] = "$name: the link must become core blocks: $markup";
    if (1 !== preg_match('~<figure[^>]*><a [^>]*href="/files/form\.pdf"[^>]*><img [^>]*' . preg_quote($alt, '~') . '~', $markup)) $failures[] = "$name: the image carries the link and its name: $markup";
    if (str_contains($source, '_blank') && ! str_contains($markup, 'target="_blank"')) $failures[] = "$name: the link keeps its target: $markup";
    if (str_contains($markup, 'aria-hidden="true"')) $failures[] = "$name: the link must not sit in a box hidden from assistive technology: $markup";
    $expected = $measure($css, $page($source));
    $converted = $measure($sheet . 'figure{margin:0}', $markup);
    if ($expected !== $converted) $failures[] = "$name: expected $expected, got $converted";
}
// An inline link has no box a group could take over.
[$markup] = $convert($page($link('')), str_replace('.link{display:flex;', '.link{', $css));
if (! str_contains($markup, '/layout-shell')) $failures[] = 'an inline link keeps its wrapper: ' . $markup;
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));
echo "Linked image host in link box passed\n";
