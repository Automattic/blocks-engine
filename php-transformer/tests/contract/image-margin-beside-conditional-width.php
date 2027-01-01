<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// On a phone one rule sizes the picture and spaces it. The figure takes the
// size, so the margin has to be on it too: inside its fixed height it would
// space nothing, and what follows would move up.
$css = '*{margin:0}img{display:block;max-width:100%;height:auto}.hero{position:relative;height:400px}.scene{position:absolute;right:0;top:0;height:100%;width:auto}'
    . '@media(max-width:760px){.hero{display:flex;flex-direction:column;height:auto}.scene{position:static;width:100%;height:200px;object-fit:cover;margin-top:30px}}';
$result = (new HtmlTransformer())->transform('<style>' . $css . '</style><section class="hero"><img class="scene" src="a.jpg" alt="A"><h1>Hello</h1></section>')->toArray();
$styles = implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$file = sys_get_temp_dir() . '/image-margin-' . bin2hex(random_bytes(6)) . '.html';
$chrome = HeadlessChrome::find(true);
try {
    file_put_contents($file, '<!doctype html><style>*{margin:0}' . $styles . '</style>' . $result['serialized_blocks']
        . '<script>document.body.dataset.top=Math.round(document.querySelector("h1").getBoundingClientRect().top)</script>');
    $page = (string) shell_exec(HeadlessChrome::command($chrome) . ' --window-size=600,800 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    if (!str_contains($page, 'data-top="230"')) throw new RuntimeException('The heading must stand below the margin and the picture, at 230px: ' . $page);
} finally {
    @unlink($file);
}
echo "image margin beside conditional width: passed\n";
