<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$attribute = static fn(string $name, array $values): string => ' ' . $name . '="' . htmlspecialchars(json_encode($values, JSON_THROW_ON_ERROR), ENT_QUOTES) . '"';
$desktop = '--unit:23px;--measure:480px;--ink:#224466;line-height:1.6;text-align:right';
$mobile = '--unit:17px;--measure:320px;--ink:#663322;line-height:1.25;text-align:left';
$html = '<!doctype html><html lang="en"><head><title>Field notes</title><link rel="stylesheet" href="notes.css"></head><body><main>'
    . '<section class="wide" style="' . $desktop . '"'
    . $attribute(CaptureEvidence::DEVICE_CLASS, array('desktop' => 'wide', 'mobile' => 'narrow'))
    . $attribute(CaptureEvidence::DEVICE_INLINE, array('desktop' => $desktop, 'mobile' => $mobile))
    . '><div class="notes"><p class="reading">Changing text</p><p class="steady">Steady text</p></div></section>'
    . '<p class="reading steady">Independent text</p></main></body></html>';
$css = ':root{--ink:#224466}.notes{--reading-size:var(--unit)}.reading{font-size:var(--reading-size,23px);color:var(--ink)}'
    . '.wide .reading{font-family:Georgia,serif;background-color:#efdfce;padding:12px;max-width:var(--measure)}'
    . '.narrow .reading{font-family:Arial,sans-serif;background-color:#cdefee;padding:6px;max-width:var(--measure)}'
    . '.steady{font-size:23px;color:#224466}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'notes.css' => $css)))->toWordPressSitePlanView()['wordpress_site_plan'];
$markup = implode('', array_column($plan['pages'], 'canonical_block_markup'));
$attrs = static function (string $text) use ($markup, $assert): array {
    $assert(1 === preg_match('/<!-- wp:paragraph (\{(?:(?! -->)[^\n])*\}) -->\s*<p[^>]*>' . preg_quote($text, '/') . '<\/p>/', $markup, $match), 'Expected a native paragraph for ' . $text . ': ' . $markup);
    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
};
$dependent = $attrs('Changing text');
$assert(array() === array_intersect_key($dependent, array_flip(array('fontSize', 'fontFamily', 'textColor', 'align'))) && empty($dependent['style']), 'No fixed presentation for dependent text: ' . json_encode($dependent));
foreach (array('Steady text', 'Independent text') as $text) {
    $assert(isset($attrs($text)['fontSize']), 'Independent font size still binds: ' . $markup);
}
$styles = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(str_contains($styles, 'var(--reading-size,23px)') && str_contains($styles, 'var(--measure)') && str_contains($styles, 'color:var(--ink)'), 'The source variable reads survive in CSS: ' . $styles);
$assert(str_contains($styles, '.wide') && str_contains($styles, '.narrow'), 'Both selector arms survive: ' . $styles);

