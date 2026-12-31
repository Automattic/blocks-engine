<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$classes = htmlspecialchars(json_encode(array('desktop' => 'field', 'mobile' => 'field small'), JSON_THROW_ON_ERROR), ENT_QUOTES);
$css = '.open{display:block;width:300px;padding:16px;border:1px solid;text-align:center}.text{font-size:20px;line-height:24px;text-align:left;width:100%}.small .text{font-size:14px;line-height:21px}';
$compile = static function (string $device) use ($css): array {
    $html = '<!doctype html><html lang="en"><head><title>Notes</title><style>' . $css . '</style></head><body><main><p>Intro</p>'
        . '<button class="open"><div class="field"' . $device . '><div class="text"><span class="hint">Write a note</span></div></div></button></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    $markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
    $styles = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $assets = array();
    foreach ($plan['writes'] as $write) {
        if ('theme.json' !== $write['target_path']) continue;
        $settings = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR)['settings'] ?? array();
        foreach ($settings['typography']['fontSizes'] ?? array() as $size) $assets[] = '--wp--preset--font-size--' . $size['slug'] . ':' . $size['size'];
    }
    return array($markup, ':root{' . implode(';', $assets) . '}' . $styles);
};

[$markup, $styles] = $compile(' ' . CaptureEvidence::DEVICE_CLASS . '="' . $classes . '"');
$frame = '<!doctype html><style>' . $styles . '</style>' . $markup;
$browser = '<!doctype html><body>';
foreach (array('desktop', 'mobile') as $device) $browser .= '<iframe data-device="' . $device . '" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>';
$browser .= <<<'HTML'
<script>
onload = () => {
    document.body.dataset.result = JSON.stringify(Array.from(document.querySelectorAll('iframe'), frame => {
        const doc = frame.contentDocument;
        // As the front end swaps the captured classes.
        for (const node of doc.querySelectorAll('[data-blocks-engine-capture-device-class]')) {
            const classes = JSON.parse(node.getAttribute('data-blocks-engine-capture-device-class'));
            node.classList.remove(...Object.values(classes).flatMap(value => value.split(/\s+/)));
            node.classList.add(...classes[frame.dataset.device].split(/\s+/));
        }
        const text = doc.createTreeWalker(doc.querySelector('button'), NodeFilter.SHOW_TEXT).nextNode();
        const style = frame.contentWindow.getComputedStyle(text.parentElement);
        const range = doc.createRange();
        range.selectNode(text);
        // The padding presets are not in this page, so only the border is left.
        const inset = range.getBoundingClientRect().left - doc.querySelector('button').getBoundingClientRect().left;
        return [text.data, style.fontSize, style.lineHeight, Math.round(inset)];
    }));
};
</script>
HTML;
$file = tempnam(sys_get_temp_dir(), 'button-label-') . '.html';
try {
    file_put_contents($file, $browser);
    $output = shell_exec(HeadlessChrome::command(HeadlessChrome::find(true)) . ' --dump-dom --virtual-time-budget=2000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    preg_match('/data-result="([^"]+)"/', (string) $output, $match);
    $result = html_entity_decode($match[1] ?? '', ENT_QUOTES);
} finally {
    unlink($file);
    unlink(substr($file, 0, -5));
}
$assert('[["Write a note","20px","24px",1],["Write a note","14px","21px",1]]' === $result, 'Each device keeps its label text at the box edge: ' . $result);

[$plain] = $compile('');
$assert(1 === preg_match('/<button[^>]*>Write a note<\/button>/', $plain), 'A box all devices agree on still folds: ' . $plain);

echo "Button labels keep the boxes whose classes a device swaps.\n";
