<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A coloured `<time>` gets its colour through an added mark. The styles of the
// inlines in and after it must stay on those inlines.
$css = '.d time{color:#00746e}.d b{font-size:34px}.d small{font-size:16px;font-weight:400}';
$line = '<time datetime="2027-01-09">Jan <b>09</b></time> Coffee <small>10 am</small>';
foreach (array('paragraph' => '<p class="d">' . $line . '</p>', 'summary' => '<details class="d"><summary>' . $line . '</summary><p>Text</p></details>') as $case => $html) {
    $blocks = (new HtmlTransformer())->transform('<style>' . $css . '</style>' . $html)->toArray()['serialized_blocks'];
    foreach (array(
        'the date keeps only its colour' => '/<time[^>]*><mark style="color:#00746e;background-color:transparent" role="none">Jan </',
        'the day keeps its size'         => '/<b><mark style="[^"]*font-size:34px[^"]*" role="none">09</',
        'the time keeps its size'        => '/<small><mark style="[^"]*font-size:16px[^"]*font-weight:400[^"]*" role="none">10 am</',
    ) as $what => $pattern) {
        if (1 !== preg_match($pattern, $blocks)) throw new RuntimeException("In a $case, $what: $blocks");
    }
    if (str_contains($blocks, 'added-mark')) throw new RuntimeException("In a $case, no helper attribute may stay: $blocks");
}
echo "kept tag colour beside styled inline: passed\n";
