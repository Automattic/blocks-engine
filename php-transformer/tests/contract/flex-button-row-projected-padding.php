<?php
declare(strict_types=1);

/**
 * A neutralized flex-row core/button keeps its source padding wherever the
 * projection placed it: inline on the link, or only in a projected author
 * rule. The transferred flex-container padding fallback (#2049) still replaces
 * core's .wp-element-button padding on a link with no padding of its own.
 * Measured in Chromium against core's button padding rules.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$compile = static function (string $body, string $css): array {
    $page = '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page, 'site.css' => $css)))->toArray();
    if (! in_array($result['status'] ?? '', array('success', 'success_with_warnings'), true)) throw new RuntimeException('The fixture compiles: ' . json_encode($result['errors'] ?? null));
    $sheets = array('before-author' => '', 'author' => '', 'after-author' => '');
    foreach ($result['assets'] ?? array() as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        $placement = (string) ($asset['stylesheet_placement'] ?? 'author');
        $sheets[isset($sheets[$placement]) ? $placement : 'author'] .= (string) ($asset['content'] ?? '') . "\n";
    }
    return array('markup' => (string) ($result['serialized_blocks'] ?? ''), 'css' => $sheets['before-author'] . $sheets['author'] . $sheets['after-author']);
};

// Core's button padding as WordPress prints it after the theme's stylesheets:
// block-library's zero-specificity default, then global styles' (0,1,0) rule.
$coreCss = ':where(.wp-block-button__link){padding:calc(.667em + 2px) calc(1.333em + 2px)}'
    . ':root :where(.wp-element-button, .wp-block-button__link){padding-top:calc(0.667em + 2px);padding-right:calc(1.333em + 2px);padding-bottom:calc(0.667em + 2px);padding-left:calc(1.333em + 2px)}';

$chips = $compile(
    '<div class="row"><button class="filter-chip flex items-center pl-[13px] pr-[13px] is-active" type="button">Todo</button>'
    . '<button class="filter-chip flex items-center pl-[13px] pr-[13px]" type="button">Aretes</button></div>',
    '.row{display:flex;gap:8px}.flex{display:flex}.items-center{align-items:center}.pl-\[13px\]{padding-left:13px}.pr-\[13px\]{padding-right:13px}.filter-chip{font-size:13px;line-height:21px}'
);
$lockup = $compile(
    '<a class="flex items-center gap-3" href="/" role="button"><img src="logo.png" alt="" width="56" height="56"><span>Brand Name</span></a>',
    '.flex{display:flex}.items-center{align-items:center}.gap-3{gap:12px}'
);
$padded = $compile(
    '<div class="row"><span>Mode</span><button class="flex items-center px-3 py-1" type="button"><img src="i.png" alt="" width="14" height="14">Configure</button></div>',
    '.row{display:flex;flex-wrap:wrap}.flex{display:flex}.items-center{align-items:center}.px-3{padding-left:12px;padding-right:12px}.py-1{padding-top:4px;padding-bottom:4px}'
);
$neutralButton = SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS;
foreach (array('chips' => $chips, 'lockup' => $lockup, 'padded' => $padded) as $name => $compiled) {
    if (! str_contains($compiled['markup'], $neutralButton) || ! preg_match('/class="wp-block-button [^"]*\bflex\b/', $compiled['markup'])) {
        throw new RuntimeException($name . ': the source flex control imports as a neutralized flex button: ' . $compiled['markup']);
    }
}
// The site plan can carry a control's padding only in its projected author
// rules (no inline block style on the link); the source padding still wins.
$stylesheetOnly = (string) preg_replace('/(<(?:a|button)\b[^>]*\bwp-block-button__link\b[^>]*?) style="[^"]*"/', '$1', $chips['markup']);
if ($stylesheetOnly === $chips['markup']) throw new RuntimeException('The chip links carry an inline block style to strip.');

// Rows: name => [compiled, markup, expected link padding [top, right, bottom, left] in px].
$cases = array(
    'utility padding inline on the link' => array($chips, $chips['markup'], array(0, 13, 0, 13)),
    'utility padding only in projected author rules' => array($chips, $stylesheetOnly, array(0, 13, 0, 13)),
    'unpadded flex lockup drops core button padding (#2049)' => array($lockup, $lockup['markup'], array(0, 0, 0, 0)),
    'inline source padding stays authoritative (#5208)' => array($padded, $padded['markup'], array(4, 12, 4, 12)),
);

$browser = getenv('CHROME_PATH') ?: (is_executable('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome') ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : trim((string) shell_exec('command -v chromium || command -v google-chrome || true')));
if ('' === $browser) {
    // Public emitted-CSS fallback when no real browser is installed: the
    // fallback is an ordinary declaration, so any projected padding outranks it.
    $rule = LayoutParticipation::transferredFlexContainerPaddingRule('.' . $neutralButton . '.flex,.' . $neutralButton . '.inline-flex');
    if (! str_contains($chips['css'], $rule) || str_contains($rule, '!important')) throw new RuntimeException('The transferred padding fallback yields to projected padding: ' . $rule);
    echo "PASS: emitted transferred padding fallback (no Chromium)\n";
    return;
}

$scratch = sys_get_temp_dir() . '/flex-button-padding-' . bin2hex(random_bytes(6));
mkdir($scratch);
$page = $scratch . '/page.html';
$html = '<!doctype html><body>';
foreach ($cases as [$compiled, $markup]) {
    $frame = '<!doctype html><html><head><style>body{margin:0;font-size:16px}</style><style>' . $compiled['css'] . '</style><style>' . $coreCss . '</style></head><body>' . $markup . '</body></html>';
    $html .= '<iframe style="width:390px;height:200px;border:0" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>';
}
$html .= <<<'HTML'
<script>addEventListener('load', () => {
    document.body.dataset.measurements = JSON.stringify([...document.querySelectorAll('body > iframe')].map(frame => {
        const links = [...frame.contentDocument.querySelectorAll('.wp-block-button__link')];
        return links.map(link => { const style = frame.contentWindow.getComputedStyle(link); return ['top', 'right', 'bottom', 'left'].map(side => parseFloat(style['padding-' + side])); });
    }));
});</script>
HTML;
try {
    file_put_contents($page, $html);
    $dom = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($browser) . ' --headless --no-sandbox --disable-gpu --dump-dom ' . escapeshellarg('file://' . $page) . ' 2>/dev/null');
    if (! preg_match('/data-measurements="([^"]+)"/', (string) $dom, $match)) throw new RuntimeException('Browser did not return button padding measurements');
    $measurements = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    $index = 0;
    foreach ($cases as $name => [, , $expected]) {
        $links = $measurements[$index++];
        if (array() === $links) throw new RuntimeException($name . ': no button link rendered');
        foreach ($links as $actual) {
            if (array_map('floatval', $expected) !== array_map('floatval', $actual)) throw new RuntimeException($name . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual)));
        }
        echo "PASS: {$name}\n";
    }
} finally {
    array_map('unlink', glob($scratch . '/*') ?: array());
    rmdir($scratch);
}
