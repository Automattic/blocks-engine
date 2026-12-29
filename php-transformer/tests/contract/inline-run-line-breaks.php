<?php
declare(strict_types=1);

// Text, inline formatting and <br> between the blocks of a flow container are one paragraph with every line break (#4070).
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$box = 'blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph">';
$cases = array(
    'body runs'          => array('A<br>B<br><font size="-1">C</font><br><br>D', '>A<br>B<br><mark|>C</mark><br><br>D</p>'),
    'blank lines'        => array('<table><tr><td width="561">A<br>　　<br>　　</td></tr></table>', '>A<br>　　<br>　　</p>'),
    'anchor run'         => array('x<a href="/a">L</a><br>y', '>x<a href="/a">L</a><br>y</p>'),
    'formatted line'     => array('<div><u>Parts:</u><br><br>One board<br><i>Glue</i><br><div>Next</div></div>', $box . '<u>Parts:</u><br><br>One board<br><i>Glue</i><br></p>'),
    'styled words'       => array('<div>four screws (<span style="font-size:x-small">brass</span><span style="font-size:x-small"> )</span><br>glue<div>Next</div></div>', '>four screws (<mark|>brass</mark><mark|> )</mark><br>glue</p>'),
    'opening blank line' => array('<div><br>Six nails<b><br></b>Two hinges<div>Next</div></div>', $box . '<br>Six nails<br>Two hinges</p>'),
    'beside a float'     => array('<div>One<br><a href="/a" style="float:right"><img src="a.png" alt=""></a>Two <em>nails</em><div>Next</div></div>', $box . 'One<br></p>|' . $box . 'Two <em>nails</em></p>'),
    'beside a chip'      => array('<div>One <b>nail</b> <span style="display:inline-block;padding:4px">new</span><div>Next</div></div>', '"blocks-engine-synthetic-paragraph">One <b>nail</b></p>'),
    // A flex or grid parent wraps contiguous text and its breaks in one anonymous item.
    'flex item'          => array('<div style="display:flex">A<br>B</div>', '>A<br>B</p>'),
    'grid item'          => array('<style>.quote{display:grid}</style><div class="quote">Fast &amp; kind.<br>Ann Lee<br><br>Owner</div>', '>Fast &amp; kind.<br>Ann Lee<br><br>Owner</p>'),
    'items around a run' => array('<div style="display:flex">A <b>x</b><br>B<p>P</p>C</div>', '>A</p>|<b>x</b></p>|><br>B</p>|<p>P</p>|>C</p>'),
);
foreach ($cases as $label => [$html, $expected]) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $markup = (string) preg_replace('/<!-- [^>]*-->/', '', (string) $result['serialized_blocks']);
    foreach (explode('|', $expected) as $needle) {
        if (!str_contains($markup, $needle)) {
            fwrite(STDERR, "FAIL: {$label}: missing {$needle}\n{$markup}\n");
            exit(1);
        }
    }
    if ('pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '')) {
        fwrite(STDERR, "FAIL: {$label}: invalid blocks\n");
        exit(1);
    }
}
echo "inline-run-line-breaks: passed\n";
