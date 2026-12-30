<?php
declare(strict_types=1);

/**
 * A Bootstrap page floats its full-width banner column and follows it with an
 * empty `.clearfix` div, whose `::after{clear:both}` moves the page content
 * below the float. The empty div becomes an empty visual group. In the editor
 * core renders an empty group as a placeholder, and the engine hides that
 * placeholder's picker. If the hidden placeholder becomes a new block
 * formatting context (for example with `overflow:hidden`), its `::after` only
 * clears floats inside itself: the content moves up under the banner, covers
 * it, and the banner image cannot be clicked or replaced in the editor.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$source = <<<'HTML'
<!doctype html>
<meta charset="utf-8">
<style>
.clearfix:before,.clearfix:after{content:" ";display:table}
.clearfix:after{clear:both}
.col{position:relative;min-height:1px;float:left;width:100%}
.banner img{display:block;width:100%;height:200px}
</style>
<div class="header"><div class="col"><div class="banner"><img src="banner.svg" alt="Shop front"></div></div></div>
<div class="clearfix"></div>
<div class="contents"><h1>Welcome</h1><p>Example Shop text.</p></div>
HTML;

$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $source),
))->toArray();
$markup = (string) $result['serialized_blocks'];
$empty = HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS;
$clearfix = '<div class="wp-block-group clearfix ' . $empty . '"></div>';
if (!str_contains($markup, $clearfix)) {
    throw new RuntimeException('Expected the empty clearfix div to become an empty visual group: ' . $markup);
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));

// The editor canvas as WordPress renders it: each block is a positioned
// block-list element, and the empty group is a core placeholder (with its
// hidden layout picker) inside an anonymous transport element.
$editor = str_replace(
    $clearfix,
    '<div><div class="wp-block-group clearfix ' . $empty . ' wp-block-group__placeholder"><div class="components-placeholder is-small"><div class="components-placeholder__fieldset">Group blocks together. Select a layout:</div></div></div></div>',
    $markup
);
$editor = (string) preg_replace('/ class="wp-block-/', ' class="block-editor-block-list__block wp-block-', $editor);
$editor = str_replace('src="banner.svg"', 'src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22100%22 height=%22100%22/%3E"', $editor);
// Core's editor content stylesheet positions every block.
$page = '<!doctype html><meta charset="utf-8"><style>body{margin:0}.block-editor-block-list__block{position:relative}</style><style>' . $css . '</style>'
    . '<body class="editor-styles-wrapper"><div class="is-root-container block-editor-block-list__layout block-editor-block-list__block">' . $editor . '</div>'
    . <<<'HTML'
<script>
window.onload = () => {
    const figure = document.querySelector('figure.wp-block-image');
    const heading = document.querySelector('h1');
    const box = figure.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + 40);
    const report = document.createElement('pre');
    report.id = 'editor';
    report.textContent = JSON.stringify({ imageBottom: box.bottom, headingTop: heading.getBoundingClientRect().top, imageOnTop: figure.contains(hit) });
    document.body.append(report);
};
</script>
HTML;

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    echo 'SKIP: ' . HeadlessChrome::MISSING . "\n";
    exit(0);
}
$dir = tempnam(HeadlessChrome::tempDirectory(), 'editor-clearfix-');
unlink($dir);
mkdir($dir);
try {
    file_put_contents($dir . '/editor.html', $page);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --window-size=1200,900 --timeout=10000 --dump-dom ' . escapeshellarg('file://' . $dir . '/editor.html') . ' 2>/dev/null');
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
if (!preg_match('/<pre id="editor">(.*?)<\/pre>/', $output, $match)) {
    throw new RuntimeException('Missing editor canvas measurements.');
}
$observed = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
if (true !== $observed['imageOnTop']) {
    throw new RuntimeException('Another block covers the banner image in the editor: ' . $match[1]);
}
if ($observed['imageBottom'] < 199 || $observed['headingTop'] < $observed['imageBottom'] - 1) {
    throw new RuntimeException('The editor content starts under the floated banner instead of below it: ' . $match[1]);
}
echo "PASS: an empty clearfix group clears the floated banner in the editor\n";