// Replay the captured attributes over the saved HTML, as the frontend does
// after restoring runtime attributes. Measure both devices in a real cascade.
$markup = preg_replace_callback('/<!-- wp:group (\{(?:(?! -->)[^\n])*\}) -->\s*<([a-z]+)([^>]*)>/', static function (array $match): string {
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['metadata']['blocksEngineRuntimeAttributes'] ?? array();
    $tag = '<' . $match[2] . $match[3];
    foreach (array(CaptureEvidence::DEVICE_CLASS, CaptureEvidence::DEVICE_INLINE) as $name) {
        if (isset($attrs[$name])) $tag .= ' ' . $name . '="' . htmlspecialchars($attrs[$name], ENT_QUOTES) . '"';
    }
    return $tag . '>';
}, $markup);
$theme = array();
foreach ($plan['writes'] as $write) {
    if ('theme.json' === $write['target_path']) $theme = json_decode($write['payload']['data'], true, 512, JSON_THROW_ON_ERROR);
}
$presets = array();
foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) {
    $presets[] = '--wp--preset--font-family--' . $family['slug'] . ':' . $family['fontFamily'];
}
foreach ($theme['settings']['typography']['fontSizes'] ?? array() as $size) {
    $name = '--wp--preset--font-size--' . $size['slug'];
    $presets[] = $name . ':' . $size['size'];
    $styles .= '.has-' . $size['slug'] . '-font-size{font-size:var(' . $name . ')!important}';
}
$styles .= ':root{' . implode(';', $presets) . '}';
$browser = '<!doctype html><body>';
foreach (array('desktop', 'mobile') as $device) {
    $browser .= '<iframe data-device="' . $device . '" srcdoc="' . htmlspecialchars('<!doctype html><style>' . $styles . '</style>' . $markup, ENT_QUOTES) . '"></iframe>';
}
$browser .= <<<'HTML'
<script>
onload = () => {
    const result = Array.from(document.querySelectorAll('iframe'), frame => {
        const doc = frame.contentDocument;
        const device = frame.dataset.device;
        for (const node of doc.querySelectorAll('[data-blocks-engine-capture-device-class]')) {
            const variants = JSON.parse(node.getAttribute('data-blocks-engine-capture-device-class'));
            node.classList.remove(...Object.values(variants).flatMap(value => value.split(/\s+/)));
            node.classList.add(...variants[device].split(/\s+/));
        }
        for (const node of doc.querySelectorAll('[data-blocks-engine-capture-device-inline]')) {
            const variants = JSON.parse(node.getAttribute('data-blocks-engine-capture-device-inline'));
            node.setAttribute('style', variants[device]);
        }
        const text = frame.contentWindow.getComputedStyle(doc.querySelector('.reading'));
        return [text.fontSize, text.fontFamily, text.color, text.backgroundColor, text.paddingTop, text.maxWidth, text.lineHeight, text.textAlign];
    });
    document.body.dataset.result = JSON.stringify(result);
};
</script>
HTML;
$temp = tempnam(sys_get_temp_dir(), 'device-overlay-');
$file = $temp . '.html';
unlink($temp);
try {
    file_put_contents($file, $browser);
    $chrome = HeadlessChrome::find(true);
    $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=2000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    preg_match('/data-result="([^"]+)"/', (string) $output, $match);
    $result = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
    $assert(array(
        array('23px', 'Georgia, serif', 'rgb(34, 68, 102)', 'rgb(239, 223, 206)', '12px', '480px', '36.8px', 'right'),
        array('17px', 'Arial, sans-serif', 'rgb(102, 51, 34)', 'rgb(205, 239, 238)', '6px', '320px', '21.25px', 'left'),
    ) === $result, 'Replayed browser values match both devices: ' . json_encode($result));
} finally {
    unlink($file);
}

// A stylesheet the capture loads on one device sets the variable instead of an
// overlay. A copy only one device shows still has one value, and binds it.
$gated = static fn(string $device, string $size): string => '<style media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all">.board{--unit:' . $size . '}</style>';
$page = static fn(string $sheets): string => '<!doctype html><html lang="en"><head><title>Notes</title><style>.text{font-size:var(--unit,23px)}.label{font-size:23px}</style>' . $sheets . '</head><body><main>'
    . '<section class="board"' . $attribute(CaptureEvidence::DEVICE_CLASS, array('desktop' => 'board', 'mobile' => 'board small')) . '><p class="text">Shared text</p><p class="label">Label text</p>'
    . '<div ' . CaptureEvidence::DEVICE_ONLY . '="mobile"><p class="text">Phone text</p></div></section></main></body></html>';
