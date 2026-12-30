<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A universal reset is published once when nothing overrides `*`, and keeps
// its projected arms when a core or engine class rule would (#5589).

// WordPress core block styles for the blocks below (block-library/style.css).
$core = '.wp-block-button__link{box-sizing:border-box;display:inline-block;text-align:center;word-break:break-word}'
    . ':where(.wp-block-button__link){padding:calc(.667em + 2px) calc(1.333em + 2px)}'
    . '.wp-block-group,.wp-block-columns,.wp-block-column{box-sizing:border-box}'
    . '.wp-block-table table{border-collapse:collapse;width:100%}.wp-block-table td,.wp-block-table th{border:1px solid;padding:.5em}';
$author = '.go{display:inline-block;width:160px;padding:9px;background:#eee;border:2px solid;transition:color .4s}.rates td{width:120px;transition:color .4s}'
    . 'em{display:inline-block;width:80px;border:4px solid}em::before{content:"";display:inline-block;width:20px;border:3px solid}.side{width:150px;border:5px solid}';
$blocks = '<p>Read <em>this</em> first.</p><a class="go" href="/go">Start</a>'
    . '<table class="rates"><thead><tr><th>Plan</th></tr></thead><tbody><tr><td>Solo</td></tr></tbody></table>';
$layoutTable = '<table width="400"><tr><td class="side" width="150"><p>Left</p><p>More</p></td><td><h2>Right</h2><p>Text</p></td></tr></table>';

$borderBox = array('td' => 'border-box', '.wp-block-button__link' => 'border-box', 'em' => 'border-box', 'em::before' => 'border-box');
$cases = array(
    'box-sizing reset' => array(
        'reset' => '*,*::before,*::after{box-sizing:border-box}', 'body' => $blocks, 'property' => 'box-sizing', 'expected' => $borderBox, 'once' => true,
    ),
    'reduced-motion reset' => array(
        'reset' => '@media(prefers-reduced-motion:reduce){*,*::before,*::after{transition-duration:.01ms!important}}', 'body' => $blocks,
        'property' => 'transition-duration', 'expected' => array_fill_keys(array_keys($borderBox), '1e-05s'), 'once' => true,
    ),
    'padding reset core overrides' => array(
        'reset' => '*{margin:0;padding:0}', 'body' => $blocks, 'property' => 'padding-left', 'expected' => array('td' => '0px', 'th' => '0px'), 'once' => false,
    ),
    'box-sizing reset the layout-table cell overrides' => array(
        'reset' => '*{box-sizing:border-box}', 'body' => $layoutTable, 'property' => 'box-sizing', 'expected' => array('.side' => 'border-box'), 'once' => false,
    ),
);

$chrome = HeadlessChrome::find();
foreach ($cases as $name => $case) {
    $html = '<!doctype html><html><head><title>Plans</title><style>' . $case['reset'] . $author . '</style></head><body><main>' . $case['body'] . '</main></body></html>';
    $site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['compiled_site'];
    $css = '';
    foreach ($site['assets'] as $asset) {
        if ('css' === $asset['kind']) $css .= $asset['content'] . "\n";
    }

    if ($case['once']) {
        // Every rule that holds only the reset, compared with what the author wrote.
        preg_match('/([^{}]+)(\{[^{}]+\})\}?$/', $case['reset'], $authored);
        preg_match_all('/[^{}]+' . preg_quote($authored[2], '/') . '/', $css, $published);
        $bytes = strlen(implode('', array_map('trim', $published[0])));
        if (0 === $bytes || $bytes > 2 * strlen($authored[1] . $authored[2])) {
            throw new RuntimeException("{$name}: the reset is published in {$bytes} bytes: " . implode("\n", $published[0]));
        }
    }

    if ('' === $chrome) continue;
    $page = HeadlessChrome::tempDirectory() . '/universal-reset-' . bin2hex(random_bytes(6)) . '.html';
    $script = 'const o={};for(const s of ' . json_encode(array_keys($case['expected'])) . '){const [q,p]=s.split("::");const e=document.querySelector(q);'
        . 'o[s]=e?getComputedStyle(e,p?"::"+p:null).getPropertyValue(' . json_encode($case['property']) . '):"missing"}'
        . 'const r=document.createElement("pre");r.id="measured";r.textContent=JSON.stringify(o);document.body.append(r)';
    file_put_contents($page, '<!doctype html><style>' . $core . '</style><style>' . $css . '</style><body>' . $site['pages'][0]['block_markup'] . '<script>' . $script . '</script>');
    try {
        $dom = (string) shell_exec(HeadlessChrome::command($chrome) . ' --force-prefers-reduced-motion --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    } finally {
        unlink($page);
    }
    if (1 !== preg_match('/<pre id="measured">(.*?)<\/pre>/s', $dom, $match)) throw new RuntimeException("{$name}: Chrome reported no measurements.");
    $measured = json_decode(html_entity_decode($match[1]), true, 8, JSON_THROW_ON_ERROR);
    if ($measured !== $case['expected']) {
        throw new RuntimeException("{$name}: expected " . json_encode($case['expected']) . ', got ' . json_encode($measured));
    }
}
echo "Universal reset arms passed\n";
