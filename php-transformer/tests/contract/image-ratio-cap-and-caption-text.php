<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An `<img>` becomes a figure with an image inside. Boxes compare with the source in Chrome.
$svg = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='400' height='200'/%3E";
$cases = array(
    // The cap counts once: on the figure, not again on the image inside it.
    'a cap in percent' => array('<div class="t"><img class="moon" src="' . $svg . '" alt="Moon"></div>', '.moon{display:block;width:300px;max-width:50%;margin:0 auto}', 'img'),
    // On small screens the image returns to the flow with a ratio. The figure
    // gives that ratio up, the image keeps it. An inline SVG on the page puts
    // a guard behind the `img` of the rule.
    'a ratio beside an inline SVG' => array('<div class="t"><img src="' . $svg . '" alt="Lake"></div><p class="i"><svg viewBox="0 0 9 9" width="9" height="9"><path d="M1 1h7"/></svg> Text</p>', '.t{position:relative}img{display:block;width:100%}.t img{position:absolute;width:50%;height:100%}@media(max-width:9000px){.t img{position:static;width:100%;aspect-ratio:1.5;height:auto}}', '.t img'),
    // The caption becomes a paragraph, and its text keeps its rule.
    'text in a caption' => array('<figure class="t"><button><img src="' . $svg . '" width="40" height="20" alt="Work"></button><figcaption><span>Headland</span>2026</figcaption></figure>', 'figcaption{display:flex}figcaption span{font-size:33px;line-height:40px}', 'span'),
);
$chrome = HeadlessChrome::find(true);
$file = tempnam(sys_get_temp_dir(), 'image-boxes') . '.html';
try {
    foreach ($cases as $name => [$markup, $css, $subject]) {
        $source = '<style>body{margin:0}.t{width:240px}' . $css . '</style>' . $markup;
        $result = (new HtmlTransformer())->transform($source)->toArray();
        $sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
        $box = static function (string $html) use ($chrome, $file, $subject): string {
            file_put_contents($file, '<!doctype html>' . $html . '<script>addEventListener("load",()=>{const r=document.querySelector(' . json_encode($subject) . ').getBoundingClientRect();document.body.dataset.box=[r.left,r.width,r.height].map(Math.round).join(",")})</script>');
            $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            return 1 === preg_match('/data-box="([^"]*)"/', (string) $output, $match) ? $match[1] : 'nothing';
        };
        $expected = $box($source);
        $actual = $box('<style>' . $sheet . '</style>' . $result['serialized_blocks']);
        if ('nothing' === $expected || $expected !== $actual) {
            throw new RuntimeException($name . ' must keep its box (' . $expected . '), got ' . $actual . '.');
        }
    }
} finally {
    unlink($file);
}
echo "image ratio, cap and caption text: passed\n";
