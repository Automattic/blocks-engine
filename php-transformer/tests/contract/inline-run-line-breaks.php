<?php
declare(strict_types=1);

// A <br> between loose inline runs ends the line inside the inline paragraph standing for the run (#4070).
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'body runs'          => array('A<br>B<br><font size="-1">C</font><br><br>D', '>A<br></p>|>B<br></p>|</mark><br><br></p>|>D</p>'),
    'blank lines'        => array('<table><tr><td width="561">A<br>　　<br>　　</td></tr></table>', '>A<br></p>|>　　<br></p>|>　　</p>'),
    'anchor run'         => array('x<a href="/a">L</a><br>y', '<a href="/a">L</a><br></p>'),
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
