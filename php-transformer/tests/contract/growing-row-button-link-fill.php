<?php
declare(strict_types=1);

/**
 * A link button with an authored width that grows in a flex row must fill the
 * box its wrapper grows to, so its centred label sits where the source put it.
 * The wrapper is the flex item in the import; the link inside keeps the
 * authored width and fills the wrapper only where the source control grows.
 * Every button box and label is compared with the source in Chromium.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0;font:16px/1.5 sans-serif}.row{display:flex;gap:10px;margin:10px}'
    . '.act{display:flex;align-items:center;justify-content:center;width:fit-content;padding:10px 16px;border:1px solid #234;background:#fff;color:#234;text-decoration:none}'
    . '.grow{flex:auto}@media (max-width:680px){.phone{flex:1 1 auto}.still{flex:none}.stack{flex-direction:column}}';
// Rows: name => [row class, link class, widths at which the source link grows wider than its label].
$cases = array(
    'growing link' => array('row', 'act grow', array(390, 768, 1440)),
    'link that does not grow' => array('row', 'act', array()),
    'growth inside a media query' => array('row', 'act phone', array(390)),
    'growth a media query ends' => array('row', 'act grow still', array(768, 1440)),
    'row that stacks in a media query' => array('row stack', 'act grow', array(768, 1440)),
);
$body = '';
foreach ($cases as [$row, $link]) {
    $body .= '<div class="' . $row . '"><button type="button" class="act">Book</button><a class="' . $link . '" href="/route">Route</a></div>';
}
$result = (new HtmlTransformer())->transform('<!doctype html><html><head><title>Visit</title><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>')->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
if (2 * count($cases) !== substr_count($markup, '<!-- wp:button ')) throw new RuntimeException('Every control imports as a native core/button: ' . $markup);

$browser = HeadlessChrome::find();
if ('' === $browser) {
    return;
}

// Core's button rules that reach the wrappers and the link.
$sheet = '.wp-block-button__link{align-content:center;box-sizing:border-box;display:inline-block;height:100%;text-align:center;word-break:break-word}'
    . '.wp-block-buttons{display:flex;flex-wrap:wrap;align-items:center;gap:.5em}';
foreach ($result['assets'] ?? array() as $asset) {
    if ('css' === ($asset['kind'] ?? '')) $sheet .= "\n" . $asset['content'];
}
$documents = array(
    '<!doctype html><style>' . $css . '</style><main>' . $body . '</main>',
    '<!doctype html><style>body{margin:0}</style><style>' . $sheet . '</style>' . $markup,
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
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('iframe')].map(frame => [...frame.contentDocument.querySelectorAll('button, a')].map(control => {
        const label = frame.contentDocument.createRange();
        label.selectNodeContents(control);
        const box = control.getBoundingClientRect();
        return [box.x, box.y, box.width, box.height, label.getBoundingClientRect().x];
    })));
});</script>
HTML;
$page = tempnam(sys_get_temp_dir(), 'growing-row-button-') . '.html';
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
        if (in_array($width, $cases[$name][2], true) !== ($source[2 * $index + 1][2] > 150)) throw new RuntimeException("{$name} at {$width}: fixture premise");
        foreach (array('sibling button', 'link') as $offset => $control) {
            $pair = array($source[2 * $index + $offset], $import[2 * $index + $offset]);
            $differs = max(array_map(static fn (float|int $a, float|int $b): float => abs($a - $b), ...$pair)) > 0.6;
            if ($differs) $failures[] = "{$name}, {$control} at {$width}: source " . json_encode($pair[0]) . ', import ' . json_encode($pair[1]);
        }
    }
}
if (array() !== $failures) throw new RuntimeException("\n" . implode("\n", $failures));
echo 'PASS: ' . 2 * count($cases) * count($widths) . " button boxes and labels match the source\n";
