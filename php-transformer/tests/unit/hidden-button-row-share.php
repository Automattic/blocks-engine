<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A menu button hidden above a breakpoint keeps its share of a flex row where
// it shows. Its lone core/buttons wrapper leaves the layout with it, but must
// not become the row's item instead of the button while it is visible.
$failures = 0;
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$reset = '*{box-sizing:border-box}body{margin:0}';
$row = '.row{display:flex;align-items:center;justify-content:space-between}'
    . '.logo{flex-basis:60%;display:flex;justify-content:center}.logo a{display:block;width:120px;height:40px;background:#246}'
    . '.tools{flex-basis:20%;height:40px;background:#ddd}';
$toggle = '.toggle{padding:0;border:1px solid transparent;background:transparent}.toggle svg{display:block;width:40px;height:40px}';
$hide = '@media (min-width:900px){.toggle{display:none!important}}';
$button = '<header><div class="row"><button class="toggle" type="button" aria-label="Menu"><svg viewBox="0 0 22 14"><path d="M0 1h22M0 7h22" stroke="#000"/></svg></button>'
    . '<div class="logo"><a href="/">Name</a></div><div class="tools"></div></div></header><main><p>Text</p></main>';
$link = '<header><div class="row"><a class="toggle" href="/menu">Menu</a><div class="logo"><a href="/">Name</a></div><div class="tools"></div></div></header><main><p>Text</p></main>';

$cases = array(
    'percentage basis' => array( $toggle . '.toggle{display:flex;flex-basis:20%}' . $hide, $button, 'contents' ),
    'basis per breakpoint' => array( $toggle . '.toggle{display:flex;flex-basis:20%}@media (max-width:500px){.toggle{flex-basis:14%}}' . $hide, $button, 'contents' ),
    'growing item' => array( $toggle . '.toggle{display:flex;flex:1 1 0}' . $hide, $button, 'contents' ),
    'revealed below a breakpoint' => array( $toggle . '.toggle{display:none;flex-basis:20%}@media (max-width:899px){.toggle{display:flex}}', $button, 'contents' ),
    // A lowered link keeps its wrapper box as the row's item.
    'link' => array( $toggle . '.toggle{display:block;flex-basis:20%;padding:8px 12px;background:#246;color:#fff}' . $hide, $link, 'block' ),
);
$chrome = HeadlessChrome::find();
foreach ( $cases as $name => [ $css, $markup, $shown ] ) {
    $css = $reset . $row . $css;
    $result = (new HtmlTransformer())->transform("<style>{$css}</style>{$markup}")->toArray();
    $blocks = (string) $result['serialized_blocks'];
    $support = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $assert(str_contains($blocks, '<!-- wp:buttons'), "{$name}: the control lowers to core/button");
    $assert(str_contains($support, ':only-child){display:none!important}') && str_contains($support, ':only-child){display:' . $shown . '!important}'), "{$name}: the wrapper is {$shown} while the control shows and none while it is hidden");
    if ( '' === $chrome ) {
        continue;
    }
    $core = '.wp-block-buttons{display:flex;flex-wrap:wrap;gap:.5em}.wp-block-button__link{box-sizing:border-box;display:inline-block;height:100%;text-align:center;word-break:break-word}';
    $frames = '';
    foreach ( array( 390, 768, 1200 ) as $width ) {
        foreach ( array( "<style>{$css}</style>{$markup}", "<style>{$core}{$support}</style>{$blocks}" ) as $document ) {
            $frames .= '<iframe style="border:0;width:' . $width . 'px;height:300px" srcdoc="' . htmlspecialchars("<!doctype html>{$document}", ENT_QUOTES) . '"></iframe>';
        }
    }
    $file = tempnam(sys_get_temp_dir(), 'button-share-') . '.html';
    file_put_contents($file, "<!doctype html><body>{$frames}<script>onload=()=>{document.body.dataset.result=JSON.stringify([...document.querySelectorAll('iframe')].map(f=>['.logo','.tools'].map(s=>Math.round(f.contentDocument.querySelector(s).getBoundingClientRect().x))))}</script>");
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=2500 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    unlink($file);
    if ( 1 !== preg_match('/data-result="([^"]+)"/', $output, $match) ) {
        $assert(false, "{$name}: browser measured the page");
        continue;
    }
    $boxes = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
    foreach ( array( 390, 768, 1200 ) as $index => $width ) {
        $assert($boxes[2 * $index] === $boxes[2 * $index + 1], "{$name}: row items sit where the source puts them at {$width}: " . json_encode(array( $boxes[2 * $index], $boxes[2 * $index + 1] )));
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "Hidden button row share: passed\n";
