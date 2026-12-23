<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// #9377: the space between an inline image and the text after it is trimmed
// when the text becomes its own paragraph. Each case holds the line's markup,
// whether the image keeps a space after it, and any style the line adds.
$image = '<img src="/a.png" width="100" height="40" alt="A">';
$cases = array(
    'image, space, text' => array("{$image} Some text", true),
    'line break in the markup' => array("\n{$image}\nSome text\n", true),
    'space before a comment' => array("{$image} <!-- note -->Some text", true),
    'image between two texts' => array("Before {$image} Some text", true),
    'text before a block' => array("{$image} Some text<p>More</p>", true),
    'picture' => array("<picture>{$image}</picture> Some text", true),
    'inline element, then loose text' => array("{$image} <strong>Some</strong> text", true),
    // These must keep their current behavior.
    'text touching the image' => array("{$image}Some text", false),
    'inline element touching the image' => array("{$image}<strong>Some</strong> text", false),
    'space inside the inline element' => array("{$image}<span> Some</span> text", false),
    'space at the start of an inline block' => array("{$image}<span style=\"display:inline-block\"> Some</span> text", false),
    'space between elements only' => array("{$image} <span>Some text</span>", false),
    'text at a line start' => array('<img src="/a.png" width="100" height="40" alt="A" style="display:block"> Some text', false),
    'text beside a floated image' => array('<img src="/a.png" width="100" height="40" alt="A" style="float:left"> Some text', false),
    'flex items' => array("{$image} Some text", false, 'display:flex'),
    'grid items' => array("{$image} Some text", false, 'display:grid'),
);

$chrome = HeadlessChrome::find();
$failures = array();
$measured = array('source' => array(), 'compiled' => array());
foreach ($cases as $case => $row) {
    list($line, $gap) = $row;
    $style = $row[2] ?? '';
    $source = "<!doctype html><html><head><meta charset=\"utf-8\"><title>Line</title><style>body{margin:0}.line{font:16px Arial,sans-serif;{$style}}</style></head><body><main><div class=\"line\">{$line}</div></main></body></html>";
    $site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toArray()['source_reports']['compiled_site'];
    $markup = $site['pages'][0]['block_markup'];
    $css = implode("\n", array_column(array_filter($site['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
    if (!str_contains($markup, '<!-- wp:image ') || !str_contains($markup, '<!-- wp:paragraph ')) {
        $failures[] = "{$case}: the image and its text must be separate blocks.";
    }
    if ($gap !== str_contains($markup, 'blocks-engine-synthetic-text-gap')) {
        $failures[] = "{$case}: the image must " . ($gap ? 'keep' : 'not gain') . ' a space after it.';
    }
    $measured['source'][$case] = $source;
    $measured['compiled'][$case] = '<!doctype html><meta charset="utf-8"><style>' . $css . '</style>' . $markup;
}

if ('' !== $chrome) {
    // Every line is measured in one page: how far the text starts from the image.
    $frames = '';
    foreach ($measured as $side => $documents) {
        foreach ($documents as $case => $html) {
            // An image that fails to load collapses to its alt text, so load one.
            $html = preg_replace('/(<img\b[^>]*\ssrc=")[^"]*/', '$1data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', $html);
            $frames .= '<iframe style="width:600px" data-side="' . $side . '" data-case="' . htmlspecialchars($case, ENT_QUOTES) . '" srcdoc="' . htmlspecialchars($html, ENT_QUOTES) . '"></iframe>';
        }
    }
    $file = tempnam(HeadlessChrome::tempDirectory(), 'image-text-gap-') . '.html';
    file_put_contents($file, '<!doctype html><meta charset="utf-8">' . $frames . <<<'JS'
<script>
window.onload = () => {
    const starts = {source: {}, compiled: {}};
    for (const frame of document.querySelectorAll('iframe')) {
        const doc = frame.contentDocument;
        const image = doc.querySelector('img').getBoundingClientRect();
        const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const at = walker.currentNode.data.indexOf('Some');
            if (at < 0) continue;
            const range = doc.createRange();
            range.setStart(walker.currentNode, at);
            range.setEnd(walker.currentNode, at + 1);
            const text = range.getBoundingClientRect();
            starts[frame.dataset.side][frame.dataset.case] = [text.x - image.right, text.y - image.y];
            break;
        }
    }
    const report = document.createElement('pre');
    report.id = 'starts';
    report.textContent = JSON.stringify(starts);
    document.body.append(report);
};
</script>
JS);
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#starts');
    unlink($file);
    preg_match('/<pre id="starts">(.*?)<\/pre>/s', $dom, $match);
    $starts = json_decode(html_entity_decode($match[1] ?? '{}'), true);
    foreach (array_keys($cases) as $case) {
        $from = $starts['source'][$case] ?? null;
        $to = $starts['compiled'][$case] ?? null;
        if (null === $from || null === $to || abs($from[0] - $to[0]) > 0.05 || abs($from[1] - $to[1]) > 0.5) {
            $failures[] = "{$case}: the text must start where it does in the source: " . json_encode(array('source' => $from, 'compiled' => $to));
        }
    }
}
if (array() !== $failures) {
    throw new RuntimeException("\n" . implode("\n", $failures));
}
echo 'image text whitespace gap: ok' . ('' === $chrome ? ' (layout not measured: no Chrome)' : '') . "\n";
