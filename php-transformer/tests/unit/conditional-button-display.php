<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A flattened button whose author states display only under a condition rests
// inline, but through a default the projected conditional rule can outrank.
$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$box = 'align-items:center;min-height:56px;padding:8px 32px;background:#345;color:#fff';
$body = '<div class="x"><div><a class="c" href="/">Read More</a></div></div>';
$cases = array(
    'one breakpoint' => array( "@media (min-width:600px){.x .c{display:inline-flex;{$box}}}", true ),
    'every width scoped' => array( "@media (max-width:599px){.x .c{display:flex;{$box}}}@media (min-width:600px){.x .c{display:inline-flex;{$box}}}", true ),
    'hidden below a breakpoint' => array( ".x .c{{$box}}@media (max-width:599px){.x .c{display:none}}", true ),
    'base display' => array( ".x .c{display:inline-flex;{$box}}", false ),
    'no display' => array( ".x .c{{$box}}@media (min-width:600px){.x .c{color:#eee}}", false ),
);
$modifier = 'blocks-engine-layout-child-button-conditional-display';
$chrome = HeadlessChrome::find();
foreach ( $cases as $name => [ $css, $conditional ] ) {
    $css = "*{box-sizing:border-box}{$css}";
    $result = (new HtmlTransformer())->transform("<style>{$css}</style>{$body}")->toArray();
    $markup = (string) $result['serialized_blocks'];
    $assert($conditional === str_contains($markup, $modifier), "{$name}: conditional display modifier");
    if ( '' === $chrome ) {
        continue;
    }
    $support = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $core = '.wp-block-button__link{box-sizing:border-box;display:inline-block;height:100%;text-align:center;word-break:break-word}';
    $frames = '';
    foreach ( array( 400, 900 ) as $width ) {
        foreach ( array( "<style>{$css}</style>{$body}", "<style>{$core}{$support}</style>{$markup}" ) as $document ) {
            $frames .= '<iframe style="width:' . $width . 'px;height:300px" srcdoc="' . htmlspecialchars("<!doctype html>{$document}", ENT_QUOTES) . '"></iframe>';
        }
    }
    $file = tempnam(sys_get_temp_dir(), 'button-display-') . '.html';
    file_put_contents($file, "<!doctype html><body>{$frames}<script>onload=()=>{document.body.dataset.result=JSON.stringify([...document.querySelectorAll('iframe')].map(f=>{const a=f.contentDocument.querySelector('a');return [f.contentWindow.getComputedStyle(a).display,Math.round(a.getBoundingClientRect().height)]}))}</script>");
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=2500 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    unlink($file);
    $assert(1 === preg_match('/data-result="([^"]+)"/', $output, $match), "{$name}: browser measured the page");
    $boxes = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
    $assert($boxes[0] === $boxes[1] && $boxes[2] === $boxes[3], "{$name}: link box matches the source at 400 and 900: " . json_encode($boxes));
}
echo "Conditional button display: passed\n";
