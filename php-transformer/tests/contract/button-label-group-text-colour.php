<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

// A projected resting rule must yield to a group edit without taking away
// the source's interaction colour or the button's own text-colour control.

$html = '<!doctype html><html><head><style>'
    . '.panel .action{display:block;width:142px;height:42px;background:#274060;border:1px solid #274060}'
    . '.action .cluster{display:flex;align-items:center;width:100%}'
    . '.panel .action .caption{color:#facade;white-space:nowrap}'
    . '@media (max-width:600px){.panel .action .caption{color:#ddccbb}}'
    . '.panel:focus-within .caption{color:#ffeedd}'
    . '.icon::before{content:"›"}'
    . '</style></head><body><main><div class="panel"><p>Today’s menu</p>'
    . '<a class="action button" href="/menu"><span class="cluster"><span class="caption">See the menu</span>'
    . '<span class="icon" aria-hidden="true"></span></span></a></div></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$sheet = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$page = '<!doctype html><style>:root :where(.wp-element-button){color:white}</style><style>' . $sheet . '</style>' . $result['serialized_blocks'] . <<<'HTML'
<script>
(() => {
    const link = document.querySelector('.wp-block-button__link');
    const label = link?.querySelector('.caption');
    const group = link?.closest('.panel');
    if (!label || !group) {
        document.body.innerHTML = '<pre id="measurement">Missing button label or group</pre>';
        return;
    }
    const color = () => getComputedStyle(label).color;
    const seen = [color()];
    group.classList.add('has-text-color');
    group.style.color = '#123456';
    seen.push(color());
    link.focus();
    seen.push(color());
    link.blur();
    link.classList.add('has-text-color');
    link.style.color = '#345678';
    seen.push(color());
    document.body.innerHTML = '<pre id="measurement">' + seen.join(' / ') + '</pre>';
})();
</script>
HTML;
$file = sys_get_temp_dir() . '/button-label-group-' . bin2hex(random_bytes(6)) . '.html';
file_put_contents($file, $page);
try {
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
} finally {
    unlink($file);
}
if (!str_contains($dom, '>rgb(250, 202, 222) / rgb(18, 52, 86) / rgb(255, 238, 221) / rgb(52, 86, 120)</pre>')) {
    throw new RuntimeException('Expected the source, group, focus and button colours in order: ' . strstr($dom, '<pre'));
}
// Many resting rules can paint the same label; they share one link rule.
if ( 1 !== preg_match_all('/\.wp-block-button__link[^{}]*\{color:inherit\}/', $sheet) ) {
    throw new RuntimeException('Expected one shared button link inheritance rule');
}
echo "Button label group text colour passed\n";
