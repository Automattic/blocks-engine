<?php
declare(strict_types=1);

/**
 * A <figure>, <dl> or image paragraph written as another block keeps the browser's default
 * margins on every side the author leaves unset, and no others: each text
 * renders where the source page puts it. An image paragraph's own inline font
 * and margins move to the image block.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$chrome = HeadlessChrome::find(true);

$cards = '<figure class="card"><div>One</div><div>Two</div></figure>';
$quote = '<figure class="verse"><blockquote><p>Line</p></blockquote><figcaption>Name</figcaption></figure>';
$plainQuote = '<figure class="verse"><blockquote>Line</blockquote><figcaption>Name</figcaption></figure>';
$list = '<dl class="box"><dt>Email</dt><dd><button type="button">Copy</button></dd></dl>';
$image = '<p><img src="a.png" width="100" height="50" style="vertical-align:middle"></p>';
$photos = '<img src="a.png" width="100" height="50" style="vertical-align:middle"><img src="b.png" width="100" height="50" style="vertical-align:middle">';
$cases = array(
    'figure'                             => array('', $cards),
    'figure with one child'              => array('', '<figure><div>Only</div></figure>'),
    'figure with its own font size'      => array('.card{font-size:30px}', $cards),
    'figure centred by its inline sides' => array('.card{width:200px;margin-inline:auto}', $cards),
    'figure with block sides set'        => array('.card{margin-block:5px 0}', $cards),
    'figure margin in a media rule'      => array('@media(max-width:800px){.card{margin:3px}}', $cards),
    'figure in a flex row'               => array('.row{display:flex}', '<div class="row">' . $cards . '</div>'),
    'figure reset'                       => array('figure{margin:0}', $cards),
    'description list'                   => array('dd{margin:0}.box{font-size:20px}', $list),
    'description list reset'             => array('dl,dd{margin:0}', $list),
    'list block that stays a dl'         => array('dl{margin:4px 0}dd{margin:0}', '<dl><div><dt>Email</dt><dd>Address</dd></div></dl>'),
    'everything reset'                   => array('*{margin:0}', $cards . $quote . $list),
    'everything reset in a layer'        => array('@layer base{*{margin:0}.card{margin-top:7px}}', $cards . $quote),
    'caption above a quotation'          => array('.verse{padding-block:3rem}', '<section style="background:#123;color:#fff"><figure class="verse"><figcaption>Title</figcaption><blockquote><p>Line</p></blockquote></figure></section>'),
    'figure in a background section'     => array('.band{background:linear-gradient(#123c,#123c),url(b.jpg) center/cover;color:#fff}@media(max-width:800px){.band{display:block}}', '<section class="band">' . $cards . '</section>'),
    // A gallery that stands for another element adds no margin.
    'images in a box'                    => array('', "<div>$photos</div>"),
    'images in a box with a margin'      => array('.photos{margin:0 0 30px}', "<div class=\"photos\">$photos</div>"),
    'images in a box inside a section'   => array('', "<section><p>Text</p><div>$photos</div><p>More</p></section>"),
    'quotation reset, figure not'        => array('blockquote{margin:0}', $quote),
    'plain quotation reset, figure not'  => array('blockquote{margin:0}', $plainQuote),
    'figure reset, quotation not'        => array('figure{margin:0}', $quote),
    'image paragraph'                    => array('', $image),
    'image paragraph, type on the image' => array('p{margin:1em 0}', str_replace('style="', 'style="font-size:40px;', $image)),
    'image paragraph reset'              => array('p{margin:0}', $image),
    'image paragraph, everything reset'  => array('*{margin:0}', $image),
    'image paragraph, type from a rule'  => array('.big{font-size:30px}', str_replace('<p>', '<p class="big">', $image)),
    'image paragraph, inline margin'     => array('', str_replace('<p>', '<p style="font-size:30px;margin:0 0 1.5em">', $image)),
    'linked image paragraph, inline font' => array('p{margin:1em 0}', '<p style="font:30px/2 sans-serif"><a href="b.html"><img src="a.png" width="100" height="50"></a></p>'),
);

$frames = array();
foreach ( $cases as $name => list($css, $body) ) {
    $source = '<!doctype html><html><head><style>body{margin:0;font:16px/1.5 sans-serif}' . ( $body === $image ? 'h3' : 'h3,p' ) . '{margin:0}' . $css . '</style></head><body><main><h3>Before</h3>' . $body . '<h3>After</h3></main></body></html>';
    $result = (new HtmlTransformer())->transform($source, array( 'static_site' => true ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with((string) ($asset['path'] ?? ''), '.css') ? (string) $asset['content'] : '', $result['assets'] ?? array()));
    $copy = '<!doctype html><html><head><style>:where(figure){margin:0 0 1em}.wp-block-quote>cite{display:block}.wp-block-cover{position:relative;display:flex;align-items:center;justify-content:center;min-height:430px;box-sizing:border-box;overflow:clip}.wp-block-cover__inner-container{position:relative;width:100%}.wp-block-cover__image-background,.wp-block-cover__background{position:absolute;inset:0}</style><style>' . $styles . '</style></head><body>' . $result['serialized_blocks'] . '</body></html>';
    $frames[] = array( $name, $source, $copy );
}

$page = tempnam(sys_get_temp_dir(), 'ua-margin-') . '.html';
file_put_contents($page, '<!doctype html><meta charset="utf-8"><body><script>
const cases = ' . json_encode($frames, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';
const measure = (html, width) => new Promise(done => {
    const frame = document.createElement("iframe");
    frame.style.cssText = `width:${width}px;height:600px;border:0`;
    frame.srcdoc = html;
    frame.onload = () => {
        const doc = frame.contentDocument, texts = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT), found = [];
        while (texts.nextNode()) {
            if (!texts.currentNode.data.trim()) continue;
            const range = doc.createRange();
            range.selectNodeContents(texts.currentNode);
            const box = range.getBoundingClientRect();
            found.push(`${texts.currentNode.data.trim()} ${Math.round(box.left)},${Math.round(box.top)}`);
        }
        for (const section of doc.querySelectorAll("section")) {
            const box = section.getBoundingClientRect();
            found.push(`section ${Math.round(box.top)}+${Math.round(box.height)}`);
        }
        frame.remove();
        done(found.join(" | "));
    };
    document.body.append(frame);
});
(async () => {
    const failures = [];
    for (const [name, source, copy] of cases) for (const width of [390, 768, 1440]) {
        const [expected, actual] = [await measure(source, width), await measure(copy, width)];
        if (expected !== actual) failures.push(`${name} at ${width}: source ${expected}; copy ${actual}`);
    }
    const report = document.createElement("pre");
    report.id = "report";
    report.textContent = JSON.stringify(failures);
    document.body.append(report);
})();
</script>');
$dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $page, '#report');
@unlink($page);

if ( 1 !== preg_match('#<pre id="report">(.*?)</pre>#s', $dom, $match) ) {
    throw new RuntimeException('The browser did not report its measurements.');
}
$failures = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo 'Lowered figures and description lists keep the browser margins (' . count($cases) . " cases).\n";
