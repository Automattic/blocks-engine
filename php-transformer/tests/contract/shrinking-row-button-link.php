<?php
declare(strict_types=1);

/**
 * A flex item shrinks in proportion to its content box, so a padded link in a
 * row too narrow for its items gives up less width than an unpadded box of the
 * same size. In the import the core/buttons wrapper is the flex item and the
 * padding sits on the link inside it; the link must still get the source width,
 * and a button that does not shrink must keep its box.
 * Every row's items are compared with the source in Chromium.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = '*{box-sizing:border-box}body{margin:0;font:16px/1.5 sans-serif}p{margin:0}'
    . '.row{display:flex;align-items:center;justify-content:space-between;gap:24px;margin:10px}'
    . '.act{display:inline-flex;align-items:center;justify-content:center;padding:10px 24px;border:1px solid transparent;background:#234;color:#fff;text-decoration:none}'
    . '.uneven{padding:10px 8px 10px 40px}.logical{padding:0;padding-inline:30px}.scaled{font-size:20px;padding:.5em 2em}.sized{width:300px}.based{flex-basis:320px}.fluid{padding:10px calc(8px + 2vw)}'
    . '.content{box-sizing:content-box}.plain{border:0}.rigid{flex-shrink:0}.oneline{white-space:nowrap}.stack{flex-direction:column}.start{align-items:flex-start}.wrap{flex-wrap:wrap}'
    . '@media (max-width:800px){.tight{padding:10px 12px}}@media (max-width:500px){.phone{flex-direction:column;align-items:flex-start}.phone .full{width:100%}}';
$long = 'Tell us what you would like to see on the day and we will suggest a good time to come along with your group.';
// Rows: name => [row class, link class, text, widths at which the source link is narrower than its one-line label].
$cases = array(
    'padded link' => array('row', 'act', $long, array(390, 768)),
    'uneven padding' => array('row', 'act uneven', $long, array(390, 768)),
    'logical padding, no border' => array('row', 'act logical plain', $long, array(390, 768)),
    'padding relative to the link font' => array('row', 'act scaled', $long, array(390, 768)),
    'viewport-relative padding' => array('row', 'act fluid', $long, array(390, 768)),
    'content-box link' => array('row', 'act content', $long, array(390, 768)),
    'padding changed in a media query' => array('row', 'act tight', $long, array(390, 768)),
    'row that stacks on phones' => array('row phone', 'act', $long, array(768)),
    'full width once stacked' => array('row phone', 'act full', $long, array(768)),
    'authored width' => array('row', 'act sized', $long, array(390, 768)),
    'authored basis' => array('row', 'act based', $long, array(390, 768)),
    'row wide enough above phones' => array('row', 'act', 'Short text', array(390)),
    'link that may not shrink' => array('row', 'act rigid', $long, array()),
    'label on one line' => array('row', 'act oneline', $long, array()),
    'column' => array('row stack', 'act', $long, array()),
    'column, start aligned' => array('row stack start', 'act', $long, array()),
    'wrapping row' => array('row wrap', 'act', $long, array()),
);
$body = '';
foreach ($cases as [$row, $link, $text]) {
    $body .= '<section class="' . $row . '"><div><h2>Plan a visit</h2><p>' . $text . '</p></div><a class="' . $link . '" href="/visit">Arrange a guided morning tour</a></section>';
}
$result = (new HtmlTransformer())->transform('<!doctype html><html><head><title>Visit</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>')->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
if (count($cases) !== substr_count($markup, '<!-- wp:button ')) throw new RuntimeException('Every link imports as a native core/button: ' . $markup);

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

// Core's button rules that reach the wrappers and the link.
$sheet = '.wp-block-button__link{align-content:center;box-sizing:border-box;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . '.wp-block-buttons{box-sizing:border-box;display:flex;flex-wrap:wrap;align-items:center;gap:.5em}.wp-block-buttons .wp-block-button__link{width:100%}';
foreach ($result['assets'] ?? array() as $asset) {
    if ('css' === ($asset['kind'] ?? '')) $sheet .= "\n" . $asset['content'];
}
$documents = array(
    '<!doctype html><style>' . $css . '</style><main>' . $body . '</main>',
    '<!doctype html><style>' . $sheet . '</style>' . $markup,
);
$widths = array(390, 768, 1440);
$html = '<!doctype html><body>';
foreach ($widths as $width) {
    foreach ($documents as $document) {
        $html .= '<iframe style="width:' . $width . 'px;height:700px;border:0" srcdoc="' . htmlspecialchars($document, ENT_QUOTES) . '"></iframe>';
    }
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('iframe')].map(frame => [...frame.contentDocument.querySelectorAll('p, a')].map(item => {
        const label = frame.contentDocument.createRange();
        label.selectNodeContents(item);
        const box = item.getBoundingClientRect(), text = label.getBoundingClientRect();
        return [box.x, box.width, box.height, text.x, text.height];
    })));
});</script>
HTML;
$page = tempnam(sys_get_temp_dir(), 'shrinking-row-button-') . '.html';
try {
    file_put_contents($page, $html);
    $dom = (string) shell_exec(HeadlessChrome::command($browser) . ' --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
} finally {
    @unlink($page);
    @unlink(substr($page, 0, -5));
}
if (! preg_match('/data-measurements="([^"]+)"/', $dom, $match)) throw new RuntimeException('Browser did not return button measurements');
$measured = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);

$failures = array();
foreach ($widths as $frame => $width) {
    [$source, $import] = array($measured[2 * $frame], $measured[2 * $frame + 1]);
    foreach (array_keys($cases) as $index => $name) {
        // A label squeezed onto a second line is taller than one 24px or 30px line.
        if (in_array($width, $cases[$name][3], true) !== ($source[2 * $index + 1][4] > 36)) throw new RuntimeException("{$name} at {$width}: fixture premise " . json_encode($source[2 * $index + 1]));
        foreach (array('text', 'link') as $offset => $item) {
            $pair = array($source[2 * $index + $offset], $import[2 * $index + $offset]);
            $differs = max(array_map(static fn (float|int $a, float|int $b): float => abs($a - $b), ...$pair)) > 0.6;
            if ($differs) $failures[] = "{$name}, {$item} at {$width}: source " . json_encode($pair[0]) . ', import ' . json_encode($pair[1]);
        }
    }
}
if (array() !== $failures) throw new RuntimeException("\n" . implode("\n", $failures));
echo 'PASS: ' . 2 * count($cases) * count($widths) . " row items match the source\n";