$sized = static function (string $html, string $text): bool {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    if (1 !== preg_match('/<!-- wp:paragraph (?:(\{(?:(?! -->)[^\n])*\}) )?-->\s*<p[^>]*>' . $text . '<\/p>/', implode('', array_column($plan['pages'], 'canonical_block_markup')), $match)) throw new RuntimeException('Expected a paragraph for ' . $text);
    $attrs = json_decode($match[1] ?? '{}', true) ?? array();
    return isset($attrs['fontSize']) || isset($attrs['style']['typography']['fontSize']);
};
$differs = $page($gated('desktop', '23px') . $gated('mobile', '17px'));
$assert(!$sized($differs, 'Shared text'), 'A size another device sets in its own stylesheet is not fixed.');
$assert($sized($differs, 'Label text'), 'A size no device changes still binds.');
$assert($sized($page($gated('desktop mobile', '23px')), 'Shared text'), 'A stylesheet both devices load changes nothing.');

// A phone-only copy inside an ancestor that rests in the desktop's classes.
$border = static function (string $device) use ($attribute): string {
    $html = '<!doctype html><html lang="en"><head><title>Notes</title><style>.wide .card{border-style:solid}</style></head><body><main>'
        . '<section class="wide"' . $attribute(CaptureEvidence::DEVICE_CLASS, array('desktop' => 'wide', 'mobile' => 'narrow')) . '><p>Shared text</p>'
        . '<article class="card" style="border-width:1px" ' . CaptureEvidence::DEVICE_ONLY . '="' . $device . '"><h2>Own title</h2><p>Own text</p></article></section></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toWordPressSitePlanView()['wordpress_site_plan'];
    if (1 !== preg_match('/<article[^>]*>/', implode('', array_column($plan['pages'], 'canonical_block_markup')), $match)) throw new RuntimeException('Expected the card.');
    return 1 === preg_match('/border-style:([a-z]+)/', $match[0], $style) ? $style[1] : '';
};
// Core draws a solid border for a saved width without a style.
$assert('none' === $border('mobile'), 'A phone-only copy does not draw a border only the desktop wrapper styles.');
$assert('solid' === $border('desktop'), 'A desktop-only copy does.');

// A record may list only the device that differs; the desktop still shows the element.
$partial = '<!doctype html><html lang="en"><head><title>Notes</title><style>.text{font-size:var(--unit,23px)}</style></head><body><main><section style="--unit:23px"'
    . $attribute(CaptureEvidence::DEVICE_INLINE, array('mobile' => '--unit:17px')) . '><p class="text">Shared text</p></section></main></body></html>';
$assert(!$sized($partial, 'Shared text'), 'A size only the phone record changes is not fixed.');
$gatedPartial = str_replace('style="--unit:23px"' . $attribute(CaptureEvidence::DEVICE_INLINE, array('mobile' => '--unit:17px')), $attribute(CaptureEvidence::DEVICE_INLINE, array('mobile' => 'color:red')) . ' class="board"', str_replace('</head>', $gated('desktop', '23px') . $gated('mobile', '17px') . '</head>', $partial));
$assert(!$sized($gatedPartial, 'Shared text'), 'Nor one the phone stylesheet changes.');

// A rewritten subject keeps reading the ancestor classes another device lacks.
$line = '<!doctype html><html lang="en"><head><title>Notes</title><style>.line{display:block;height:1px;background:red}.wide .line{margin-bottom:12px}.board .line{margin-top:7px}.wide + .line{margin-left:5px}</style></head><body><main>'
    . '<section class="board wide"' . $attribute(CaptureEvidence::DEVICE_CLASS, array('desktop' => 'board wide', 'mobile' => 'board narrow')) . '><p>Shared text</p><span class="line"></span></section><span class="line"></span></main></body></html>';
$lined = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $line)))->toWordPressSitePlanView()['wordpress_site_plan'];
$lined = implode("\n", array_column(array_filter($lined['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
foreach (array('margin-bottom:12px' => true, 'margin-top:7px' => false, 'margin-left:5px' => false) as $declaration => $live) {
    $assert(1 === preg_match('/([^{}]*)\{[^{}]*' . $declaration . '/', $lined, $rule), 'The rule survives: ' . $declaration);
    $assert($live === str_contains($rule[1], ':where(.wide,.wide *)'), 'Only the swapped ancestor class stays a condition: ' . $rule[0]);
}

echo "Ancestor device overlays retain source cascade ownership.\n";
